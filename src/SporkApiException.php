<?php

declare(strict_types=1);

namespace SporkRun;

use RuntimeException;

final class SporkApiException extends RuntimeException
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
    ) {
        parent::__construct(sprintf('[%d %s] %s', $status, $errorCode, $message), $status);
    }
}
