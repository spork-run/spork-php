<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SporkRun\Constants;
use SporkRun\SporkApiException;
use SporkRun\SporkClient;
use SporkRun\Webhook;

$tinyPng = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEUlEQVR4nGP4/8gLK2IYWhIAZDKKwbLgKiQAAAAASUVORK5CYII=',
    true
);
if ($tinyPng === false) {
    throw new RuntimeException('Failed to decode tiny PNG');
}

$apiKey = getenv('SPORK_API_KEY');
if (!$apiKey) {
    fwrite(STDERR, "Set SPORK_API_KEY to run the live smoke test.\n");
    exit(1);
}

$spork = new SporkClient(apiKey: $apiKey, autoIdempotencyKey: true);

$bal = $spork->getBalance();
if (empty($bal['account_id'])) {
    throw new RuntimeException('Missing account_id');
}
echo "1. getBalance: tier={$bal['tier']} credits={$bal['total_available_credits']}\n";

$quote = $spork->estimateCost([
    'tool' => Constants::TOOL_IMAGE_GENERATE,
    'model' => Constants::FLUX_MODEL_KLEIN_4B,
    'aspect_ratio' => Constants::ASPECT_RATIO_R_16_9,
    'transparent_background' => true,
]);
if (($quote['credits'] ?? null) !== 3) {
    throw new RuntimeException('Expected 3 credits quote');
}
echo "2. estimateCost: credits={$quote['credits']} usd={$quote['usd']}\n";

$saw404 = false;
try {
    $spork->getJob('job_ci_nonexistent_000');
} catch (SporkApiException $e) {
    if ($e->status !== 404 || $e->isRetryable()) {
        throw new RuntimeException("Expected non-retryable 404, got {$e->status}");
    }
    $saw404 = true;
}
if (!$saw404) {
    throw new RuntimeException('Expected SporkApiException on nonexistent job');
}
echo "3. getJob 404 error decoding: ok\n";

$idemKey = SporkClient::newIdempotencyKey();
$md1 = $spork->urlToMarkdown(['url' => 'https://example.com', 'only_main_content' => true], $idemKey);
if (!str_contains(strtolower((string) ($md1['markdown'] ?? '')), 'example domain')) {
    throw new RuntimeException('Unexpected markdown output');
}
$md2 = $spork->urlToMarkdown(['url' => 'https://example.com', 'only_main_content' => true], $idemKey);
if (($md2['job_id'] ?? null) !== $md1['job_id']) {
    throw new RuntimeException('Idempotency replay returned different job_id');
}
echo '4. urlToMarkdown + live Idempotency-Key replay: job_id=' . $md1['job_id'] . ' chars=' . strlen($md1['markdown']) . "\n";

$pdf = $spork->htmlToPdfBinary([
    'html' => '<h1>Spork Smoke Test</h1>',
    'format' => 'A4',
    'store' => false,
]);
if (!str_starts_with($pdf->data, '%PDF-')) {
    throw new RuntimeException('Expected %PDF- header');
}
echo '5. htmlToPdfBinary: bytes=' . strlen($pdf->data) . " job_id={$pdf->jobId}\n";

$webp = $spork->imageTransformFileBinary(
    $tinyPng,
    'tiny.png',
    ['width' => 16, 'height' => 16, 'format' => 'webp', 'store' => false],
    'image/png',
);
if (substr($webp->data, 0, 4) !== 'RIFF' || substr($webp->data, 8, 4) !== 'WEBP') {
    throw new RuntimeException('Expected RIFF/WEBP binary output');
}
echo '6. imageTransformFileBinary (live multipart -> WebP): bytes=' . strlen($webp->data) . " job_id={$webp->jobId}\n";

$webhookPublicUrl = trim((string) (getenv('SPORK_WEBHOOK_PUBLIC_URL') ?: ''));
$webhookCaptureFile = trim((string) (getenv('SPORK_WEBHOOK_CAPTURE_FILE') ?: ''));
$webhookSecret = trim((string) (getenv('SPORK_WEBHOOK_SECRET') ?: ''));

$shotParams = [
    'url' => 'https://example.com',
    'viewport_preset' => Constants::VIEWPORT_PRESET_DESKTOP,
];
if ($webhookPublicUrl !== '' && $webhookCaptureFile !== '') {
    if (file_exists($webhookCaptureFile)) {
        @unlink($webhookCaptureFile);
    }
    $shotParams['webhook_url'] = $webhookPublicUrl;
}
$shot = $spork->screenshot($shotParams);
if (empty($shot['url'])) {
    throw new RuntimeException('Missing screenshot url');
}
echo "7. screenshot: job_id={$shot['job_id']} bytes={$shot['output_bytes']}\n";

