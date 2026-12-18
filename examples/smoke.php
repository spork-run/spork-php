<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SporkRun\Constants;
use SporkRun\SporkClient;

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

$md = $spork->urlToMarkdown(['url' => 'https://example.com', 'only_main_content' => true]);
if (!str_contains(strtolower((string) ($md['markdown'] ?? '')), 'example domain')) {
    throw new RuntimeException('Unexpected markdown output');
}
echo '3. urlToMarkdown: job_id=' . $md['job_id'] . ' chars=' . strlen($md['markdown']) . "\n";

$pdf = $spork->htmlToPdfBinary([
    'html' => '<h1>Spork Smoke Test</h1>',
    'format' => 'A4',
    'store' => false,
]);
if (!str_starts_with($pdf->data, '%PDF-')) {
    throw new RuntimeException('Expected %PDF- header');
}
echo '4. htmlToPdfBinary: bytes=' . strlen($pdf->data) . " job_id={$pdf->jobId}\n";

$shot = $spork->screenshot([
    'url' => 'https://example.com',
    'viewport_preset' => Constants::VIEWPORT_PRESET_DESKTOP,
]);
if (empty($shot['url'])) {
    throw new RuntimeException('Missing screenshot url');
}
echo "5. screenshot: job_id={$shot['job_id']} bytes={$shot['output_bytes']}\n";

$purged = $spork->deleteJob($shot['job_id']);
if (($purged['purged'] ?? false) !== true) {
    throw new RuntimeException('Expected purged=true');
}
echo "6. deleteJob: purged=true\n";
echo "ALL LIVE SMOKE CHECKS PASSED\n";
