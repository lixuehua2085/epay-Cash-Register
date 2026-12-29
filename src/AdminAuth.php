<?php
declare(strict_types=1);
namespace Cashier;

final class AdminAuth
{
    private const DUMMY_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
    private const SESSION_SECONDS = 28800;
    private const IDLE_SECONDS = 1800;

    public function __construct(private Config $config, private Database $db, private SecretBox $box) {}

    public static function passwordHash(string $password): string
    {
        if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw new \InvalidArgumentException('Password must be 12 to 72 bytes');
        }
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_hash($password, $algo);
    }

    public static function validUsername(string $username): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{3,64}$/D', $username) === 1;
    }

    private function cookieName(bool $login): string
    {
        $prefix = $this->config->environment === 'production' ? '__Host-' : '';
        return $prefix . ($login ? 'cashier-login' : 'cashier-admin');
    }

    public function cookie(string $token, bool $login = false, bool $clear = false): string
    {
        $secure = $this->config->environment === 'production' ? '; Secure' : '';
        $age = $clear ? 0 : ($login ? 600 : self::SESSION_SECONDS);
        return $this->cookieName($login) . '=' . ($clear ? '' : $token) .
            '; Path=/; HttpOnly; SameSite=Strict; Max-Age=' . $age . $secure;
    }

    public function token(Request $request, bool $login = false): ?string
    {
        $name = $this->cookieName($login);
        $values = [];
        foreach (explode(';', $request->headers['cookie'] ?? '') as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === $name) {
                $values[] = $value;
            }
        }
        return count($values) === 1 && preg_match('/^[a-f0-9]{64}$/D', $values[0]) ? $values[0] : null;
    }

    // Use the peer address supplied by the web server. Forwarded headers are deliberately ignored.
    public function verify(string $username, string $password, string $peer, string $purpose): ?array
    {
        $rateKey = $this->box->fingerprint($purpose . "\n" . ($peer !== '' ? $peer : 'unknown'));
        $now = time();
        if (random_int(0, 63) === 0) {
            $cleanup = $this->db->pdo->prepare('DELETE FROM admin_limits WHERE expires_at <= ?');
            $cleanup->execute([$now]);
        }
        return $this->db->transaction(function () use ($rateKey, $now, $username, $password) {
            $insert = $this->db->driver === 'sqlite' ?
                'INSERT OR IGNORE INTO admin_limits (rate_key, failures, expires_at) VALUES (?, 0, ?)' :
                'INSERT IGNORE INTO admin_limits (rate_key, failures, expires_at) VALUES (?, 0, ?)';
            $stmt = $this->db->pdo->prepare($insert);
            $stmt->execute([$rateKey, $now + 900]);
            $stmt = $this->db->pdo->prepare('SELECT * FROM admin_limits WHERE rate_key = ?' . $this->db->lockSuffix());
            $stmt->execute([$rateKey]);
            $limit = $stmt->fetch();
            $failures = (int)$limit['expires_at'] <= $now ? 0 : (int)$limit['failures'];
            if ($failures >= 8) {
                throw new HttpError(429, 'admin_rate_limited');
            }
            $stmt = $this->db->pdo->prepare('SELECT * FROM admin_users WHERE username = ?');
            $stmt->execute([self::validUsername($username) ? $username : '']);
            $user = $stmt->fetch();
            $valid = strlen($password) <= 72 && !str_contains($password, "\0") &&
                password_verify($password, $user['password_hash'] ?? self::DUMMY_HASH);
            if (!$valid || !$user || (int)$user['enabled'] !== 1) {
                $expiry = (int)$limit['expires_at'] <= $now ? $now + 900 : (int)$limit['expires_at'];
                $stmt = $this->db->pdo->prepare('UPDATE admin_limits SET failures = ?, expires_at = ? WHERE rate_key = ?');
                $stmt->execute([$failures + 1, $expiry, $rateKey]);
                return null;
            }
            $stmt = $this->db->pdo->prepare('DELETE FROM admin_limits WHERE rate_key = ?');
            $stmt->execute([$rateKey]);
            return $user;
        });
    }

    public function start(array $user): string
    {
        $token = bin2hex(random_bytes(32));
        $now = time();
        $this->db->transaction(function () use ($user, $token, $now) {
            $stmt = $this->db->pdo->prepare('DELETE FROM admin_sessions WHERE expires_at <= ? OR last_seen <= ?');
            $stmt->execute([$now, $now - self::IDLE_SECONDS]);
            $stmt = $this->db->pdo->prepare('INSERT INTO admin_sessions (token_hash, user_id, csrf, created_at, last_seen, expires_at) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([hash('sha256', $token), $user['id'], bin2hex(random_bytes(32)), $now, $now, $now + self::SESSION_SECONDS]);
            AdminAudit::record($this->db, (int)$user['id'], 'login', $user['username']);
        });
        return $this->cookie($token);
    }

    public function session(Request $request): ?array
    {
        $token = $this->token($request);
        if ($token === null) {
            return null;
        }
        $now = time();
        $hash = hash('sha256', $token);
        $stmt = $this->db->pdo->prepare('SELECT s.*, u.username FROM admin_sessions s JOIN admin_users u ON u.id = s.user_id
            WHERE s.token_hash = ? AND s.expires_at > ? AND s.last_seen > ? AND u.enabled = 1');
        $stmt->execute([$hash, $now, $now - self::IDLE_SECONDS]);
        $session = $stmt->fetch();
        if (!$session) {
            return null;
        }
        if ((int)$session['last_seen'] < $now - 60) {
            $stmt = $this->db->pdo->prepare('UPDATE admin_sessions SET last_seen = ? WHERE token_hash = ?');
            $stmt->execute([$now, $hash]);
        }
        return $session;
    }

    public function end(array $session): void
    {
        $stmt = $this->db->pdo->prepare('DELETE FROM admin_sessions WHERE token_hash = ?');
        $stmt->execute([$session['token_hash']]);
        AdminAudit::record($this->db, (int)$session['user_id'], 'logout', $session['username']);
    }

    public function confirm(array $session, string $password, string $peer): void
    {
        $user = $this->verify($session['username'], $password, $peer, 'confirm');
        if (!$user || (int)$user['id'] !== (int)$session['user_id']) {
            throw new HttpError(403, 'admin_password_incorrect');
        }
    }

    public function changePassword(array $session, string $password): void
    {
        $hash = self::passwordHash($password);
        $this->db->transaction(function () use ($session, $hash) {
            $stmt = $this->db->pdo->prepare('UPDATE admin_users SET password_hash = ?, updated_at = ? WHERE id = ?');
            $stmt->execute([$hash, time(), $session['user_id']]);
            $stmt = $this->db->pdo->prepare('DELETE FROM admin_sessions WHERE user_id = ?');
            $stmt->execute([$session['user_id']]);
            AdminAudit::record($this->db, (int)$session['user_id'], 'password_change', $session['username']);
        });
    }
}
