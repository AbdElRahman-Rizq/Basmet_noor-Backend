<?php

namespace App\Import\Excel;

final class ParsedWorkbook
{
    /**
     * @param  array<string, ParsedSheet>  $sheets  Keyed by registration/appointments/receipt.
     * @param  array<int, string>  $missingSheets
     */
    public function __construct(
        public readonly bool $containsMacros,
        public readonly array $sheets,
        public readonly array $missingSheets = [],
    ) {}

    public function sheet(string $key): ?ParsedSheet
    {
        return $this->sheets[$key] ?? null;
    }

    public function hasAllExpectedSheets(): bool
    {
        return $this->missingSheets === [];
    }
}
