<?php
declare(strict_types=1);
namespace Cashier;

final class Config
{
    public readonly string $environment;
    public readonly string $baseUrl;
    public readonly string $checkoutSecret;
    public readonly array $database;
    public readonly array $provider;
    public readonly array $apps;
    public readonly array $privateWebhookIps;
    public readonly string $adminKeyFile;
    public readonly bool $adminEnabled;
    public readonly int $settingsRevision;
    public readonly bool $epayCompatEnabled;
    private readonly array $baseProvider;
    private readonly array $baseApps;

    public static function load(?string $path = null): self
    {
        $base = self::loadBase($path);
        if ($base->adminKeyFile === '') {
            return $base;
        }
        $db = new Database($base->database);
        [$revision, $settings] = (new AdminSettings($db, SecretBox::fromFile($base->adminKeyFile)))->current();
        return $settings === null ? $base : $base->withSettings($settings, $revision);
    }

    public static function loadBase(?string $path = null): self
    {
        $path ??= getenv('GATEWAY_CONFIG') ?: dirname(__DIR__) . '/var/config.json';
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new \RuntimeException('Configuration file is missing');
        }
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid configuration');
        }
        return new self($data);
    }

    public function __construct(private array $data, int $settingsRevision = 0, ?array $baseProvider = null,
        ?array $baseApps = null)
    {
        $this->settingsRevision = $settingsRevision;
        $compat = $data['epay_compat'] ?? ['enabled' => false];
        if (!is_array($compat) || !is_bool($compat['enabled'] ?? null)) {
            throw new \InvalidArgumentException('Invalid EPay compatibility settings');
        }
        $this->epayCompatEnabled = $compat['enabled'];
        $admin = $data['admin'] ?? [];
        $this->adminEnabled = ($admin['enabled'] ?? false) === true;
        $this->adminKeyFile = (string)($admin['key_file'] ?? '');
        if (($this->adminEnabled && $this->adminKeyFile === '') ||
            ($this->adminKeyFile !== '' && (!str_starts_with($this->adminKeyFile, '/') ||
             str_contains($this->adminKeyFile, "\0")))) {
            throw new \InvalidArgumentException('Invalid admin key file');
        }
        $this->environment = $data['environment'] ?? 'production';
        if (!in_array($this->environment, ['development', 'production'], true)) {
            throw new \InvalidArgumentException('Invalid environment');
        }
        $this->baseUrl = rtrim((string)($data['public_base_url'] ?? ''), '/');
        $base = Url::parts($this->baseUrl, $this->environment === 'development');
        if (isset($base['query']) || (isset($base['path']) && $base['path'] !== '/')) {
            throw new \InvalidArgumentException('Base URL must be an origin');
        }
        $secrets = [];
        $this->checkoutSecret = self::registerSecret($data['checkout_secret'] ?? null, $secrets);
        $this->database = $data['database'] ?? [];
        $dsn = $this->database['dsn'] ?? '';
        if (!is_string($dsn) ||
            (!str_starts_with($dsn, 'mysql:') &&
             !($this->environment === 'development' && str_starts_with($dsn, 'sqlite:')))) {
            throw new \InvalidArgumentException('Invalid database DSN');
        }
        $this->provider = $data['provider'] ?? [];
        $this->baseProvider = $baseProvider ?? $this->provider;
        $driver = $this->provider['driver'] ?? '';
        if ($driver === 'demo') {
            if ($this->environment !== 'development' ||
                !in_array($base['host'], ['localhost', '127.0.0.1'], true)) {
                throw new \InvalidArgumentException('Demo provider requires a loopback development origin');
            }
        } elseif ($driver === 'epay') {
            PaymentPageProxy::validateSettings($this->provider);
            foreach (['submit_url', 'query_url'] as $field) {
                if ($field === 'query_url' && empty($this->provider[$field])) {
                    continue;
                }
                $parts = Url::parts((string)($this->provider[$field] ?? ''));
                if (isset($parts['query'])) {
                    throw new \InvalidArgumentException('Provider URL must not contain a query');
                }
            }
            if (!preg_match('/^[0-9]{1,32}$/D', (string)($this->provider['pid'] ?? ''))) {
                throw new \InvalidArgumentException('Invalid provider merchant ID');
            }
            self::registerSecret($this->provider['key'] ?? null, $secrets, 16);
        } else {
            throw new \InvalidArgumentException('Unsupported provider');
        }
        $methods = $this->provider['methods'] ?? [];
        if (!is_array($methods) || $methods === [] || count($methods) > 10 ||
            count(array_unique($methods)) !== count($methods)) {
            throw new \InvalidArgumentException('Invalid payment methods');
        }
        foreach ($methods as $method) {
            if (!is_string($method) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $method)) {
                throw new \InvalidArgumentException('Invalid payment method');
            }
        }
        $this->apps = $data['apps'] ?? [];
        $this->baseApps = $baseApps ?? $this->apps;
        if (!is_array($this->apps) || $this->apps === []) {
            throw new \InvalidArgumentException('At least one application is required');
        }
        $epayPids = [];
        foreach ($this->apps as $id => $app) {
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) ||
                !is_array($app) || empty($app['keys']) || !is_array($app['keys'])) {
                throw new \InvalidArgumentException('Invalid application');
            }
            if (isset($app['native_enabled']) && !is_bool($app['native_enabled'])) {
                throw new \InvalidArgumentException('Invalid application access setting');
            }
            foreach ($app['keys'] as $keyId => $key) {
                if (!is_string($keyId) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $keyId)) {
                    throw new \InvalidArgumentException('Invalid key ID');
                }
                self::registerSecret($key, $secrets);
            }
            self::registerSecret($app['webhook_secret'] ?? null, $secrets);
            if (isset($app['epay'])) {
                $epay = $app['epay'];
                if (!is_array($epay) || !is_string($epay['pid'] ?? null) ||
                    !preg_match('/^[1-9][0-9]{0,15}$/D', $epay['pid']) || isset($epayPids['pid:' . $epay['pid']])) {
                    throw new \InvalidArgumentException('Invalid or duplicate EPay merchant ID');
                }
                $epayPids['pid:' . $epay['pid']] = true;
                self::registerSecret($epay['key'] ?? null, $secrets);
                foreach (['notify_url', 'return_url'] as $field) {
                    $value = $epay[$field] ?? '';
                    if ($field === 'return_url' && $value === '') { continue; }
                    if (!is_string($value)) {
                        throw new \InvalidArgumentException('Invalid EPay callback URL');
                    }
                    EpayCompat::callbackParameters($value);
                }
            }
            if (($app['native_enabled'] ?? true) || !empty($app['webhook_url'])) {
                $webhook = Url::parts((string)($app['webhook_url'] ?? ''));
                if (isset($webhook['query'])) {
                    throw new \InvalidArgumentException('Webhook URL must not contain a query');
                }
            } elseif (!isset($app['epay'])) {
                throw new \InvalidArgumentException('Application has no configured payment access');
            }
            if (!empty($app['return_url'])) {
                Url::parts((string)$app['return_url'], $this->environment === 'development');
            }
        }
        $this->privateWebhookIps = $data['webhook_allowed_private_ips'] ?? [];
        if (!is_array($this->privateWebhookIps)) {
            throw new \InvalidArgumentException('Invalid private webhook IP list');
        }
        foreach ($this->privateWebhookIps as $ip) {
            if (!is_string($ip) || !NetworkPolicy::isPrivate($ip)) {
                throw new \InvalidArgumentException('Only exact RFC1918 IPv4 addresses are allowed');
            }
        }
    }

    public function withSettings(array $settings, int $revision): self
    {
        if (!isset($settings['provider'], $settings['apps']) || !is_array($settings['provider']) ||
            !is_array($settings['apps']) || $revision < 0) {
            throw new \InvalidArgumentException('Invalid managed settings');
        }
        return new self(array_replace($this->data, ['provider' => $settings['provider'], 'apps' => $settings['apps'],
            'epay_compat' => $settings['epay_compat'] ?? ['enabled' => $this->epayCompatEnabled]]),
            $revision, $this->baseProvider, $this->baseApps);
    }

    public function providerAtRevision(int $revision, Database $db): self
    {
        if ($revision === $this->settingsRevision) {
            return $this;
        }
        $provider = $revision === 0 ? $this->baseProvider :
            (new AdminSettings($db, SecretBox::fromFile($this->adminKeyFile)))->version($revision)['provider'];
        return new self(array_replace($this->data, ['provider' => $provider]), $this->settingsRevision,
            $this->baseProvider, $this->baseApps);
    }

    public function appAtRevision(string $id, int $revision, Database $db): array
    {
        $apps = $revision === 0 ? $this->baseApps : ($revision === $this->settingsRevision ? $this->apps :
            (new AdminSettings($db, SecretBox::fromFile($this->adminKeyFile)))->version($revision)['apps']);
        if (!isset($apps[$id])) {
            throw new \RuntimeException('Application settings revision is unavailable');
        }
        return $apps[$id];
    }

    private static function registerSecret(mixed $value, array &$seen, int $length = 32): string
    {
        $secret = self::secret($value, $length);
        $fingerprint = hash('sha256', $secret);
        if (isset($seen[$fingerprint])) {
            throw new \InvalidArgumentException('Secrets must be independent');
        }
        $seen[$fingerprint] = true;
        return $secret;
    }

    private static function secret(mixed $value, int $length = 32): string
    {
        if (!is_string($value) || strlen($value) < $length ||
            str_starts_with(strtoupper($value), 'CHANGE_ME')) {
            throw new \InvalidArgumentException('Missing or weak secret');
        }
        return $value;
    }

    public function app(string $id): array
    {
        if (!isset($this->apps[$id]) || ($this->apps[$id]['enabled'] ?? true) !== true) {
            throw new HttpError(401, 'invalid_credentials');
        }
        return $this->apps[$id];
    }
}
