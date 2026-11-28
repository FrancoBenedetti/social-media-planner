<?php
declare(strict_types=1);

namespace App\Publishers;

use RuntimeException;

/**
 * Represents a publishing failure with transient-retry classification.
 */
final class PublishException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly bool $transient = false,
        int $code = 0
    ) {
        parent::__construct($message, $code);
    }

    public function isTransient(): bool
    {
        return $this->transient;
    }
}
