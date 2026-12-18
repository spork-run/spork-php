<?php

declare(strict_types=1);

namespace SporkRun;

use RuntimeException;
use Throwable;

final class SporkTransportException extends RuntimeException implements SporkException
{
    public function __construct(
        string $message,
        public readonly int $curlErrno = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $curlErrno, $previous);
    }
}
