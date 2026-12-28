<?php
declare(strict_types=1);
namespace Cashier;

final class Form
{
    public static function parse(string $encoded): array
    {
        if ($encoded === '' || strlen($encoded) > 16384 || preg_match('/%(?![0-9a-fA-F]{2})/', $encoded)) {
            throw new HttpError(400, 'invalid_form');
        }
        $fields = [];
        foreach (explode('&', $encoded) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $key = urldecode($key);
            $value = urldecode($value);
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $key) ||
                isset($fields[$key]) || strlen($value) > 2048 || count($fields) >= 32) {
                throw new HttpError(400, 'invalid_form');
            }
            $fields[$key] = $value;
        }
        return $fields;
    }

    public static function fromPost(Request $request): array
    {
        $type = strtolower(trim(explode(';', $request->headers['content-type'] ?? '')[0]));
        if ($type !== 'application/x-www-form-urlencoded') {
            throw new HttpError(415, 'form_required');
        }
        return self::parse($request->body);
    }
}
