# spork-run/spork-php

[![CI](https://github.com/spork-run/spork-php/actions/workflows/ci.yml/badge.svg)](https://github.com/spork-run/spork-php/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/spork-run/spork-php?color=2557d6)](https://packagist.org/packages/spork-run/spork-php)
[![Zero Dependencies](https://img.shields.io/badge/dependencies-0%20Composer-2557d6.svg)](https://spork.run/sdk/php)
[![PHP 8.1+](https://img.shields.io/badge/php-8.1%2B%20%C2%B7%20PSR--4-141413.svg)](https://spork.run/sdk/php)
[![License: MIT](https://img.shields.io/badge/license-MIT-16a34a.svg)](./LICENSE)

<p>
  <a href="https://spork.run/sdk/php">
    <img src="https://spork.run/og/sdk-php.png" alt="Spork PHP SDK (spork-run/spork-php)" width="720" />
  </a>
</p>

Zero-dependency PHP 8.1+ SDK for the [Spork API](https://spork.run): **HTML to PDF invoices**, **website screenshots**, **background removal**, **WebP/AVIF image optimization and upscaling**, **URL to Markdown and JSON extraction**, **Whisper audio transcription (SRT/VTT)**, and **FLUX.2 image generation** on one prepaid credit balance.

No Chromium, Node.js, `wkhtmltopdf`, or ImageMagick required on your PHP server. Works cleanly with Laravel, Symfony, and WordPress with zero Guzzle or PSR-7 version conflicts.

- **Zero third-party dependencies**: PHP 8.1+ with `ext-curl` and `ext-json`.
- **DI-friendly & drop-in transport**: `SporkClient` implements `SporkClientInterface` for Laravel/Symfony injection and testing; pass a custom `$transport` callable for Guzzle, Symfony HttpClient, or Laravel HTTP.
- **Safe retries**: Retries `429` (numeric and HTTP-date `Retry-After` up to 30s), `502`/`503`/`504`, and transport errors with jitter, only on `GET` or calls with an `Idempotency-Key`.
- **Zero-storage binary mode**: Stream PDF, PNG, WebP, and AVIF bytes directly with `'store' => false`.

## Install

```bash
composer require spork-run/spork-php
```

Published on [Packagist](https://packagist.org/packages/spork-run/spork-php) · Full docs at [spork.run/sdk/php](https://spork.run/sdk/php)

## Quickstart

```php
<?php

declare(strict_types=1);

use SporkRun\SporkClient;

// Reads SPORK_API_KEY from env automatically when $apiKey is omitted
$spork = new SporkClient(autoIdempotencyKey: true);

// Website screenshot (1 credit = $0.005)
$shot = $spork->screenshot([
    'url' => 'https://stripe.com',
    'viewport_preset' => 'desktop',
    'block_banners' => true,
]);
echo $shot['url'];

// Zero-storage PDF invoice
$pdf = $spork->htmlToPdfBinary([
    'html' => '<h1>Invoice #1042</h1><p>Total: $240.00</p>',
    'format' => 'A4',
    'print_background' => true,
    'store' => false,
]);
file_put_contents('invoice.pdf', $pdf->data);
```

## File Uploads, Raw Captions & Error Helpers

- **Multipart uploads**: `removeBackgroundFile`, `removeBackgroundFileBinary`, `imageTransformFile`, `imageTransformFileBinary`, `transcribeFile`, `transcribeFileRaw`.
- **Second file part**: pass a `FileUpload` in `$params`, e.g. `['bg_image_file' => new FileUpload($bytes, 'bg.jpg', 'image/jpeg')]` for `removeBackgroundFile*` or `['watermark_file' => ...]` for `imageTransformFile*`.
- **Raw captions**: `transcribeRaw` and `transcribeFileRaw` return `RawTextResult`.
- **Response headers**: `BinaryResult` and `RawTextResult` expose `jobId`, `creditsCharged`, `creditsRemaining` (`X-Credits-Remaining`) and `requestId` (`X-Request-Id`).
- **Exception hierarchy**: `SporkException` base class, `SporkTransportException` for cURL/network failures, and `SporkApiException` with `isRetryable()`, `isRateLimited()`, `isInsufficientCredits()`, and `$rawBody`.

## Verify Webhook Signatures

```php
use SporkRun\Webhook;

// Verifies Standard Webhooks headers (webhook-id, webhook-timestamp, webhook-signature)
$event = Webhook::parseEvent(
    $rawBody,
    getallheaders(),
    $_ENV['SPORK_WEBHOOK_SECRET'] ?? (getenv('SPORK_WEBHOOK_SECRET') ?: null),
);
```

## All 8 Tools & Helpers

| Capability | Methods | Endpoint | Cost |
| :--- | :--- | :--- | :--- |
| Website screenshots | `screenshot`, `screenshotBinary` | `POST /v1/screenshot` | 1 credit ($0.005) |
| URL & document to Markdown (RAG) | `urlToMarkdown` | `POST /v1/markdown` | 1 credit ($0.005) |
| Structured JSON extraction | `urlToJson` | `POST /v1/extract` | 5 credits ($0.025) |
| HTML / URL to PDF invoices | `htmlToPdf`, `htmlToPdfBinary` | `POST /v1/pdf` | 1 credit ($0.005) |
| Background removal (BiRefNet) | `removeBackground`, `removeBackgroundBinary`, `removeBackgroundFile`, `removeBackgroundFileBinary` | `POST /v1/bg-remove` | 1 credit ($0.005) |
| Image transform, WebP/AVIF & 2x upscale | `imageTransform`, `imageTransformBinary`, `imageTransformFile`, `imageTransformFileBinary` | `POST /v1/image` | 1 credit ($0.005) |
| Audio transcription (Whisper, SRT/VTT) | `transcribe`, `transcribeRaw`, `transcribeFile`, `transcribeFileRaw` | `POST /v1/transcribe` | 1 credit/min ($0.30/hr) |
| FLUX.2 image generation & editing | `generateImage`, `generateImageBinary` | `POST /v1/image-generate` | from 2 credits ($0.01) |

Account, jobs & webhooks (0 credits): `getBalance`, `estimateCost`, `listJobs`, `getJob`, `deleteJob`, `downloadJob`, `getUsage`, `getBillingPacks`, `getWebhookSecret`, `rotateWebhookSecret`, `testWebhook`, `listWebhookDeliveries`.

## Security & Supply Chain

- **Zero third-party Composer packages**: Plain PSR-4 PHP source using `ext-curl` and `ext-json` only. No install scripts and no telemetry.
- **Safe defaults**: Refuses automatic `3xx` redirects (`CURLOPT_FOLLOWLOCATION => false`) so `Authorization` headers never leak cross-origin; constant-time HMAC-SHA256 webhook verification. See [SECURITY.md](https://github.com/spork-run/.github/blob/main/SECURITY.md).

## Links

- PHP SDK Guide: https://spork.run/sdk/php
- Docs & Quickstart: https://spork.run/docs/quickstart
- Pricing: https://spork.run/pricing
- OpenAPI 3.1 Spec: https://api.spork.run/openapi.json
- MCP Server for AI Agents: https://spork.run/mcp
- License: MIT
