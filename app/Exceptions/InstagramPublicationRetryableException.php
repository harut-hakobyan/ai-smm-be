<?php
declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class InstagramPublicationRetryableException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $retryAfterSeconds = 60,
    ) {
        parent::__construct($message);
    }
}
