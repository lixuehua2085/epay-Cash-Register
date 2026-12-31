<?php
declare(strict_types=1);
namespace Cashier;

final class AdminController
{
    private AdminAuth $auth;
    private AdminOperations $operations;

    public function __construct(private Config $config, private Database $db)
    {
        $this->auth = new AdminAuth($config, $db, SecretBox::fromFile($config->adminKeyFile));
        $this->operations = new AdminOperations($config, $db);
    }

    public function handle(Request $request, string $path, string $query): Response
    {
        $session = $this->auth->session($request);
        try {
            if ($path === '/admin/login' && $query === '') {
                if ($session) {
                    return Response::redirect('/admin/orders');
                }
                if ($request->method === 'GET') {
                    return $this->loginPage();
                }
                if ($request->method === 'POST') {
                    $form = Form::fromPost($request);
                    $token = $this->auth->token($request, true);
                    if ($token === null || !hash_equals($token, $form['csrf'] ?? '')) {
                        throw new HttpError(403, 'invalid_csrf');
                    }
                    $user = $this->auth->verify($form['username'] ?? '', $form['password'] ?? '', $request->remoteAddress, 'login');
                    if (!$user) {
                        return $this->loginPage('账号或密码错误。', 401);
                    }
                    return new Response(303, '', ['Location' => '/admin/orders', 'Set-Cookie' => $this->auth->start($user)]);
                }
            }
            if (!$session) {
                return Response::redirect('/admin/login');
            }
            if ($request->method === 'POST' && $path === '/admin/statements/import' && $query === '') {
                $form = $request->post;
                if (!isset($form['csrf']) || !is_string($form['csrf']) || !hash_equals($session['csrf'], $form['csrf'])) {
                    throw new HttpError(403, 'invalid_csrf');
                }
                if (!is_string($form['password'] ?? null) || !is_string($form['date'] ?? null) ||
                    !is_string($form['pid'] ?? null)) { throw new HttpError(400, 'invalid_statement'); }
                $this->auth->confirm($session, $form['password'], $request->remoteAddress);
                $file = $request->files['statement'] ?? [];
                if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
                    !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name']) ||
                    (int)($file['size'] ?? 0) < 1 || (int)$file['size'] > DailyStatements::MAX_BYTES) {
                    throw new HttpError(400, 'invalid_statement');
                }
                $stream = fopen($file['tmp_name'], 'rb');
                if ($stream === false) { throw new HttpError(400, 'invalid_statement'); }
                try {
                    $id = (new DailyStatements($this->config, $this->db))
                        ->import($form['date'] ?? '', $form['pid'] ?? '', $stream, (int)$session['user_id']);
                } catch (\InvalidArgumentException) {
                    throw new HttpError(400, 'invalid_statement');
                } finally { fclose($stream); }
                return Response::redirect('/admin/statements/' . $id . '?notice=statement_imported');
            }
            if ($request->method === 'POST' && $path === '/admin/action' && $query === '') {
                $form = Form::fromPost($request);
                if (!isset($form['csrf']) || !hash_equals($session['csrf'], $form['csrf'])) {
                    throw new HttpError(403, 'invalid_csrf');
                }
                $action = $form['action'] ?? '';
                if ($action === 'logout') {
                    $this->auth->end($session);
                    return new Response(303, '', ['Location' => '/admin/login', 'Set-Cookie' => $this->auth->cookie('', false, true)]);
                }
                $this->auth->confirm($session, $form['password'] ?? '', $request->remoteAddress);
                $actor = (int)$session['user_id'];
                if ($action === 'statement_reconcile') {
                    try {
                        $id = (new DailyStatements($this->config, $this->db))->reconcile($form['date'] ?? '', $form['pid'] ?? '');
                    } catch (\InvalidArgumentException) { throw new HttpError(400, 'invalid_statement'); }
                    AdminAudit::record($this->db, $actor, 'statement_reconciled', $form['date'] . ' ' . $form['pid']);
                    return Response::redirect('/admin/statements/' . $id . '?notice=statement_updated');
                }
                if ($action === 'statement_review') {
                    $issue = $form['issue_id'] ?? ''; $report = $form['report_id'] ?? '';
                    if (!preg_match('/^[1-9][0-9]{0,14}$/D', $issue) || !preg_match('/^[1-9][0-9]{0,14}$/D', $report)) {
                        throw new HttpError(400, 'invalid_statement');
                    }
                    (new DailyStatements($this->config, $this->db))->review((int)$issue, (int)$report, $form['status'] ?? '',
                        $form['note'] ?? '', $actor);
                    return Response::redirect('/admin/statements/' . $report . '?notice=statement_reviewed');
                }
                if ($action === 'password_change') {
                    if (($form['new_password'] ?? '') !== ($form['confirm_password'] ?? '')) {
                        throw new HttpError(400, 'password_mismatch');
                    }
                    try {
                        $this->auth->changePassword($session, $form['new_password'] ?? '');
                    } catch (\InvalidArgumentException) {
                        throw new HttpError(400, 'invalid_password');
                    }
                    return new Response(303, '', ['Location' => '/admin/login', 'Set-Cookie' => $this->auth->cookie('', false, true)]);
                }
                if ($action === 'reconcile') {
                    $id = $form['order_id'] ?? '';
                    $result = $this->operations->reconcile($id, $actor);
                    return Response::redirect('/admin/orders/' . $id . '?notice=' . $result);
                }
                if ($action === 'requeue') {
                    $id = $this->operations->requeue($form['event_id'] ?? '', $actor);
                    return Response::redirect('/admin/orders/' . $id . '?notice=requeued');
                }
                $revision = $form['revision'] ?? '';
                if (!preg_match('/^[0-9]{1,12}$/D', $revision)) {
                    throw new HttpError(400, 'invalid_settings');
                }
                if ($action === 'alert_settings_save') {
                    (new AlertSettings($this->config, $this->db))->save($form, (int)$revision, $actor);
                    return Response::redirect('/admin/alerts?notice=saved');
                }
                $secrets = $this->operations->update($action, $form, (int)$revision, $actor);
                if ($secrets !== []) {
                    return Response::html(AdminView::oneTime($session, $secrets));
                }
                return Response::redirect((in_array($action, ['provider_save', 'provider_proxy_save'], true)
                    ? '/admin/provider' : '/admin/apps') . '?notice=saved');
            }
            if ($request->method !== 'GET') {
                throw new HttpError(405, 'method_not_allowed');
            }
            $params = [];
            if ($query !== '') {
                if (strlen($query) > 1024) {
                    throw new HttpError(400, 'invalid_filter');
                }
                parse_str($query, $params);
            }
            $notice = is_string($params['notice'] ?? null) ? $params['notice'] : '';
            if ($path === '/admin/statistics') {
                $today = ReportDate::today();
                foreach (['from', 'to', 'app'] as $key) {
                    if (isset($params[$key]) && !is_string($params[$key])) { throw new HttpError(400, 'invalid_filter'); }
                }
                try {
                    $data = (new BusinessStatistics($this->db))->report(
                        $params['from'] ?? $today->modify('-6 days')->format('Y-m-d'),
                        $params['to'] ?? $today->format('Y-m-d'), $params['app'] ?? '');
                } catch (\InvalidArgumentException) { throw new HttpError(400, 'invalid_filter'); }
                return Response::html(AdminView::statistics($session, $this->config, $data));
            }
            if ($path === '/admin/statements') {
                return Response::html(AdminView::statements($session, $this->config,
                    (new DailyStatements($this->config, $this->db))->listing(), $notice));
            }
            if (preg_match('~^/admin/statements/([1-9][0-9]{0,14})$~D', $path, $m)) {
                $page = $params['page'] ?? '1';
                if (!is_string($page) || !preg_match('/^[1-9][0-9]{0,4}$/D', $page)) {
                    throw new HttpError(400, 'invalid_filter');
                }
                $data = (new DailyStatements($this->config, $this->db))->detail((int)$m[1], (int)$page);
                return Response::html(AdminView::statement($session, $data, $notice));
            }
            if ($path === '/admin' || $path === '/admin/' || $path === '/admin/orders') {
                $data = $this->orderList($params);
                return Response::html(AdminView::orders($session, $this->config, $data, $notice));
            }
            if (preg_match('~^/admin/orders/([a-f0-9]{32})$~D', $path, $m)) {
                $order = (new Orders($this->config, $this->db))->find($m[1]);
                $stmt = $this->db->pdo->prepare('SELECT action, created_at FROM audit_log WHERE order_id = ? ORDER BY id');
                $stmt->execute([$m[1]]);
                $audit = $stmt->fetchAll();
                $stmt = $this->db->pdo->prepare('SELECT event_id, state, attempts, next_attempt_at, delivered_at FROM outbox WHERE order_id = ?');
                $stmt->execute([$m[1]]);
                return Response::html(AdminView::order($session, $order, $audit, $stmt->fetchAll(), $notice));
            }
            if ($path === '/admin/apps') {
                return Response::html(AdminView::apps($session, $this->config, $notice));
            }
            if ($path === '/admin/provider') {
                return Response::html(AdminView::provider($session, $this->config, $notice));
            }
            if ($path === '/admin/alerts') {
                $data = (new AlertMonitor($this->config, $this->db))->overview();
                return Response::html(AdminView::alerts($session, $data, $notice));
            }
            if ($path === '/admin/audit') {
                $stmt = $this->db->pdo->query('SELECT a.*, u.username FROM admin_audit a LEFT JOIN admin_users u ON u.id = a.actor_id ORDER BY a.id DESC LIMIT 200');
                return Response::html(AdminView::audit($session, $stmt->fetchAll()));
            }
            if ($path === '/admin/account') {
                return Response::html(AdminView::account($session));
            }
            throw new HttpError(404, 'route_not_found');
        } catch (HttpError $e) {
            return Response::html(AdminView::error($session, $e->errorCode, $path), $e->status);
        } catch (\InvalidArgumentException) {
            return Response::html(AdminView::error($session, 'invalid_settings', $path), 400);
        }
    }

    private function loginPage(string $error = '', int $status = 200): Response
    {
        $token = bin2hex(random_bytes(32));
        $response = Response::html(AdminView::login($token, $error), $status);
        $response->headers['Set-Cookie'] = $this->auth->cookie($token, true);
        return $response;
    }

    private function orderList(array $params): array
    {
        $status = is_string($params['status'] ?? null) ? $params['status'] : '';
        $app = is_string($params['app'] ?? null) ? $params['app'] : '';
        $q = is_string($params['q'] ?? null) ? $params['q'] : '';
        $page = is_string($params['page'] ?? null) && ctype_digit($params['page']) ? (int)$params['page'] : 1;
        if (!in_array($status, ['', 'pending', 'paid'], true) || strlen($app) > 64 || strlen($q) > 128 || $page < 1 || $page > 10000) {
            throw new HttpError(400, 'invalid_filter');
        }
        $where = [];
        $args = [];
        if ($status !== '') { $where[] = 'status = ?'; $args[] = $status; }
        if ($app !== '') { $where[] = 'app_id = ?'; $args[] = $app; }
        if ($q !== '') { $where[] = '(id = ? OR merchant_order_no = ?)'; $args[] = $q; $args[] = $q; }
        $sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $stmt = $this->db->pdo->prepare('SELECT COUNT(*) FROM orders' . $sql);
        $stmt->execute($args);
        $total = (int)$stmt->fetchColumn();
        $offset = ($page - 1) * 25;
        $stmt = $this->db->pdo->prepare('SELECT id, app_id, merchant_order_no, name, amount_minor, status, created_at FROM orders' .
            $sql . ' ORDER BY created_at DESC, id DESC LIMIT 25 OFFSET ' . $offset);
        $stmt->execute($args);
        $rows = $stmt->fetchAll();
        $today = (new \DateTimeImmutable('today', new \DateTimeZone('Asia/Shanghai')))->getTimestamp();
        $stmt = $this->db->pdo->prepare("SELECT (SELECT COUNT(*) FROM orders WHERE created_at >= ?) AS created_count,
            (SELECT SUM(amount_minor) FROM orders WHERE status = 'paid' AND paid_at >= ?) AS paid_amount");
        $stmt->execute([$today, $today]);
        $stats = $stmt->fetch();
        $dead = (int)$this->db->pdo->query("SELECT COUNT(*) FROM outbox WHERE state = 'dead'")->fetchColumn();
        return compact('rows', 'total', 'page', 'status', 'app', 'q', 'stats', 'dead');
    }
}
