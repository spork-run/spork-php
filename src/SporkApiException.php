<?php

declare(strict_types=1);

namespace SporkRun;

use RuntimeException;

final class SporkApiException extends RuntimeException implements SporkException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?string $requestId = null,
        public readonly array $details = [],
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $rawBody = null,
    ) {
        parent::__construct(sprintf('[%d %s] %s', $status, $errorCode, $message), $status);
    }

    public function isRetryable(): bool
    {
        return in_array($this->status, [429, 500, 502, 503, 504], true);
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    public function isInsufficientCredits(): bool
    {
        return $this->status === 402;
    }
}
