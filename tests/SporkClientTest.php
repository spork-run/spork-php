<?php

declare(strict_types=1);

namespace SporkRun\Tests;

use PHPUnit\Framework\TestCase;
use SporkRun\FileUpload;
use SporkRun\SporkApiException;
use SporkRun\SporkClient;
use SporkRun\Webhook;

final class SporkClientTest extends TestCase
{
    public function testScreenshotAuthAndIdempotency(): void
    {
        $captured = [];
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            transport: static function (string $method, string $url, array $headers, ?string $body) use (&$captured): array {
                $captured = compact('method', 'url', 'headers', 'body');

                return [
                    'status' => 200,
                    'headers' => ['content-type' => 'application/json', 'x-request-id' => 'req_1'],
                    'body' => json_encode(['job_id' => 'job_1', 'credits_used' => 1, 'url' => 'https://cdn.spork.run/1.png'], JSON_THROW_ON_ERROR),
                ];
            }
        );

        $res = $client->screenshot(['url' => 'https://example.com'], 'idem-key-1');
        $this->assertSame('job_1', $res['job_id']);
        $this->assertSame('POST', $captured['method']);
        $this->assertSame('https://api.spork.run/v1/screenshot', $captured['url']);
        $this->assertSame('Bearer spork_live_abc', $captured['headers']['Authorization']);
        $this->assertSame('idem-key-1', $captured['headers']['Idempotency-Key']);
        $this->assertStringStartsWith('spork-php/', $captured['headers']['X-Spork-SDK']);
    }

    public function testEnvFallbackApiKey(): void
    {
        putenv('SPORK_API_KEY=spork_live_env_php');
        try {
            $gotAuth = '';
            $client = new SporkClient(
                transport: static function (string $method, string $url, array $headers) use (&$gotAuth): array {
                    $gotAuth = $headers['Authorization'] ?? '';

                    return ['status' => 200, 'headers' => [], 'body' => '{"credits_remaining":100}'];
                }
            );
            $bal = $client->getBalance();
            $this->assertSame(100, $bal['credits_remaining']);
            $this->assertSame('Bearer spork_live_env_php', $gotAuth);
        } finally {
            putenv('SPORK_API_KEY');
        }
    }

    public function testRetries429WithIdenticalIdempotencyKey(): void
    {
        $keys = [];
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            autoIdempotencyKey: true,
            transport: static function (string $method, string $url, array $headers) use (&$keys): array {
                $keys[] = $headers['Idempotency-Key'] ?? '';
                if (count($keys) === 1) {
                    return [
                        'status' => 429,
                        'headers' => ['retry-after' => '0'],
                        'body' => '{"error":"concurrency_limit_exceeded","message":"Busy"}',
                    ];
                }

                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => '{"job_id":"job_2","markdown":"# Hello"}',
                ];
            }
        );

        $out = $client->urlToMarkdown(['url' => 'https://example.com']);
        $this->assertCount(2, $keys);
        $this->assertNotSame('', $keys[0]);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame('# Hello', $out['markdown']);
    }

    public function testBailsOutOnLongRetryAfterAndNoRetryWithoutKey(): void
    {
        $calls = 0;
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            autoIdempotencyKey: true,
            transport: static function () use (&$calls): array {
                $calls++;

                return [
                    'status' => 429,
                    'headers' => ['retry-after' => '60'],
                    'body' => '{"error":"rate_limited","message":"Too many requests"}',
                ];
            }
        );

        try {
            $client->screenshot(['url' => 'https://example.com']);
            $this->fail('Expected SporkApiException');
        } catch (SporkApiException $e) {
            $this->assertSame(1, $calls);
            $this->assertSame(60, $e->retryAfterSeconds);
            $this->assertTrue($e->isRateLimited());
            $this->assertTrue($e->isRetryable());
            $this->assertFalse($e->isInsufficientCredits());
        }

        $calls2 = 0;
        $client2 = new SporkClient(
            apiKey: 'spork_live_abc',
            transport: static function () use (&$calls2): array {
                $calls2++;

                return ['status' => 503, 'headers' => [], 'body' => '{"error":"unavailable","message":"Retry"}'];
            }
        );
        try {
            $client2->screenshot(['url' => 'https://example.com']);
            $this->fail('Expected SporkApiException');
        } catch (SporkApiException $e) {
            $this->assertSame(1, $calls2);
            $this->assertTrue($e->isRetryable());
        }
    }

    public function testHtml502ErrorPage(): void
    {
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            maxRetries: 0,
            transport: static fn (): array => [
                'status' => 502,
                'headers' => ['content-type' => 'text/html'],
                'body' => '<html><body>502 Bad Gateway</body></html>',
            ]
        );

        try {
            $client->getBalance();
            $this->fail('Expected SporkApiException');
        } catch (SporkApiException $e) {
            $this->assertSame(502, $e->status);
            $this->assertSame('http_502', $e->errorCode);
            $this->assertTrue($e->isRetryable());
        }
    }

    public function testMultipartFileUploads(): void
    {
        $seen = [];
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            transport: static function (string $method, string $url, array $headers, ?string $body) use (&$seen): array {
                $seen[] = ['url' => $url, 'ct' => $headers['Content-Type'] ?? '', 'body' => $body ?? ''];
                if (str_ends_with($url, '/v1/bg-remove')) {
                    return ['status' => 200, 'headers' => [], 'body' => '{"job_id":"job_bg","url":"https://cdn.spork.run/cut.png"}'];
                }
                if (str_ends_with($url, '/v1/image')) {
                    return ['status' => 200, 'headers' => ['content-type' => 'image/webp', 'x-job-id' => 'job_img', 'x-credits-charged' => '1'], 'body' => 'WEBP'];
                }

                return ['status' => 200, 'headers' => ['content-type' => 'text/vtt', 'x-job-id' => 'job_vtt', 'x-credits-charged' => '1'], 'body' => "WEBVTT\n\n00:00.000 --> 00:01.000\nHi\n"];
            }
        );

        $bg = $client->removeBackgroundFile('PNGDATA', 'photo.png', ['crop' => true], 'image/png');
        $this->assertSame('job_bg', $bg['job_id']);
        $this->assertStringStartsWith('multipart/form-data; boundary=', $seen[0]['ct']);
        $this->assertStringContainsString('name="image_file"; filename="photo.png"', $seen[0]['body']);
        $this->assertStringContainsString('PNGDATA', $seen[0]['body']);

        $img = $client->imageTransformFileBinary('JPGDATA', 'hero.jpg', ['width' => 600], 'image/jpeg');
        $this->assertSame('WEBP', $img->data);
        $this->assertStringContainsString('name="response"' . "\r\n\r\n" . 'binary', $seen[1]['body']);

        $vtt = $client->transcribeFileRaw('MP3DATA', 'clip.mp3', ['response_format' => 'vtt'], 'audio/mpeg');
        $this->assertStringStartsWith('WEBVTT', $vtt->text);
        $this->assertSame('job_vtt', $vtt->jobId);
        $this->assertStringContainsString('name="file"; filename="clip.mp3"', $seen[2]['body']);
    }

    public function testBinaryTranscribeRawAndApiException(): void
    {
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            transport: static function (string $method, string $url): array {
                if (str_ends_with($url, '/v1/pdf')) {
                    return [
                        'status' => 200,
                        'headers' => ['content-type' => 'application/pdf', 'x-job-id' => 'job_pdf', 'x-credits-charged' => '1'],
                        'body' => '%PDF-1.4',
                    ];
                }
                if (str_ends_with($url, '/v1/transcribe')) {
                    return [
                        'status' => 200,
                        'headers' => ['content-type' => 'application/x-subrip', 'x-job-id' => 'job_srt', 'x-credits-charged' => '2'],
                        'body' => "1\n00:00:00,000 --> 00:00:02,000\nHi\n",
                    ];
                }
                if ($method === 'DELETE' && str_ends_with($url, '/v1/jobs/job_pdf')) {
                    return ['status' => 200, 'headers' => [], 'body' => '{"purged":true,"job_id":"job_pdf","r2_deleted":true}'];
                }

                return [
                    'status' => 402,
                    'headers' => ['x-request-id' => 'req_402'],
                    'body' => '{"error":"insufficient_credits","message":"Top up"}',
                ];
            }
        );

        $bin = $client->htmlToPdfBinary(['html' => '<h1>Hi</h1>', 'store' => false]);
        $this->assertSame('%PDF-1.4', $bin->data);
        $this->assertSame('job_pdf', $bin->jobId);
        $this->assertSame(1, $bin->creditsCharged);

        $raw = $client->transcribeRaw(['audio_url' => 'https://example.com/a.mp3', 'response_format' => 'srt']);
        $this->assertStringContainsString('00:00:00,000', $raw->text);
        $this->assertSame(2, $raw->creditsCharged);

        $purged = $client->deleteJob('job_pdf');
        $this->assertTrue($purged['purged']);

        try {
            $client->screenshot(['url' => 'https://example.com']);
            $this->fail('Expected SporkApiException');
        } catch (SporkApiException $e) {
            $this->assertTrue($e->isInsufficientCredits());
            $this->assertFalse($e->isRetryable());
        }
    }

    public function testVerifyWebhookSignatureRotatedUtf8AndFuzz(): void
    {
        $rawKey = random_bytes(32);
        $secret = 'whsec_' . base64_encode($rawKey);
        $id = 'dlv_0123456789abcdef01234567';
        $body = '{"id":"dlv_evt_1","event":"job.succeeded","timestamp":"2025-10-09T08:53:20.000Z","data":{"job_id":"job_1","title":"Café 日本語 🚀"}}';
        $ts = 1760000000;
        $sig = base64_encode(hash_hmac('sha256', "{$id}.{$ts}.{$body}", $rawKey, true));
        $oldSig = base64_encode(random_bytes(32));
        $mkHeaders = static fn (string $sigHdr, string $tsVal = '1760000000', string $idVal = 'dlv_0123456789abcdef01234567'): array => [
            'Webhook-Id' => $idVal,
            'Webhook-Timestamp' => $tsVal,
            'Webhook-Signature' => $sigHdr,
        ];

        $this->assertTrue(Webhook::verifySignature($body, $mkHeaders("v1,{$sig}"), $secret, 300, $ts + 300));
        $this->assertTrue(Webhook::verifySignature($body, $mkHeaders("v1,{$sig}"), $secret, 300, $ts - 300));
        $this->assertTrue(Webhook::verifySignature($body, ['webhook-id' => [$id], 'webhook-timestamp' => [(string) $ts], 'webhook-signature' => ["v1,{$sig}"]], $secret, 300, $ts));
        $this->assertTrue(Webhook::verifySignature($body, $mkHeaders("v1,{$oldSig} v1,{$sig}"), $secret, 300, $ts + 5));

        $legacySecret = 'whsec_spork_legacy_secret';
        $legacySig = base64_encode(hash_hmac('sha256', "{$id}.{$ts}.{$body}", $legacySecret, true));
        $this->assertTrue(Webhook::verifySignature($body, $mkHeaders("v1,{$legacySig}"), $legacySecret, 300, $ts));

        $tooMany = str_repeat("v1,{$oldSig} ", 5) . "v1,{$sig}";
        $this->assertFalse(Webhook::verifySignature($body, $mkHeaders($tooMany), $secret, 300, $ts + 5));
        $this->assertFalse(Webhook::verifySignature($body . ' ', $mkHeaders("v1,{$sig}"), $secret, 300, $ts + 5));
        $this->assertFalse(Webhook::verifySignature($body, $mkHeaders("v1,{$sig}"), $secret, 300, $ts + 301));
        $this->assertFalse(Webhook::verifySignature($body, $mkHeaders("v1,{$sig}"), $secret, 300, $ts - 301));

        $fuzz = ['', 'v1,', 'v1,zz', "v2,{$sig}"];
        for ($i = 0; $i < 200; $i++) {
            $fuzz[] = 'v1,' . str_repeat('A', $i % 60);
        }
        foreach ($fuzz as $header) {
            $this->assertFalse(Webhook::verifySignature($body, $mkHeaders($header), $secret, 300, $ts + 5));
        }
        $evt = Webhook::parseEvent($body, $mkHeaders("v1,{$sig}"), $secret, 300, $ts);
        $this->assertSame('job_1', $evt['data']['job_id']);
        $this->assertFalse(Webhook::verifySignature($body, $mkHeaders("v1,{$sig}"), null, 300, $ts));
    }

    public function test302RedirectAndNonJson200AndJobIdEscaping(): void
    {
        $seenUrl = '';
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            transport: static function (string $method, string $url) use (&$seenUrl): array {
                $seenUrl = $url;
                if (str_ends_with($url, '/v1/balance')) {
                    return ['status' => 302, 'headers' => ['location' => 'https://evil.example/steal'], 'body' => 'Found'];
                }
                if (str_ends_with($url, '/v1/billing/packs')) {
                    return ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html>not json</html>'];
                }

                return ['status' => 200, 'headers' => [], 'body' => '{"job_id":"ok"}'];
            }
        );

        try {
            $client->getBalance();
            $this->fail('Expected 302 exception');
        } catch (SporkApiException $e) {
            $this->assertSame(302, $e->status);
        }

        try {
            $client->getBillingPacks();
            $this->fail('Expected invalid_response');
        } catch (SporkApiException $e) {
            $this->assertSame('invalid_response', $e->errorCode);
        }

        $client->getJob('job/../../admin');
        $this->assertStringEndsWith('/v1/jobs/job%2F..%2F..%2Fadmin', $seenUrl);
    }

    public function testRealCurlTransportRefuses302RedirectWithoutLeakingAuth(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($sock, "Unable to allocate port: {$errstr}");
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) explode(':', (string) $name)[1];

        $flagFile = sys_get_temp_dir() . '/spork_php_trap_' . bin2hex(random_bytes(6));
        $routerFile = sys_get_temp_dir() . '/spork_php_router_' . bin2hex(random_bytes(6)) . '.php';
        $routerCode = sprintf(
            '<?php if (($_SERVER["REQUEST_URI"] ?? "") === "/steal") { file_put_contents(%s, "LEAKED"); http_response_code(200); echo "leaked"; exit; } http_response_code(302); header("Location: http://127.0.0.1:%d/steal"); echo "Found";',
            var_export($flagFile, true),
            $port
        );
        file_put_contents($routerFile, $routerCode);

        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $routerFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        try {
            $ready = false;
            for ($i = 0; $i < 80; $i++) {
                $conn = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.1);
                if ($conn !== false) {
                    fclose($conn);
                    $ready = true;
                    break;
                }
                usleep(25_000);
            }
            $this->assertTrue($ready, 'Built-in PHP loopback server failed to start.');

            // No custom transport: exercises real curlTransport (CURLOPT_FOLLOWLOCATION => false)
            $realClient = new SporkClient(
                apiKey: 'spork_live_secret_do_not_leak',
                baseUrl: "http://127.0.0.1:{$port}",
                maxRetries: 2
            );
            try {
                $realClient->getBalance();
                $this->fail('Expected 302 SporkApiException from real cURL transport');
            } catch (SporkApiException $e) {
                $this->assertSame(302, $e->status);
            }
            $this->assertFileDoesNotExist($flagFile, 'cURL followed 302 redirect and leaked Authorization header!');
        } finally {
            foreach ($pipes as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }
            proc_terminate($proc);
            proc_close($proc);
            @unlink($routerFile);
            @unlink($flagFile);
        }
    }

    public function testEphyraParity503RetryAfterStrictWebhookAndCrlfGuards(): void
    {
        foreach (["spork_live_abc\r\nX-Evil: 1", "spork_live_abc\0null"] as $badKey) {
            try {
                new SporkClient(apiKey: $badKey);
                $this->fail('Expected InvalidArgumentException for control chars in apiKey');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('control characters', $e->getMessage());
            }
        }
        try {
            new SporkClient(apiKey: 'spork_live_abc', baseUrl: "https://api.spork.run\r\n");
            $this->fail('Expected InvalidArgumentException for control chars in baseUrl');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('control characters', $e->getMessage());
        }

        $calls = 0;
        $start = microtime(true);
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            maxRetries: 2,
            transport: static function () use (&$calls): array {
                $calls++;

                return [
                    'status' => 503,
                    'headers' => ['retry-after' => '86400'],
                    'body' => '{"error":"service_maintenance","message":"maintenance"}',
                ];
            }
        );
        try {
            $client->getBalance();
            $this->fail('Expected 503 SporkApiException');
        } catch (SporkApiException $e) {
            $this->assertSame(503, $e->status);
            $this->assertSame(86400, $e->retryAfterSeconds);
        }
        $this->assertSame(1, $calls);
        $this->assertLessThan(2.0, microtime(true) - $start);

        $rawKey = random_bytes(32);
        $secret = 'whsec_' . base64_encode($rawKey);
        $id = 'dlv_strict_1';
        $ts = 1760000000;
        $body = '{"event":"job.succeeded"}';
        $sig = base64_encode(hash_hmac('sha256', "{$id}.{$ts}.{$body}", $rawKey, true));
        $this->assertFalse(Webhook::verifySignature($body, ['webhook-id' => '', 'webhook-timestamp' => (string) $ts, 'webhook-signature' => "v1,{$sig}"], $secret, 300, $ts));
        $this->assertFalse(Webhook::verifySignature($body, ['webhook-id' => $id, 'webhook-timestamp' => 'bad', 'webhook-signature' => "v1,{$sig}"], $secret, 300, $ts));
        $this->assertFalse(Webhook::verifySignature($body, ['webhook-id' => $id, 'webhook-timestamp' => "+{$ts}", 'webhook-signature' => "v1,{$sig}"], $secret, 300, $ts));
        $this->assertFalse(Webhook::verifySignature($body, ['webhook-id' => $id, 'webhook-timestamp' => '99999999999999999999999', 'webhook-signature' => "v1,{$sig}"], $secret, 300, $ts));
        $this->assertFalse(Webhook::verifySignature($body, ['webhook-id' => $id, 'webhook-timestamp' => '0', 'webhook-signature' => "v1,{$sig}"], $secret, 300, 0));

        // v0.2.0 hardening: $_SERVER HTTP_WEBHOOK_* headers, unsafe id, >4096 sig header, JSON list rejection, __debugInfo redaction
        $this->assertTrue(Webhook::verifySignature($body, ['HTTP_WEBHOOK_ID' => $id, 'HTTP_WEBHOOK_TIMESTAMP' => (string) $ts, 'HTTP_WEBHOOK_SIGNATURE' => "v1,{$sig}"], $secret, 300, $ts));
        $this->assertFalse(Webhook::verifySignature($body, ['webhook-id' => 'dlv_bad id', 'webhook-timestamp' => (string) $ts, 'webhook-signature' => "v1,{$sig}"], $secret, 300, $ts));
        $this->assertFalse(Webhook::verifySignature($body, ['webhook-id' => $id, 'webhook-timestamp' => (string) $ts, 'webhook-signature' => "v1,{$sig} " . str_repeat('x', 4100)], $secret, 300, $ts));
        $listBody = '[1,2,3]';
        $listSig = base64_encode(hash_hmac('sha256', "{$id}.{$ts}.{$listBody}", $rawKey, true));
        try {
            Webhook::parseEvent($listBody, ['webhook-id' => $id, 'webhook-timestamp' => (string) $ts, 'webhook-signature' => "v1,{$listSig}"], $secret, 300, $ts);
            $this->fail('Expected parseEvent to reject signed JSON list');
        } catch (SporkApiException $e) {
            $this->assertSame('invalid_webhook_payload', $e->errorCode);
        }
        $debugClient = new SporkClient(apiKey: 'spork_live_never_leak_php');
        $this->assertSame('[REDACTED]', $debugClient->__debugInfo()['apiKey']);
    }

    public function testExtraFileFieldsHeadersIdempotencyValidationAndEmptyBody(): void
    {
        $seen = [];
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            maxRetries: 0,
            transport: static function (string $method, string $url, array $headers, ?string $body) use (&$seen): array {
                $seen[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
                if (str_ends_with($url, '/v1/bg-remove')) {
                    return [
                        'status' => 200,
                        'headers' => ['Content-Type' => 'image/png', 'X-Job-Id' => 'job_bg', 'X-Credits-Charged' => '1', 'X-Credits-Remaining' => '997', 'X-Request-Id' => 'req_bg', 'X-Partial-Load' => 'true'],
                        'body' => 'PNG',
                    ];
                }
                if (str_ends_with($url, '/v1/transcribe')) {
                    return [
                        'status' => 200,
                        'headers' => ['content-type' => 'text/plain', 'x-job-id' => 'job_txt', 'x-credits-charged' => '2', 'x-credits-remaining' => 'n/a'],
                        'body' => 'hello',
                    ];
                }
                if (str_ends_with($url, '/v1/webhooks/secret/rotate')) {
                    return ['status' => 200, 'headers' => [], 'body' => '{"webhook_signing_secret":"whsec_x","rotated":true}'];
                }

                return ['status' => 429, 'headers' => [], 'body' => '{"error":"concurrency_limit_exceeded","message":"Busy","retry_after_seconds":7}'];
            }
        );

        $bin = $client->removeBackgroundFileBinary('FGDATA', 'fg.png', ['bg_image_file' => new FileUpload('BGDATA', 'bg.jpg', 'image/jpeg')], 'image/png');
        $this->assertSame('PNG', $bin->data);
        $this->assertSame(997, $bin->creditsRemaining);
        $this->assertSame('req_bg', $bin->requestId);
        $this->assertTrue($bin->partialLoad);
        $this->assertStringContainsString('name="image_file"; filename="fg.png"', $seen[0]['body']);
        $this->assertStringContainsString("name=\"bg_image_file\"; filename=\"bg.jpg\"\r\nContent-Type: image/jpeg\r\n\r\nBGDATA\r\n", $seen[0]['body']);

        $raw = $client->transcribeRaw(['audio_url' => 'https://example.com/a.mp3', 'response_format' => 'text']);
        $this->assertSame(2, $raw->creditsCharged);
        $this->assertNull($raw->creditsRemaining);
        $this->assertNull($raw->requestId);

        $rotated = $client->rotateWebhookSecret();
        $this->assertTrue($rotated['rotated']);
        $this->assertSame('{}', end($seen)['body']);

        $count = count($seen);
        foreach (['short', str_repeat('k', 129), "idem-key\r\nX-Evil: 1"] as $badKey) {
            try {
                $client->screenshot(['url' => 'https://example.com'], $badKey);
                $this->fail('Expected InvalidArgumentException for invalid idempotency key');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Idempotency key', $e->getMessage());
            }
        }
        try {
            $client->screenshot(['url' => 'https://example.com', 'image_file' => new FileUpload('X')]);
            $this->fail('Expected InvalidArgumentException for FileUpload in a JSON payload');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('FileUpload', $e->getMessage());
        }
        $this->assertCount($count, $seen);

        try {
            $client->screenshot(['url' => 'https://example.com'], '  idem-key-trimmed  ');
            $this->fail('Expected 429 SporkApiException');
        } catch (SporkApiException $e) {
            $this->assertSame(7, $e->retryAfterSeconds);
            $this->assertTrue($e->isRateLimited());
        }
        $this->assertSame('idem-key-trimmed', end($seen)['headers']['Idempotency-Key']);
    }
}
