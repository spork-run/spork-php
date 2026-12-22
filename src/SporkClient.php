<?php

declare(strict_types=1);

namespace SporkRun;

use InvalidArgumentException;
use RuntimeException;

final class SporkClient implements SporkClientInterface
{
    public const SDK_VERSION = '0.3.0';
    private const SDK_HEADER = 'spork-php/' . self::SDK_VERSION;

    private const IDEMPOTENT_TOOL_PATHS = [
        Constants::ENDPOINT_BG_REMOVE => true,
        Constants::ENDPOINT_IMAGE => true,
        Constants::ENDPOINT_PDF => true,
        Constants::ENDPOINT_SCREENSHOT => true,
        Constants::ENDPOINT_MARKDOWN => true,
        Constants::ENDPOINT_EXTRACT => true,
        Constants::ENDPOINT_TRANSCRIBE => true,
        Constants::ENDPOINT_IMAGE_GENERATE => true,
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
        #[\SensitiveParameter] ?string $apiKey = null,
        string $baseUrl = Constants::DEFAULT_BASE_URL,
        float $timeoutSeconds = 60.0,
        int $maxRetries = 2,
        bool $autoIdempotencyKey = false,
        ?callable $transport = null,
    ) {
        $rawKey = $apiKey ?? (getenv('SPORK_API_KEY') !== false ? (string) getenv('SPORK_API_KEY') : '');
        $trimmedKey = trim($rawKey, " \t");
        if ($trimmedKey === '') {
            throw new InvalidArgumentException('SporkClient requires a non-empty apiKey (or SPORK_API_KEY env var).');
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $trimmedKey) === 1) {
            throw new InvalidArgumentException('SporkClient apiKey must not contain control characters.');
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $baseUrl) === 1) {
            throw new InvalidArgumentException('SporkClient baseUrl must not contain control characters.');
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

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => '[REDACTED]',
            'baseUrl' => $this->baseUrl,
            'timeoutSeconds' => $this->timeoutSeconds,
            'maxRetries' => $this->maxRetries,
            'autoIdempotencyKey' => $this->autoIdempotencyKey,
        ];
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
     * @param array<string, mixed> $fields
     * @return array{contentType: string, body: string}
     */
    private static function encodeMultipart(
        string $fileField,
        string $fileBytes,
        string $filename,
        string $fileContentType,
        array $fields,
        string $mode,
    ): array {
        $boundary = 'spork-' . bin2hex(random_bytes(16));
        $parts = [];
        $parts[] = self::multipartFilePart($boundary, $fileField, $fileBytes, $filename, $fileContentType);

        $merged = array_merge($fields, ['response' => $mode]);
        foreach ($merged as $k => $v) {
            if ($v === null) {
                continue;
            }
            $safeKey = str_replace(['"', "\r", "\n"], '', (string) $k);
            if ($v instanceof FileUpload) {
                $parts[] = self::multipartFilePart($boundary, $safeKey, $v->data, $v->filename, $v->contentType);
                continue;
            }
            if (is_bool($v)) {
                $val = $v ? 'true' : 'false';
            } elseif (is_array($v)) {
                $val = json_encode($v, JSON_THROW_ON_ERROR);
            } else {
                $val = (string) $v;
            }
            $parts[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$safeKey}\"\r\n\r\n"
                . $val . "\r\n";
        }
        $parts[] = "--{$boundary}--\r\n";

        return [
            'contentType' => 'multipart/form-data; boundary=' . $boundary,
            'body' => implode('', $parts),
        ];
    }

    private static function multipartFilePart(string $boundary, string $field, string $bytes, string $filename, string $contentType): string
    {
        $safeName = str_replace(['"', "\r", "\n"], '', $filename);
        if ($safeName === '') {
            $safeName = 'upload';
        }
        $safeCt = str_replace(["\r", "\n"], '', $contentType);
        if ($safeCt === '') {
            $safeCt = 'application/octet-stream';
        }

        return "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"{$field}\"; filename=\"{$safeName}\"\r\n"
            . "Content-Type: {$safeCt}\r\n\r\n"
            . $bytes . "\r\n";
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
            throw new SporkTransportException('Failed to initialize cURL.');
        }

        $respHeaders = [];
        $headerLines = ['Expect:'];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_CONNECTTIMEOUT_MS => min(10_000, (int) round($timeoutSeconds * 1000)),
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
            $errno = curl_errno($ch);
            throw new SporkTransportException('Spork HTTP transport error: ' . $err, $errno);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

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
        ?string $rawBody = null,
        ?string $contentType = null,
    ): array {
        $cleanPath = explode('?', $path, 2)[0];
        if ($idempotencyKey !== null) {
            $idempotencyKey = trim($idempotencyKey);
            if ($idempotencyKey !== '' && (strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 128 || preg_match('/[^\x20-\x7e]/', $idempotencyKey) === 1)) {
                throw new InvalidArgumentException('Idempotency key must be 8-128 printable ASCII characters without spaces.');
            }
        }
        if ($payload !== null) {
            foreach ($payload as $v) {
                if ($v instanceof FileUpload) {
                    throw new InvalidArgumentException('FileUpload values are only supported by the multipart *File methods.');
                }
            }
        }
        if (($idempotencyKey === null || $idempotencyKey === '') && $this->autoIdempotencyKey && $method === 'POST' && isset(self::IDEMPOTENT_TOOL_PATHS[$cleanPath])) {
            $idempotencyKey = self::newIdempotencyKey();
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => $accept,
            'User-Agent' => self::SDK_HEADER,
            'X-Spork-SDK' => self::SDK_HEADER,
        ];
        $encoded = $rawBody;
        if ($encoded !== null) {
            if ($contentType !== null && $contentType !== '') {
                $headers['Content-Type'] = $contentType;
            }
        } elseif ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
            // An empty PHP array would encode as a JSON list (`[]`); request bodies are always objects.
            $encoded = $payload === [] ? '{}' : json_encode($payload, JSON_THROW_ON_ERROR);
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
                    $normalizedHeaders[strtolower((string) $k)] = is_array($v) ? implode(', ', $v) : (string) $v;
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
                usleep((int) min(4_000_000, 300_000 * (2 ** $i)) + random_int(0, 400_000));
                continue;
            }

            $status = $last['status'];
            if (!$canRetry || $i === $attempts - 1 || !in_array($status, [429, 502, 503, 504], true)) {
                return $last;
            }
            $retryAfter = self::parseRetryAfter($last['headers']['retry-after'] ?? null);
            if ($retryAfter !== null && $retryAfter > 30) {
                return $last;
            }
            $jitterUs = random_int(0, 400_000);
            $delayUs = ($retryAfter !== null && $retryAfter > 0)
                ? ($retryAfter * 1_000_000) + $jitterUs
                : (int) min(4_000_000, 300_000 * (2 ** $i)) + $jitterUs;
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
        if ($trimmed === '') {
            return null;
        }
        if (ctype_digit($trimmed)) {
            return (int) $trimmed;
        }
        $parsed = strtotime($trimmed);
        if ($parsed !== false) {
            return max(0, $parsed - time());
        }

        return null;
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $res
     */
    private static function throwApiError(array $res): never
    {
        $status = $res['status'];
        $headers = $res['headers'];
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
            self::parseRetryAfter($headers['retry-after'] ?? null)
                ?? (is_int($decoded['retry_after_seconds'] ?? null) && $decoded['retry_after_seconds'] >= 0 ? $decoded['retry_after_seconds'] : null),
            $res['body'] !== '' ? substr($res['body'], 0, 2000) : null,
        );
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $res
     * @return array<string, mixed>
     */
    private static function decodeJsonResponse(array $res): array
    {
        if ($res['status'] < 200 || $res['status'] >= 300) {
            self::throwApiError($res);
        }
        $decoded = $res['body'] !== '' ? json_decode($res['body'], true) : [];
        if (!is_array($decoded)) {
            throw new SporkApiException($res['status'], 'invalid_response', 'Spork API returned non-JSON body on 2xx response.', $res['headers']['x-request-id'] ?? null);
        }

        return $decoded;
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $res
     */
    private static function decodeBinaryResponse(array $res): BinaryResult
    {
        if ($res['status'] < 200 || $res['status'] >= 300) {
            self::throwApiError($res);
        }
        $headers = $res['headers'];
        $creditsRaw = $headers['x-credits-charged'] ?? '0';
        $resultUrl = $headers['x-result-url'] ?? null;

        return new BinaryResult(
            data: $res['body'],
            contentType: $headers['content-type'] ?? 'application/octet-stream',
            jobId: $headers['x-job-id'] ?? null,
            creditsCharged: ctype_digit($creditsRaw) ? (int) $creditsRaw : 0,
            resultUrl: ($resultUrl !== null && $resultUrl !== '') ? $resultUrl : null,
            creditsRemaining: self::parseIntHeader($headers['x-credits-remaining'] ?? null),
            requestId: $headers['x-request-id'] ?? null,
            partialLoad: strtolower($headers['x-partial-load'] ?? '') === 'true',
        );
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $res
     */
    private static function decodeRawTextResponse(array $res): RawTextResult
    {
        if ($res['status'] < 200 || $res['status'] >= 300) {
            self::throwApiError($res);
        }
        $headers = $res['headers'];
        $creditsRaw = $headers['x-credits-charged'] ?? '0';

        return new RawTextResult(
            text: $res['body'],
            contentType: $headers['content-type'] ?? 'text/plain; charset=utf-8',
            jobId: $headers['x-job-id'] ?? null,
            creditsCharged: ctype_digit($creditsRaw) ? (int) $creditsRaw : 0,
            creditsRemaining: self::parseIntHeader($headers['x-credits-remaining'] ?? null),
            requestId: $headers['x-request-id'] ?? null,
        );
    }

    private static function parseIntHeader(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if (preg_match('/^-?\d{1,15}$/', $trimmed) !== 1) {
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
        return self::decodeJsonResponse($this->execute($method, $path, $payload, 'application/json', $idempotencyKey));
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function requestBinary(string $method, string $path, ?array $payload = null, ?string $idempotencyKey = null): BinaryResult
    {
        return self::decodeBinaryResponse($this->execute($method, $path, $payload, 'application/octet-stream, image/*, application/pdf', $idempotencyKey));
    }

    /** @return array<string, mixed> */
    public function getBalance(): array
    {
        return $this->requestJson('GET', Constants::ENDPOINT_BALANCE);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function estimateCost(array $params): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_ESTIMATE, $params);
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

        return $this->requestJson('GET', Constants::ENDPOINT_JOBS . '?' . http_build_query($query));
    }

    /** @return array<string, mixed> */
    public function getJob(string $jobId): array
    {
        return $this->requestJson('GET', Constants::ENDPOINT_JOBS . '/' . rawurlencode($jobId));
    }

    /** @return array<string, mixed> */
    public function deleteJob(string $jobId): array
    {
        return $this->requestJson('DELETE', Constants::ENDPOINT_JOBS . '/' . rawurlencode($jobId));
    }

    public function downloadJob(string $jobId): BinaryResult
    {
        return $this->requestBinary('GET', Constants::ENDPOINT_JOBS . '/' . rawurlencode($jobId) . '/download');
    }

    /** @return array<string, mixed> */
    public function getUsage(int $days = 30): array
    {
        return $this->requestJson('GET', Constants::ENDPOINT_USAGE . '?days=' . max(1, min(30, $days)));
    }

    /** @return array<string, mixed> */
    public function getBillingPacks(): array
    {
        return $this->requestJson('GET', Constants::ENDPOINT_BILLING_PACKS);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function removeBackground(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_BG_REMOVE, array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function removeBackgroundBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', Constants::ENDPOINT_BG_REMOVE, array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function removeBackgroundFile(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): array
    {
        $mp = self::encodeMultipart('image_file', $fileBytes, $filename, $contentType, $params, 'json');

        return self::decodeJsonResponse($this->execute('POST', Constants::ENDPOINT_BG_REMOVE, null, 'application/json', $idempotencyKey, $mp['body'], $mp['contentType']));
    }

    /** @param array<string, mixed> $params */
    public function removeBackgroundFileBinary(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): BinaryResult
    {
        $mp = self::encodeMultipart('image_file', $fileBytes, $filename, $contentType, $params, 'binary');

        return self::decodeBinaryResponse($this->execute('POST', Constants::ENDPOINT_BG_REMOVE, null, 'application/octet-stream, image/*', $idempotencyKey, $mp['body'], $mp['contentType']));
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function imageTransform(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_IMAGE, array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function imageTransformBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', Constants::ENDPOINT_IMAGE, array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function imageTransformFile(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): array
    {
        $mp = self::encodeMultipart('image_file', $fileBytes, $filename, $contentType, $params, 'json');

        return self::decodeJsonResponse($this->execute('POST', Constants::ENDPOINT_IMAGE, null, 'application/json', $idempotencyKey, $mp['body'], $mp['contentType']));
    }

    /** @param array<string, mixed> $params */
    public function imageTransformFileBinary(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): BinaryResult
    {
        $mp = self::encodeMultipart('image_file', $fileBytes, $filename, $contentType, $params, 'binary');

        return self::decodeBinaryResponse($this->execute('POST', Constants::ENDPOINT_IMAGE, null, 'application/octet-stream, image/*', $idempotencyKey, $mp['body'], $mp['contentType']));
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function htmlToPdf(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_PDF, array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function htmlToPdfBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', Constants::ENDPOINT_PDF, array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function screenshot(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_SCREENSHOT, array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function screenshotBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', Constants::ENDPOINT_SCREENSHOT, array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function urlToMarkdown(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_MARKDOWN, $params, $idempotencyKey);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function urlToJson(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_EXTRACT, $params, $idempotencyKey);
    }

    /**
     * Accept header for raw transcripts. The API falls back to Accept when response_format is
     * unset, so send exactly one type: plain text unless SRT or VTT was requested.
     *
     * @param array<string, mixed> $params
     */
    private static function rawTranscriptAccept(array $params): string
    {
        $format = is_string($params['response_format'] ?? null) ? strtolower(trim($params['response_format'])) : '';

        return match ($format) {
            'vtt' => 'text/vtt',
            'srt' => 'application/x-subrip',
            default => 'text/plain',
        };
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function transcribe(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_TRANSCRIBE, array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function transcribeRaw(array $params, ?string $idempotencyKey = null): RawTextResult
    {
        return self::decodeRawTextResponse($this->execute(
            'POST',
            Constants::ENDPOINT_TRANSCRIBE,
            array_merge($params, ['response' => 'raw']),
            self::rawTranscriptAccept($params),
            $idempotencyKey,
        ));
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function transcribeFile(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): array
    {
        $mp = self::encodeMultipart('file', $fileBytes, $filename, $contentType, $params, 'json');

        return self::decodeJsonResponse($this->execute('POST', Constants::ENDPOINT_TRANSCRIBE, null, 'application/json', $idempotencyKey, $mp['body'], $mp['contentType']));
    }

    /** @param array<string, mixed> $params */
    public function transcribeFileRaw(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): RawTextResult
    {
        $mp = self::encodeMultipart('file', $fileBytes, $filename, $contentType, $params, 'raw');

        return self::decodeRawTextResponse($this->execute(
            'POST',
            Constants::ENDPOINT_TRANSCRIBE,
            null,
            self::rawTranscriptAccept($params),
            $idempotencyKey,
            $mp['body'],
            $mp['contentType'],
        ));
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function generateImage(array $params, ?string $idempotencyKey = null): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_IMAGE_GENERATE, array_merge($params, ['response' => 'json']), $idempotencyKey);
    }

    /** @param array<string, mixed> $params */
    public function generateImageBinary(array $params, ?string $idempotencyKey = null): BinaryResult
    {
        return $this->requestBinary('POST', Constants::ENDPOINT_IMAGE_GENERATE, array_merge($params, ['response' => 'binary']), $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function getWebhookSecret(): array
    {
        return $this->requestJson('GET', Constants::ENDPOINT_WEBHOOK_SECRET);
    }

    /** @return array<string, mixed> */
    public function rotateWebhookSecret(): array
    {
        return $this->requestJson('POST', Constants::ENDPOINT_WEBHOOK_SECRET_ROTATE, []);
    }

    /** @return array<string, mixed> */
    public function testWebhook(string $webhookUrl, ?string $webhookFormat = null): array
    {
        $payload = ['webhook_url' => $webhookUrl];
        if ($webhookFormat !== null && $webhookFormat !== '') {
            $payload['webhook_format'] = $webhookFormat;
        }

        return $this->requestJson('POST', Constants::ENDPOINT_WEBHOOK_TEST, $payload);
    }

    /** @return array<string, mixed> */
    public function listWebhookDeliveries(int $limit = 25): array
    {
        return $this->requestJson('GET', Constants::ENDPOINT_WEBHOOK_DELIVERIES . '?limit=' . max(1, min(100, $limit)));
    }
}
