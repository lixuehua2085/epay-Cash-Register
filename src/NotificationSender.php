<?php
declare(strict_types=1);
namespace Cashier;

final class NotificationSender
{
    private EpayCompat $epay;
    private WebhookSender $webhook;

    public function __construct(Config $config, Database $db)
    {
        $this->epay = new EpayCompat($config, $db);
        $this->webhook = new WebhookSender($config);
    }

    public function send(string $appId, string $body, string $eventId, int $timestamp, string $orderId): bool
    {
        if ($this->epay->record($orderId) !== null) { return $this->epay->notify($orderId); }
        return $this->webhook->send($appId, $body, $eventId, $timestamp);
    }
}
