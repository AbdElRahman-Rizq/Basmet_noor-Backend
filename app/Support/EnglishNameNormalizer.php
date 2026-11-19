<?php

namespace App\Support;

/**
 * Normalizes English child/parent names for child-code prefixes (D-041).
 *
 * The approved behaviour is intentionally narrow:
 *  - uppercase the input;
 *  - keep only A-Z letters (non-English characters are ignored);
 *  - return the first two resulting letters.
 *
 * P-03 is still open: short names, symbols, mixed-script inputs, manual
 * initials, and any fallback are NOT decided here. When fewer than two A-Z
 * letters remain, this service returns null instead of inventing a rule.
 * Callers must not store or log the original name (DATABASE_DESIGN.md A9.4).
 */
final class EnglishNameNormalizer
{
    /**
     * @return string|null Two uppercase A-Z letters, or null when the
     *                     confirmed input requirements are not met (P-03).
     */
    public function initials(string $name): ?string
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($name)) ?? '';

        return strlen($letters) >= 2 ? substr($letters, 0, 2) : null;
    }
}
