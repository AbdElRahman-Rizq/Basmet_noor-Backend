<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Domain-level rejection raised by the child registration workflow.
 *
 * The message and details are always neutral: neither the child name nor any
 * other submitted personal value is ever allowed into the payload
 * (DATABASE_DESIGN.md §9.4 and §10).
 */
final class ChildRegistrationException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
