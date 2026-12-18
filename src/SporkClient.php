<?php

declare(strict_types=1);

namespace SporkRun;

use InvalidArgumentException;
use RuntimeException;

/**
 * Official zero-dependency PHP SDK for Spork API (`spork-run/spork-php`).
 *
 * Uses ext-curl by default (refusing automatic 3xx redirects so Bearer keys never leak),
 * or accepts any custom HTTP callable `$transport` (for Guzzle, Symfony HttpClient, PSR-18 wrappers, or tests).
 */
final class SporkClient
{
    public const SDK_VERSION = '0.1.0';
    private const SDK_HEADER = 'spork-php/' . self::SDK_VERSION;

    private const IDEMPOTENT_TOOL_PATHS = [
        '/v1/bg-remove' => true,
        '/v1/image' => true,
        '/v1/pdf' => true,
        '/v1/screenshot' => true,
        '/v1/markdown' => true,
        '/v1/extract' => true,
        '/v1/transcribe' => true,
        '/v1/image-generate' => true,
    ];

    private string $apiKey;
    private string $baseUrl;
    private float $timeoutSeconds;
    private int $maxRetries;
    private bool $autoIdempotencyKey;

    /** @var callable(string, string, array<string, string>, ?string, float): array{status: int, headers: array<string, string>, body: string} */
    private $transport;

    /**
     * @param callable(string, string, array<string, string>, ?string, float): array{status: int, headers: array<string, string>, body: string}|null $transport
     */
    public function __construct(
        string $apiKey,
        string $baseUrl = 'https://api.spork.run',
        float $timeoutSeconds = 60.0,
        int $maxRetries = 2,
        bool $autoIdempotencyKey = false,
        ?callable $transport = null,
    ) {
        $trimmedKey = trim($apiKey);
        if ($trimmedKey === '') {
            throw new InvalidArgumentException('SporkClient requires a non-empty apiKey.');
        }
        $trimmedBase = rtrim(trim($baseUrl), '/');
        $scheme = parse_url($trimmedBase, PHP_URL_SCHEME);
        $host = parse_url($trimmedBase, PHP_URL_HOST);
        if (!in_array($scheme, ['https', 'http'], true) || !is_string($host) || $host === '') {
            throw new InvalidArgumentException('SporkClient baseUrl must be a valid https:// or http:// URL.');
        }

        $this->apiKey = $trimmedKey;
        $this->baseUrl = $trimmedBase;
        $this->timeoutSeconds = max(1.0, $timeoutSeconds);
        $this->maxRetries = max(0, min(5, $maxRetries));
        $this->autoIdempotencyKey = $autoIdempotencyKey;
        $this->transport = $transport ?? [$this, 'curlTransport'];
    }

    public static function newIdempotencyKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function curlTransport(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeoutSeconds,
    ): array {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        $respHeaders = [];
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT_MS => (int) round($timeoutSeconds * 1000),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$respHeaders): int {
                $len = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $len;
            },
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('Spork HTTP transport error: ' . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'headers' => $respHeaders,
            'body' => (string) $raw,
        ];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function execute(
        string $method,
        string $path,
        ?array $payload,
        string $accept,
        ?string $idempotencyKey = null,
    ): array {
        $cleanPath = explode('?', $path, 2)[0];
        if (($idempotencyKey === null || $idempotencyKey === '') && $this->autoIdempotencyKey && $method === 'POST' && isset(self::IDEMPOTENT_TOOL_PATHS[$cleanPath])) {
            $idempotencyKey = self::newIdempotencyKey();
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => $accept,
            'User-Agent' => self::SDK_HEADER,
            'X-Spork-SDK' => self::SDK_HEADER,
        ];
        $encoded = null;
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $canRetry = $method === 'GET' || ($idempotencyKey !== null && $idempotencyKey !== '' && isset(self::IDEMPOTENT_TOOL_PATHS[$cleanPath]));
        $attempts = $canRetry ? 1 + $this->maxRetries : 1;
        $url = $this->baseUrl . $path;

        $last = ['status' => 0, 'headers' => [], 'body' => ''];
        for ($i = 0; $i < $attempts; $i++) {
            try {
                $res = ($this->transport)($method, $url, $headers, $encoded, $this->timeoutSeconds);
                $normalizedHeaders = [];
                foreach ($res['headers'] as $k => $v) {
                    $normalizedHeaders[strtolower((string) $k)] = (string) $v;
                }
                $last = [
                    'status' => (int) $res['status'],
                    'headers' => $normalizedHeaders,
                    'body' => (string) $res['body'],
                ];
            } catch (RuntimeException $e) {
                if (!$canRetry || $i === $attempts - 1) {
                    throw $e;
                }
                usleep((int) min(4_000_000, 300_000 * (2 ** $i)));
                continue;
            }

            $status = $last['status'];
            if (!$canRetry || $i === $attempts - 1 || !in_array($status, [429, 502, 503], true)) {
                return $last;
            }
            $retryAfter = self::parseRetryAfter($last['headers']['retry-after'] ?? null);
            if ($status === 429 && $retryAfter !== null && $retryAfter > 30) {
                return $last;
            }
            $delayUs = ($retryAfter !== null && $retryAfter > 0)
                ? min(15_000_000, $retryAfter * 1_000_000)
                : (int) min(4_000_000, 300_000 * (2 ** $i));
            usleep($delayUs);
        }

        return $last;
    }

    private static function parseRetryAfter(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }

