<?php

declare(strict_types=1);

namespace SporkRun;

final class Webhook
{
    /**
     * Verify an incoming `X-Spork-Signature` header (`t=<unix>,v1=<hex>`) in constant time.
     */
    public static function verifySignature(
        string $rawBody,
        ?string $signatureHeader,
        string $webhookSecret,
        int $toleranceSeconds = 300,
        ?int $nowSec = null,
    ): bool {
        if ($signatureHeader === null || $signatureHeader === '' || $webhookSecret === '') {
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
            if ($k === 't' && ctype_digit($v)) {
                $ts = (int) $v;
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
}
