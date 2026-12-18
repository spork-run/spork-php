# spork-run/spork-php

Official zero-dependency PHP SDK for [Spork API](https://spork.run) — 8 pay-as-you-go web, document, image, audio, and FLUX.2 generation tools on one prepaid credit balance.

- **Zero third-party dependencies** — PHP 8.1+ with `ext-curl` and `ext-json`.
- **Drop-in HTTP transport** — pass a custom `$transport` callable for Guzzle, Symfony HttpClient, Laravel HTTP, or mocks.
- **Safe retries** — retries `429` (respecting `Retry-After`) and `502`/`503` only on `GET` or calls with an `Idempotency-Key`.
- **Zero-storage binary mode** — stream PDF, PNG, WebP, and AVIF bytes directly with `'store' => false`.

## Install

```bash
composer require spork-run/spork-php
```

## Quickstart

```php
<?php

use SporkRun\SporkClient;

$spork = new SporkClient(
    // Reads SPORK_API_KEY from env automatically when omitted
    autoIdempotencyKey: true,
);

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

- `new SporkClient(autoIdempotencyKey: true)` falls back to `SPORK_API_KEY` when `$apiKey` is omitted.
- Multipart uploads: `removeBackgroundFile`, `removeBackgroundFileBinary`, `imageTransformFile`, `imageTransformFileBinary`, `transcribeFile`, `transcribeFileRaw`.
- Raw SRT/VTT/text captions: `transcribeRaw` and `transcribeFileRaw` return `RawTextResult`.
- Queue-worker helpers on `SporkApiException`: `isRetryable()`, `isRateLimited()`, `isInsufficientCredits()`.

## Verify Webhook Signatures

```php
use SporkRun\Webhook;

$ok = Webhook::verifySignature(
    $rawBody,
    $_SERVER['HTTP_X_SPORK_SIGNATURE'] ?? null,
    $_ENV['SPORK_WEBHOOK_SECRET'] ?? (getenv('SPORK_WEBHOOK_SECRET') ?: null),
);
```

## Links

- Docs & API Reference: https://spork.run/docs/quickstart
- OpenAPI 3.1 Spec: https://api.spork.run/openapi.json
- MCP Server: https://spork.run/mcp
- License: MIT
