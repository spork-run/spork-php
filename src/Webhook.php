<?php

declare(strict_types=1);

namespace SporkRun;

final class Webhook
{
    public const ID_HEADER = 'webhook-id';
    public const TIMESTAMP_HEADER = 'webhook-timestamp';
    public const SIGNATURE_HEADER = 'webhook-signature';

    /**
     * @param array<string, string|list<string>|null> $headers
     */
    private static function getHeader(array $headers, string $name): string
    {
        $target = strtolower($name);
        foreach ($headers as $k => $v) {
            if (!is_string($k) || strtolower($k) !== $target) {
                continue;
            }
            if (is_array($v)) {
                $first = $v[0] ?? '';

                return is_string($first) ? trim($first) : '';
            }

            return is_string($v) ? trim($v) : '';
        }

        return '';
    }

    private static function decodeBase64Strict(string $value): ?string
    {
        if ($value === '' || strlen($value) % 4 !== 0 || preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode($value, true);
        if ($decoded === false || $decoded === '') {
            return null;
        }

        return $decoded;
    }

    private static function decodeWebhookSecret(string $webhookSecret): string
    {
        if (str_starts_with($webhookSecret, 'whsec_')) {
            $decoded = self::decodeBase64Strict(substr($webhookSecret, 6));
            if ($decoded !== null) {
                return $decoded;
            }
        }

        return $webhookSecret;
    }

    /**
     * Verify incoming Standard Webhooks headers (`webhook-id`, `webhook-timestamp`, `webhook-signature`)
     * in constant time using HMAC-SHA256 over `${id}.${timestamp}.${rawBody}`.
     *
     * @param array<string, string|list<string>|null>|null $headers
     */
    public static function verifySignature(
        string $rawBody,
        ?array $headers,
        ?string $webhookSecret,
        int $toleranceSeconds = 300,
        ?int $nowSec = null,
    ): bool {
        if ($headers === null || $headers === [] || $webhookSecret === null || $webhookSecret === '' || $toleranceSeconds < 0) {
            return false;
        }

        $webhookId = self::getHeader($headers, self::ID_HEADER);
        $webhookTs = self::getHeader($headers, self::TIMESTAMP_HEADER);
        $webhookSig = self::getHeader($headers, self::SIGNATURE_HEADER);
        if ($webhookId === '' || $webhookTs === '' || $webhookSig === '') {
            return false;
        }
        if (!ctype_digit($webhookTs)) {
            return false;
        }
        $ts = filter_var($webhookTs, FILTER_VALIDATE_INT);
        if ($ts === false || $ts <= 0) {
            return false;
        }

        $current = $nowSec ?? time();
        if (abs($current - $ts) > $toleranceSeconds) {
            return false;
        }

        $signatures = [];
        foreach (preg_split('/\s+/', $webhookSig) ?: [] as $part) {
            $comma = strpos($part, ',');
            if ($comma === false || $comma <= 0) {
                continue;
            }
            $ver = substr($part, 0, $comma);
            $b64 = substr($part, $comma + 1);
            if ($ver !== 'v1' || count($signatures) >= 5) {
                continue;
            }
            $decoded = self::decodeBase64Strict($b64);
            if ($decoded !== null && strlen($decoded) === 32) {
                $signatures[] = $decoded;
            }
        }

        if ($signatures === []) {
            return false;
        }

        $keyBytes = self::decodeWebhookSecret($webhookSecret);
        $expected = hash_hmac('sha256', $webhookId . '.' . $webhookTs . '.' . $rawBody, $keyBytes, true);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify Standard Webhooks headers and decode the JSON webhook payload.
     *
     * @param array<string, string|list<string>|null>|null $headers
     * @return array<string, mixed>
     */
    public static function parseEvent(
        string $rawBody,
        ?array $headers,
        ?string $webhookSecret,
        int $toleranceSeconds = 300,
        ?int $nowSec = null,
    ): array {
        if (!self::verifySignature($rawBody, $headers, $webhookSecret, $toleranceSeconds, $nowSec)) {
            throw new SporkApiException(401, 'invalid_webhook_signature', 'Invalid or expired Standard Webhooks signature.');
        }
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            throw new SporkApiException(400, 'invalid_webhook_payload', 'Webhook payload is not valid JSON.');
        }

        return $decoded;
    }
}
