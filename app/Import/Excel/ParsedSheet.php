<?php

namespace App\Import\Excel;

final class ParsedSheet
{
    /**
     * @param  array<int, ParsedRow>  $rows
     * @param  array<string, string>  $headers  Matched normalized label => domain key.
     * @param  array<int, string>  $unmappedColumns  Column letters only, never cell values.
     * @param  array<int, string>  $formulaCellsWithoutCache  Cell references only.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $shape,
        public readonly array $rows,
        public readonly array $headers = [],
        public readonly array $unmappedColumns = [],
        public readonly int $headerRow = 0,
        public readonly int $totalDataRows = 0,
        public readonly int $formulaCellCount = 0,
        public readonly array $formulaCellsWithoutCache = [],
    ) {}

    /**
     * @return array<int, string>
     */
    public function mappedFields(): array
    {
        return array_values(array_unique(array_values($this->headers)));
    }
}
