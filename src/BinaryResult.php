<?php

declare(strict_types=1);

namespace SporkRun;

final class BinaryResult
{
    public function __construct(
        public readonly string $data,
        public readonly string $contentType,
        public readonly ?string $jobId,
        public readonly int $creditsCharged,
        public readonly ?string $resultUrl,
        public readonly ?int $creditsRemaining = null,
        public readonly ?string $requestId = null,
        /** True when the page was still loading at the wait limit (X-Partial-Load). */
        public readonly bool $partialLoad = false,
    ) {
    }
}