if ($webhookPublicUrl !== '' && $webhookCaptureFile !== '') {
    $capturedJson = null;
    for ($i = 0; $i < 60; $i++) {
        if (file_exists($webhookCaptureFile)) {
            $rawFile = file_get_contents($webhookCaptureFile);
            if (is_string($rawFile) && $rawFile !== '') {
                $capturedJson = json_decode($rawFile, true);
                if (is_array($capturedJson)) {
                    break;
                }
            }
        }
        usleep(250_000);
    }
    if (!is_array($capturedJson)) {
        throw new RuntimeException('Timed out waiting for live webhook POST');
    }
    $rawBody = (string) ($capturedJson['raw_body'] ?? '');
    /** @var array<string, string> $headers */
    $headers = is_array($capturedJson['headers'] ?? null) ? $capturedJson['headers'] : [];
    $lowerHeaders = array_change_key_case($headers, CASE_LOWER);
    if (isset($lowerHeaders['x-spork-signature']) || isset($lowerHeaders['http_x_spork_signature'])) {
        throw new RuntimeException('Legacy X-Spork-Signature must not be sent');
    }
    $whId = $lowerHeaders['webhook-id'] ?? $lowerHeaders['http_webhook_id'] ?? '';
    $whTs = $lowerHeaders['webhook-timestamp'] ?? $lowerHeaders['http_webhook_timestamp'] ?? '';
    $whSig = $lowerHeaders['webhook-signature'] ?? $lowerHeaders['http_webhook_signature'] ?? '';
    if ($whId === '' || !ctype_digit($whTs) || preg_match('/^v1,[A-Za-z0-9+\/]{43}=$/', $whSig) !== 1) {
        throw new RuntimeException("Unexpected Standard Webhooks headers: id={$whId} ts={$whTs} sig={$whSig}");
    }
    $evt = $webhookSecret !== ''
        ? Webhook::parseEvent($rawBody, $headers, $webhookSecret)
        : json_decode($rawBody, true);
    if (!is_array($evt) || ($evt['event'] ?? null) !== 'job.succeeded' || ($evt['id'] ?? null) !== $whId || ($evt['data']['job_id'] ?? null) !== $shot['job_id']) {
        throw new RuntimeException('Unexpected live webhook payload: ' . $rawBody);
    }
    echo "7b. live Standard Webhooks delivery verified: webhook_id={$whId} job_id={$shot['job_id']}\n";
}

$purged = $spork->deleteJob($shot['job_id']);
if (($purged['purged'] ?? false) !== true) {
    throw new RuntimeException('Expected purged=true');
}
echo "8. deleteJob: purged=true\n";

$cutout = $spork->removeBackgroundBinary([
    'image_url' => 'https://spork.run/samples/lamp.jpg',
    'store' => false,
]);
if (!str_starts_with($cutout->data, "\x89PNG")) {
    throw new RuntimeException('Expected PNG cutout bytes');
}
echo '9. removeBackgroundBinary: bytes=' . strlen($cutout->data) . " job_id={$cutout->jobId}\n";

$srt = $spork->transcribeRaw([
    'audio_url' => 'https://spork.run/samples/jfk-moon.mp3',
    'response_format' => 'srt',
]);
if (!str_contains($srt->text, '-->')) {
    throw new RuntimeException('Expected SRT timestamps');
}
echo '10. transcribeRaw (SRT): chars=' . strlen($srt->text) . " job_id={$srt->jobId}\n";

$extracted = $spork->urlToJson([
    'url' => 'https://example.com',
    'schema' => [
        'type' => 'object',
        'properties' => ['title' => ['type' => 'string']],
        'required' => ['title'],
    ],
]);
if (!is_array($extracted['data'] ?? null)) {
    throw new RuntimeException('Expected structured JSON data');
}
echo "11. urlToJson: job_id={$extracted['job_id']}\n";

if (($bal['tier'] ?? 'free') !== 'free') {
    $gen = $spork->generateImageBinary([
        'prompt' => 'minimalist yellow spork icon on white background',
        'model' => Constants::FLUX_MODEL_KLEIN_4B,
        'aspect_ratio' => Constants::ASPECT_RATIO_R_1_1,
        'store' => false,
    ]);
    if (strlen($gen->data) < 500) {
        throw new RuntimeException('Expected FLUX.2 image bytes');
    }
    echo '12. generateImageBinary (FLUX.2): bytes=' . strlen($gen->data) . " job_id={$gen->jobId}\n";
} else {
    echo "12. generateImageBinary (FLUX.2): skipped on tier=free\n";
}

echo "ALL LIVE SMOKE CHECKS PASSED\n";
