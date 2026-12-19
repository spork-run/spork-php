<?php

declare(strict_types=1);

namespace SporkRun;

interface SporkClientInterface
{
    /** @return array<string, mixed> */
    public function getBalance(): array;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function estimateCost(array $params): array;

    /** @return array<string, mixed> */
    public function listJobs(int $limit = 25, ?string $tool = null, ?string $status = null, ?string $cursor = null): array;

    /** @return array<string, mixed> */
    public function getJob(string $jobId): array;

    /** @return array<string, mixed> */
    public function deleteJob(string $jobId): array;

    public function downloadJob(string $jobId): BinaryResult;

    /** @return array<string, mixed> */
    public function getUsage(int $days = 30): array;

    /** @return array<string, mixed> */
    public function getBillingPacks(): array;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function removeBackground(array $params, ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function removeBackgroundBinary(array $params, ?string $idempotencyKey = null): BinaryResult;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function removeBackgroundFile(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function removeBackgroundFileBinary(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): BinaryResult;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function imageTransform(array $params, ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function imageTransformBinary(array $params, ?string $idempotencyKey = null): BinaryResult;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function imageTransformFile(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function imageTransformFileBinary(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): BinaryResult;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function htmlToPdf(array $params, ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function htmlToPdfBinary(array $params, ?string $idempotencyKey = null): BinaryResult;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function screenshot(array $params, ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function screenshotBinary(array $params, ?string $idempotencyKey = null): BinaryResult;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function urlToMarkdown(array $params, ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function urlToJson(array $params, ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function transcribe(array $params, ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function transcribeRaw(array $params, ?string $idempotencyKey = null): RawTextResult;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function transcribeFile(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function transcribeFileRaw(string $fileBytes, string $filename, array $params = [], string $contentType = 'application/octet-stream', ?string $idempotencyKey = null): RawTextResult;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function generateImage(array $params, ?string $idempotencyKey = null): array;

    /** @param array<string, mixed> $params */
    public function generateImageBinary(array $params, ?string $idempotencyKey = null): BinaryResult;

    /** @return array<string, mixed> */
    public function getWebhookSecret(): array;

    /** @return array<string, mixed> */
    public function rotateWebhookSecret(): array;

    /** @return array<string, mixed> */
    public function testWebhook(string $webhookUrl, ?string $webhookFormat = null): array;

    /** @return array<string, mixed> */
    public function listWebhookDeliveries(int $limit = 25): array;
}
