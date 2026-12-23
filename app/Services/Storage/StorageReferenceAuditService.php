<?php

namespace App\Services\Storage;

use Illuminate\Support\Facades\DB;

class StorageReferenceAuditService
{
    /**
     * Discover columns likely to contain file references and count rows still
     * using a Laravel public-storage path. It never mutates application data.
     *
     * @return array<int, array{table: string, column: string, references: int}>
     */
    public function localReferenceCounts(): array
    {
        $connection = DB::connection();
        $columns = $connection->select(
            'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN (\'char\', \'varchar\', \'text\', \'mediumtext\', \'longtext\')',
        );
        $namePattern = '/(image|avatar|photo|logo|poster|backdrop|thumbnail|path|file|document|proof|subtitle|cover|banner)/i';
        $prefixes = array_map(
            fn (array $category): string => trim((string) ($category['prefix'] ?? ''), '/'),
            (array) config('storage_migration.categories', []),
        );
        $prefixes = array_values(array_filter($prefixes));
        $relativePattern = '^[[:space:]]*('.implode('|', array_map(fn (string $prefix): string => preg_quote($prefix, '/'), $prefixes)).')/';
        $grammar = $connection->getQueryGrammar();
        $results = [];

        foreach ($columns as $column) {
            $table = (string) $column->table_name;
            $field = (string) $column->column_name;
            if (in_array($table, ['storage_migration_runs', 'storage_migration_items'], true)
                || ! preg_match($namePattern, $field)) {
                continue;
            }

            $wrappedTable = $grammar->wrapTable($table);
            $wrappedField = $grammar->wrap($field);
            $count = (int) ($connection->selectOne(
                "SELECT COUNT(*) AS references_count FROM {$wrappedTable}
                 WHERE {$wrappedField} IS NOT NULL AND {$wrappedField} != ''
                   AND ({$wrappedField} LIKE ? OR {$wrappedField} LIKE ? OR {$wrappedField} REGEXP ?)",
                ['%/storage/%', 'storage/%', $relativePattern],
            )->references_count ?? 0);

            if ($count > 0) {
                $results[] = ['table' => $table, 'column' => $field, 'references' => $count];
            }
        }

        usort($results, fn (array $left, array $right): int => $right['references'] <=> $left['references']);

        return $results;
    }
}
