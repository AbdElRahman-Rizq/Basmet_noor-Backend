<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Generates globally unique child codes (D-003, D-041).
 *
 * Format: first two A-Z letters of the child name + first two A-Z letters of
 * the parent name + the next value of the PostgreSQL `child_code_sequence`.
 *
 * The sequence is the only source of the number. It is allocated by
 * `nextval()`, which is atomic and safe across concurrent connections, and
 * therefore works inside a caller-owned transaction. PostgreSQL sequences are
 * non-transactional: gaps are expected and consumed values are never reused,
 * even after a rollback or a soft delete.
 *
 * P-03 is still open. Only confirmed English inputs (at least two A-Z letters
 * in each name) are accepted; no fallback algorithm exists.
 */
final class ChildCodeGenerator
{
    public function __construct(private readonly EnglishNameNormalizer $normalizer) {}

    /**
     * @return array{child_code: string, sequence_number: int}
     *
     * @throws InvalidArgumentException when a name does not meet the confirmed
     *                                  P-03 requirements (never echoes the name).
     */
    public function generate(string $childName, string $parentName): array
    {
        $childInitials = $this->normalizer->initials($childName);
        $parentInitials = $this->normalizer->initials($parentName);

        // Reject before consuming a sequence value; P-03 fallback is not decided.
        if ($childInitials === null || $parentInitials === null) {
            throw new InvalidArgumentException(
                'Both child and parent names must contain at least two A-Z letters.',
            );
        }

        $sequenceNumber = (int) DB::scalar("select nextval('child_code_sequence')");

        return [
            'child_code' => $childInitials.$parentInitials.$sequenceNumber,
            'sequence_number' => $sequenceNumber,
        ];
    }
}
