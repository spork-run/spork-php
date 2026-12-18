<?php

declare(strict_types=1);

namespace SporkRun\Tests;

use PHPUnit\Framework\TestCase;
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

        $res = $client->screenshot(['url' => 'https://example.com'], 'idem-1');
        $this->assertSame('job_1', $res['job_id']);
        $this->assertSame('POST', $captured['method']);
        $this->assertSame('https://api.spork.run/v1/screenshot', $captured['url']);
        $this->assertSame('Bearer spork_live_abc', $captured['headers']['Authorization']);
        $this->assertSame('idem-1', $captured['headers']['Idempotency-Key']);
        $this->assertStringStartsWith('spork-php/', $captured['headers']['X-Spork-SDK']);
    }

    public function testRetries429WithAutoIdempotency(): void
    {
        $calls = 0;
        $client = new SporkClient(
            apiKey: 'spork_live_abc',
            autoIdempotencyKey: true,
            transport: static function () use (&$calls): array {
                $calls++;
                if ($calls === 1) {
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
        $this->assertSame(2, $calls);
        $this->assertSame('# Hello', $out['markdown']);
    }

    public function testBinaryAndApiException(): void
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

        $this->expectException(SporkApiException::class);
        $client->screenshot(['url' => 'https://example.com']);
    }

    public function testVerifyWebhookSignature(): void
    {
        $secret = 'whsec_test_123';
        $body = '{"event":"job.succeeded","job_id":"job_1"}';
        $ts = 1760000000;
        $sig = hash_hmac('sha256', $ts . '.' . $body, $secret);

        $this->assertTrue(Webhook::verifySignature($body, "t={$ts},v1={$sig}", $secret, 300, $ts + 5));
        $this->assertFalse(Webhook::verifySignature($body . ' ', "t={$ts},v1={$sig}", $secret, 300, $ts + 5));
        $this->assertFalse(Webhook::verifySignature($body, "t={$ts},v1={$sig}", $secret, 300, $ts + 500));
    }
}
