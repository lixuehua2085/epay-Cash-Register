<?php
declare(strict_types=1);
namespace Cashier;

final class WebhookVerifier
{
    // Call on the raw request body before parsing or applying any business action.
    public static function verify(string $body, string $eventId, string $timestamp, string $signature,
        string $secret, ?int $now = null): array
    {
        $now ??= time();
        if (strlen($body) > 16384 || !preg_match('/^[a-f0-9]{32}$/D', $eventId) ||
            !preg_match('/^[0-9]{10}$/D', $timestamp) || abs($now - (int)$timestamp) > 300 ||
            !preg_match('/^[a-f0-9]{64}$/D', $signature) ||
            !hash_equals(WebhookSender::signature($body, $eventId, (int)$timestamp, $secret), $signature)) {
            throw new HttpError(401, 'invalid_webhook_signature');
        }
        try {
            $event = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'invalid_webhook_body');
        }
        if (!is_array($event) || ($event['event_id'] ?? null) !== $eventId ||
            ($event['type'] ?? null) !== 'order.paid' || !is_array($event['data'] ?? null)) {
            throw new HttpError(400, 'invalid_webhook_body');
        }
        // The receiving application must deduplicate event_id in its own transaction.
        return $event;
    }
}
