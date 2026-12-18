<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SporkRun\Constants;
use SporkRun\SporkApiException;
use SporkRun\SporkClient;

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

$shot = $spork->screenshot([
    'url' => 'https://example.com',
    'viewport_preset' => Constants::VIEWPORT_PRESET_DESKTOP,
]);
if (empty($shot['url'])) {
    throw new RuntimeException('Missing screenshot url');
}
echo "7. screenshot: job_id={$shot['job_id']} bytes={$shot['output_bytes']}\n";

$purged = $spork->deleteJob($shot['job_id']);
if (($purged['purged'] ?? false) !== true) {
    throw new RuntimeException('Expected purged=true');
}
echo "8. deleteJob: purged=true\n";
echo "ALL LIVE SMOKE CHECKS PASSED\n";
