<?php

namespace App\Import\Excel;

use RuntimeException;

/**
 * A safe, neutral workbook failure.
 *
 * Details may contain sheet names, row numbers, field keys, and structural
 * reasons. They must never contain a cell value, a child name, or raw XML.
 */
final class WorkbookParseException extends RuntimeException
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
