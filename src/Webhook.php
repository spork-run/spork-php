<?php

declare(strict_types=1);

namespace SporkRun;

final class Webhook
{
    public const SIGNATURE_HEADER = 'X-Spork-Signature';

    /**
     * Verify an incoming `X-Spork-Signature` header (`t=<unix>,v1=<hex>`) in constant time.
     */
    public static function verifySignature(
        string $rawBody,
        ?string $signatureHeader,
        ?string $webhookSecret,
        int $toleranceSeconds = 300,
        ?int $nowSec = null,
    ): bool {
        if ($signatureHeader === null || $signatureHeader === '' || $webhookSecret === null || $webhookSecret === '' || $toleranceSeconds < 0) {
            return false;
        }

        $ts = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $eq = strpos($part, '=');
            if ($eq === false || $eq <= 0) {
                continue;
            }
            $k = trim(substr($part, 0, $eq));
            $v = trim(substr($part, $eq + 1));
            if ($k === 't') {
                if ($ts !== null || !ctype_digit($v)) {
                    return false;
                }
                $parsed = filter_var($v, FILTER_VALIDATE_INT);
                if ($parsed === false || $parsed <= 0) {
                    return false;
                }
                $ts = $parsed;
            } elseif ($k === 'v1' && preg_match('/^[0-9a-fA-F]{64}$/', $v) === 1 && count($signatures) < 5) {
                $signatures[] = strtolower($v);
            }
        }

        if ($ts === null || $signatures === []) {
            return false;
        }

        $current = $nowSec ?? time();
        if (abs($current - $ts) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $ts . '.' . $rawBody, $webhookSecret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify `X-Spork-Signature` and decode the JSON webhook payload.
     *
     * @return array<string, mixed>
     */
    public static function parseEvent(
        string $rawBody,
        ?string $signatureHeader,
        ?string $webhookSecret,
        int $toleranceSeconds = 300,
        ?int $nowSec = null,
    ): array {
        if (!self::verifySignature($rawBody, $signatureHeader, $webhookSecret, $toleranceSeconds, $nowSec)) {
            throw new SporkApiException(401, 'invalid_webhook_signature', 'Invalid or expired X-Spork-Signature header.');
        }
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            throw new SporkApiException(400, 'invalid_webhook_payload', 'Webhook payload is not valid JSON.');
        }

        return $decoded;
    }
}
