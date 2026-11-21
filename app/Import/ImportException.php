<?php

namespace App\Import;

use RuntimeException;

/**
 * Domain-level rejection for the workbook import workflow.
 *
 * Messages and details are always neutral: workbook cell values, child names,
 * and original file names never enter the exception payload.
 */
final class ImportException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
