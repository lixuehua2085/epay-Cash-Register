<?php
declare(strict_types=1);
namespace Cashier;

final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly string $target,
        public readonly array $headers,
        public readonly string $body,
        public readonly string $remoteAddress = '',
        public readonly array $post = [],
        public readonly array $files = []
    ) {}

    public static function fromGlobals(): self
    {
        $target = $_SERVER['REQUEST_URI'] ?? '/';
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? '');
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_') && is_string($value)) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) { $headers['content-type'] = $_SERVER['CONTENT_TYPE']; }
        $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
        if ($method === 'POST' && $target === '/admin/statements/import' && $contentType === 'multipart/form-data') {
            if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > DailyStatements::MAX_BYTES + 65536) {
                throw new HttpError(413, 'body_too_large');
            }
            return new self($method, $target, $headers, '', $_SERVER['REMOTE_ADDR'] ?? '',
                $_POST, $_FILES);
        }
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384) {
            throw new HttpError(413, 'body_too_large');
        }
        $body = file_get_contents('php://input', false, null, 0, 16385);
        if ($body === false || strlen($body) > 16384) {
            throw new HttpError(413, 'body_too_large');
        }
        return new self($method, $target, $headers, $body, $_SERVER['REMOTE_ADDR'] ?? '');
    }

    public function json(): array
    {
        $type = strtolower(trim(explode(';', $this->headers['content-type'] ?? '')[0]));
        if ($type !== 'application/json') {
            throw new HttpError(415, 'json_required');
        }
        try {
            $value = json_decode($this->body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'invalid_json');
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new HttpError(400, 'json_object_required');
        }
        return $value;
    }
}
