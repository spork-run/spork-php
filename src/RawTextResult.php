<?php

declare(strict_types=1);

namespace SporkRun;

final class RawTextResult
{
    public function __construct(
        public readonly string $text,
        public readonly string $contentType,
        public readonly ?string $jobId,
        public readonly int $creditsCharged,
    ) {}
}
