<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Domain-level rejection raised by the case-assignment workflow.
 *
 * Codes are part of the API contract (DATABASE_DESIGN.md §6) and are rendered
 * with HTTP 422 by ApiExceptionRenderer. Messages are neutral and never carry
 * personal data.
 */
final class CaseAssignmentException extends RuntimeException
{
    public const ALREADY_ASSIGNED = 'CASE_ALREADY_ASSIGNED';

    public const SPECIALIST_NOT_ELIGIBLE = 'SPECIALIST_NOT_ELIGIBLE';

    public const NOT_ASSIGNED = 'CASE_NOT_ASSIGNED';

    /**
     * @param  array<string, mixed>  $details
     */
    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function alreadyAssigned(): self
    {
        return new self(
            self::ALREADY_ASSIGNED,
            'Case is already assigned to a specialist.',
        );
    }

    public static function specialistNotEligible(): self
    {
        return new self(
            self::SPECIALIST_NOT_ELIGIBLE,
            'The selected specialist is not eligible for assignment.',
        );
    }

    public static function notAssigned(): self
    {
        return new self(
            self::NOT_ASSIGNED,
            'Case must be assigned to a specialist before clinical work.',
        );
    }
}