        return (int) $trimmed;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function requestJson(string $method, string $path, ?array $payload = null, ?string $idempotencyKey = null): array
    {
        $res = $this->execute($method, $path, $payload, 'application/json', $idempotencyKey);
        $status = $res['status'];
        $headers = $res['headers'];
        $decoded = $res['body'] !== '' ? json_decode($res['body'], true) : [];
        if (!is_array($decoded)) {
            if ($status >= 200 && $status < 300) {
                throw new SporkApiException($status, 'invalid_response', 'Spork API returned non-JSON body on 2xx response.', $headers['x-request-id'] ?? null);
            }
            $decoded = [];
        }
        if ($status < 200 || $status >= 300) {
            throw new SporkApiException(
                $status,
                is_string($decoded['error'] ?? null) ? $decoded['error'] : 'http_' . $status,
                is_string($decoded['message'] ?? null) ? $decoded['message'] : 'Spork API error (HTTP ' . $status . ')',
                $headers['x-request-id'] ?? null,
                $decoded,
                self::parseRetryAfter($headers['retry-after'] ?? null),
            );
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function requestBinary(string $method, string $path, ?array $payload = null, ?string $idempotencyKey = null): BinaryResult
    {
        $res = $this->execute($method, $path, $payload, 'application/octet-stream, image/*, application/pdf', $idempotencyKey);
        $status = $res['status'];
        $headers = $res['headers'];
        if ($status < 200 || $status >= 300) {
            $decoded = $res['body'] !== '' ? json_decode($res['body'], true) : [];
            if (!is_array($decoded)) {
                $decoded = [];
            }
            throw new SporkApiException(
                $status,
                is_string($decoded['error'] ?? null) ? $decoded['error'] : 'http_' . $status,
                is_string($decoded['message'] ?? null) ? $decoded['message'] : 'Spork API error (HTTP ' . $status . ')',
                $headers['x-request-id'] ?? null,
                $decoded,
                self::parseRetryAfter($headers['retry-after'] ?? null),
            );
        }

        $creditsRaw = $headers['x-credits-charged'] ?? '0';
        $resultUrl = $headers['x-result-url'] ?? null;

        return new BinaryResult(
            data: $res['body'],
            contentType: $headers['content-type'] ?? 'application/octet-stream',
            jobId: $headers['x-job-id'] ?? null,
            creditsCharged: ctype_digit($creditsRaw) ? (int) $creditsRaw : 0,
            resultUrl: ($resultUrl !== null && $resultUrl !== '') ? $resultUrl : null,
        );
    }

    // --- 0-Credit Inspection & Job Lifecycle ---

    /** @return array<string, mixed> */
    public function getBalance(): array
    {
        return $this->requestJson('GET', '/v1/balance');
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function estimateCost(array $params): array
    {
        return $this->requestJson('POST', '/v1/estimate', $params);
    }

    /** @return array<string, mixed> */
    public function listJobs(int $limit = 25, ?string $tool = null, ?string $status = null, ?string $cursor = null): array
    {
        $query = ['limit' => max(1, min(50, $limit))];
        if ($tool !== null && $tool !== '') {
            $query['tool'] = $tool;
        }
        if ($status !== null && $status !== '') {
            $query['status'] = $status;
        }
        if ($cursor !== null && $cursor !== '') {
            $query['cursor'] = $cursor;
        }

        return $this->requestJson('GET', '/v1/jobs?' . http_build_query($query));
    }

    /** @return array<string, mixed> */
    public function getJob(string $jobId): array
    {
        return $this->requestJson('GET', '/v1/jobs/' . rawurlencode($jobId));
    }

    /** @return array<string, mixed> */
    public function deleteJob(string $jobId): array
    {
        return $this->requestJson('DELETE', '/v1/jobs/' . rawurlencode($jobId));
    }

    public function downloadJob(string $jobId): BinaryResult
    {
        return $this->requestBinary('GET', '/v1/jobs/' . rawurlencode($jobId) . '/download');
    }

    /** @return array<string, mixed> */
    public function getUsage(int $days = 30): array
    {
        return $this->requestJson('GET', '/v1/usage?days=' . max(1, min(30, $days)));
    }

    /** @return array<string, mixed> */
    public function getBillingPacks(): array
    {
        return $this->requestJson('GET', '/v1/billing/packs');
    }

    // --- Paid Media & Web Tools ---

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function removeBackground(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', '/v1/bg-remove', array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function removeBackgroundBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', '/v1/bg-remove', array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function imageTransform(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', '/v1/image', array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function imageTransformBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', '/v1/image', array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function htmlToPdf(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', '/v1/pdf', array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function htmlToPdfBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', '/v1/pdf', array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function screenshot(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', '/v1/screenshot', array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function screenshotBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', '/v1/screenshot', array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function urlToMarkdown(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', '/v1/markdown', $params, $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function urlToJson(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', '/v1/extract', $params, $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function transcribe(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', '/v1/transcribe', $params, $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function generateImage(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', '/v1/image-generate', array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function generateImageBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', '/v1/image-generate', array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    // --- Webhooks ---

    /** @return array<string, mixed> */
    public function getWebhookSecret(): array
    {
        return $this->requestJson('GET', '/v1/webhooks/secret');
    }

    /** @return array<string, mixed> */
    public function rotateWebhookSecret(): array
    {
        return $this->requestJson('POST', '/v1/webhooks/secret/rotate', []);
    }

    /** @return array<string, mixed> */
    public function testWebhook(string $webhookUrl): array
    {
        return $this->requestJson('POST', '/v1/webhooks/test', ['webhook_url' => $webhookUrl]);
    }

    /** @return array<string, mixed> */
    public function listWebhookDeliveries(int $limit = 25): array
    {
        return $this->requestJson('GET', '/v1/webhooks/deliveries?limit=' . max(1, min(100, $limit)));
    }
}
