<?php
declare(strict_types=1);
namespace Cashier;

final class AdminOperations
{
    private Orders $orders;
    private AdminSettings $settings;
    private \Closure $query;

    public function __construct(private Config $config, private Database $db, ?callable $query = null)
    {
        $this->orders = new Orders($config, $db);
        $this->settings = new AdminSettings($db, SecretBox::fromFile($config->adminKeyFile));
        $this->query = $query === null ? static fn(Config $c, string $id) => (new EpayProvider($c))->query($id) :
            \Closure::fromCallable($query);
    }

    private function required(array $form, string $key, int $max = 2048): string
    {
        $value = $form[$key] ?? '';
        if (!is_string($value) || $value === '' || strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new HttpError(400, 'invalid_settings');
        }
        return $value;
    }

    private function appId(array $form): string
    {
        $id = $this->required($form, 'app_id', 64);
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $id)) {
            throw new HttpError(400, 'invalid_settings');
        }
        return $id;
    }

    private function keyId(array $form): string
    {
        $id = $this->required($form, 'key_id', 64);
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $id)) {
            throw new HttpError(400, 'invalid_settings');
        }
        return $id;
    }

    private function save(array $provider, array $apps, int $revision, int $actor, string $action, string $subject,
        ?bool $compatEnabled = null): void
    {
        try {
            $this->settings->save($this->config, ['provider' => $provider, 'apps' => $apps,
                'epay_compat' => ['enabled' => $compatEnabled ?? $this->config->epayCompatEnabled]],
                $revision, $actor, $action, $subject);
        } catch (\InvalidArgumentException $e) {
            throw new HttpError(400, 'invalid_settings');
        }
    }

    private function epayFields(array $form, string $key): array
    {
        return ['pid' => $this->required($form, 'epay_pid', 16), 'key' => $key,
            'notify_url' => $this->required($form, 'epay_notify_url'),
            'return_url' => $form['epay_return_url'] ?? ''];
    }

    // Newly generated credentials are returned only to the caller of this request.
    public function update(string $action, array $form, int $revision, int $actor): array
    {
        if ($revision !== $this->config->settingsRevision) {
            throw new HttpError(409, 'settings_changed');
        }
        $provider = $this->config->provider;
        $apps = $this->config->apps;
        $secrets = [];
        if ($action === 'epay_compat_save') {
            if (isset($form['epay_compat_enabled']) && $form['epay_compat_enabled'] !== '1') {
                throw new HttpError(400, 'invalid_settings');
            }
            $this->save($provider, $apps, $revision, $actor, $action, 'epay_compat',
                isset($form['epay_compat_enabled']));
            return [];
        }
        if ($action === 'provider_proxy_save') {
            if ($provider['driver'] !== 'epay' ||
                (isset($form['page_proxy_enabled']) && $form['page_proxy_enabled'] !== '1')) {
                throw new HttpError(400, 'invalid_settings');
            }
            $enabled = isset($form['page_proxy_enabled']);
            try {
                $raw = $form['page_proxy_replacements'] ?? '[]';
                if (!is_string($raw) || strlen($raw) > 2048 ||
                    ($raw !== '' && !str_starts_with(ltrim($raw), '['))) {
                    throw new \InvalidArgumentException('Invalid replacement input');
                }
                $rules = json_decode($raw === '' ? '[]' : $raw, true, 16, JSON_THROW_ON_ERROR);
                $provider['page_proxy_enabled'] = $enabled;
                $provider['page_proxy_replacements'] = $rules;
                if (isset($form['page_proxy_mode'])) {
                    $provider['page_proxy_mode'] = $form['page_proxy_mode'];
                }
                if (isset($form['page_proxy_api_url'])) {
                    $provider['page_proxy_api_url'] = $form['page_proxy_api_url'];
                }
                PaymentPageProxy::validateSettings($provider);
            } catch (\JsonException|\InvalidArgumentException $e) {
                throw new HttpError(400, 'invalid_settings');
            }
            if ($enabled && (!extension_loaded('curl') ||
                (($provider['page_proxy_mode'] ?? 'static') === 'static' && !class_exists(\DOMDocument::class)) ||
                (($provider['page_proxy_mode'] ?? 'static') === 'api_qr' && !extension_loaded('openssl')))) {
                throw new HttpError(400, 'proxy_dependencies_missing');
            }
            $this->save($provider, $apps, $revision, $actor, $action, 'provider');
            return [];
        }
        if ($action === 'provider_save') {
            if ($provider['driver'] !== 'epay') {
                throw new HttpError(400, 'invalid_settings');
            }
            $provider['pid'] = $this->required($form, 'pid', 32);
            $provider['submit_url'] = $this->required($form, 'submit_url');
            $provider['query_url'] = $form['query_url'] ?? '';
            $provider['methods'] = array_map('trim', explode(',', $this->required($form, 'methods', 320)));
            if (($form['provider_key'] ?? '') !== '') {
                $key = $this->required($form, 'provider_key', 256);
                if (strlen($key) < 16 || preg_match('/\s/', $key)) {
                    throw new HttpError(400, 'invalid_settings');
                }
                $provider['key'] = $key;
            }
            $this->save($provider, $apps, $revision, $actor, $action, 'provider');
            return [];
        }
        $id = $this->appId($form);
        if ($action === 'app_create' || $action === 'app_epay_create') {
            if (isset($apps[$id])) {
                throw new HttpError(409, 'app_exists');
            }
            $api = bin2hex(random_bytes(32));
            $webhook = bin2hex(random_bytes(32));
            $apps[$id] = ['enabled' => true, 'keys' => ['key1' => $api], 'webhook_secret' => $webhook,
                'webhook_url' => $action === 'app_create' ? $this->required($form, 'webhook_url') : '',
                'return_url' => $form['return_url'] ?? ''];
            $secrets = ['API key · key1' => $api, 'Webhook secret' => $webhook];
            if ($action === 'app_epay_create') {
                $key = bin2hex(random_bytes(32));
                $apps[$id]['native_enabled'] = false;
                $apps[$id]['epay'] = $this->epayFields($form, $key);
                $secrets = ['易支付密钥' => $key];
            }
        } else {
            if (!isset($apps[$id])) {
                throw new HttpError(404, 'app_not_found');
            }
            switch ($action) {
                case 'app_update':
                    $apps[$id]['webhook_url'] = $this->required($form, 'webhook_url');
                    $apps[$id]['return_url'] = $form['return_url'] ?? '';
                    if (($apps[$id]['native_enabled'] ?? true) === false) {
                        $api = bin2hex(random_bytes(32));
                        $webhook = bin2hex(random_bytes(32));
                        $apps[$id]['keys'] = ['key1' => $api];
                        $apps[$id]['webhook_secret'] = $webhook;
                        $secrets = ['API key · key1' => $api, 'Webhook secret' => $webhook];
                    }
                    $apps[$id]['native_enabled'] = true;
                    break;
                case 'app_epay_save':
                    $key = $apps[$id]['epay']['key'] ?? bin2hex(random_bytes(32));
                    $apps[$id]['epay'] = $this->epayFields($form, $key);
                    if (!isset($this->config->apps[$id]['epay'])) {
                        $secrets = ['易支付密钥' => $key];
                    }
                    break;
                case 'app_epay_rotate':
                    if (!isset($apps[$id]['epay'])) { throw new HttpError(400, 'invalid_settings'); }
                    $key = bin2hex(random_bytes(32));
                    $apps[$id]['epay']['key'] = $key;
                    $secrets = ['易支付密钥' => $key];
                    break;
                case 'app_epay_remove':
                    if (($apps[$id]['native_enabled'] ?? true) !== true) {
                        throw new HttpError(400, 'invalid_settings');
                    }
                    unset($apps[$id]['epay']);
                    break;
                case 'app_toggle':
                    $apps[$id]['enabled'] = !($apps[$id]['enabled'] ?? true);
                    break;
                case 'key_add':
                    $keyId = $this->keyId($form);
                    if (isset($apps[$id]['keys'][$keyId])) {
                        throw new HttpError(409, 'key_exists');
                    }
                    $key = bin2hex(random_bytes(32));
                    $apps[$id]['keys'][$keyId] = $key;
                    $secrets = ['API key · ' . $keyId => $key];
                    break;
                case 'key_remove':
                    $keyId = $this->keyId($form);
                    if (!isset($apps[$id]['keys'][$keyId]) || count($apps[$id]['keys']) <= 1) {
                        throw new HttpError(400, 'invalid_settings');
                    }
                    unset($apps[$id]['keys'][$keyId]);
                    break;
                case 'webhook_rotate':
                    $key = bin2hex(random_bytes(32));
                    $apps[$id]['webhook_secret'] = $key;
                    $secrets = ['Webhook secret' => $key];
                    break;
                default:
                    throw new HttpError(400, 'unknown_action');
            }
        }
        $this->save($provider, $apps, $revision, $actor, $action, $id);
        return $secrets;
    }

    public function reconcile(string $id, int $actor): string
    {
        $order = $this->orders->find($id);
        if ($order['status'] === 'paid') {
            return 'already_paid';
        }
        if ($order['status'] !== 'pending' || $order['payment_method'] === null) {
            throw new HttpError(409, 'order_not_queryable');
        }
        $config = $this->orders->providerConfig($id);
        if ($config->provider['driver'] !== 'epay' || empty($config->provider['query_url'])) {
            throw new HttpError(400, 'query_not_configured');
        }
        AdminAudit::record($this->db, $actor, 'reconcile_requested', $id);
        try {
            $payment = ($this->query)($config, $id);
            if ($payment === null) {
                AdminAudit::record($this->db, $actor, 'reconcile_pending', $id);
                return 'still_pending';
            }
            if (($payment['order_id'] ?? '') !== $id) {
                throw new \RuntimeException('Order mismatch');
            }
            $changed = $this->orders->confirm($payment);
            AdminAudit::record($this->db, $actor, $changed ? 'reconcile_paid' : 'reconcile_duplicate', $id);
            return $changed ? 'reconciled' : 'already_paid';
        } catch (\Throwable $e) {
            AdminAudit::record($this->db, $actor, 'reconcile_failed', $id);
            throw new HttpError(502, 'upstream_query_failed');
        }
    }

    public function requeue(string $eventId, int $actor): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $eventId)) {
            throw new HttpError(400, 'invalid_event');
        }
        $stmt = $this->db->pdo->prepare('SELECT order_id FROM outbox WHERE event_id = ?');
        $stmt->execute([$eventId]);
        $row = $stmt->fetch();
        if (!(new Outbox($this->db))->requeue($eventId, null, $actor)) {
            throw new HttpError(409, 'event_not_dead');
        }
        return $row['order_id'];
    }
}
