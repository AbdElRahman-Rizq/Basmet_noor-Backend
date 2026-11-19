<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Test-only helper that proves a sensitive value is absent from every place a
 * child name could leak: all text/JSON database columns and log files.
 *
 * It is intentionally exhaustive and read-only.
 */
final class PrivacyScanner
{
    /**
     * @return array<int, array{table: string, column: string}>
     */
    public static function scannableColumns(): array
    {
        $rows = DB::select(<<<'SQL'
            select table_name, column_name
            from information_schema.columns
            where table_schema = 'public'
              and data_type in ('character varying', 'text', 'character', 'json', 'jsonb')
            order by table_name, column_name
        SQL);

        return array_map(
            fn (object $row): array => [
                'table' => (string) $row->table_name,
                'column' => (string) $row->column_name,
            ],
            $rows,
        );
    }

    /**
     * @return array<int, string> "table.column" locations containing the needle.
     */
    public static function databaseHits(string $needle): array
    {
        $hits = [];

        foreach (self::scannableColumns() as $column) {
            $table = self::quote($column['table']);
            $name = self::quote($column['column']);

            $found = DB::selectOne(
                "select 1 as found from {$table} where cast({$name} as text) like ? limit 1",
                ['%'.$needle.'%'],
            );

            if ($found !== null) {
                $hits[] = $column['table'].'.'.$column['column'];
            }
        }

        return $hits;
    }

    /**
     * @return array<int, string> Relative file paths containing the needle.
     */
    public static function fileHits(string $directory, string $needle): array
    {
        if (! File::isDirectory($directory)) {
            return [];
        }

        $hits = [];

        foreach (File::allFiles($directory) as $file) {
            if (str_contains($file->getContents(), $needle)) {
                $hits[] = $file->getRelativePathname();
            }
        }

        return $hits;
    }

    /**
     * @return array<int, string>
     */
    public static function tableNames(): array
    {
        $rows = DB::select("select tablename from pg_tables where schemaname = 'public' order by tablename");

        return array_map(fn (object $row): string => (string) $row->tablename, $rows);
    }

    /**
     * @return array<int, string>
     */
    public static function columnNames(string $table): array
    {
        $rows = DB::select(
            'select column_name from information_schema.columns where table_schema = ? and table_name = ?',
            ['public', $table],
        );

        return array_map(fn (object $row): string => (string) $row->column_name, $rows);
    }

    private static function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
