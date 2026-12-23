<?php

namespace App\Console\Commands;

use App\Services\Storage\StorageReferenceAuditService;
use Illuminate\Console\Command;

class AuditStorageReferences extends Command
{
    protected $signature = 'storage:migration-references';

    protected $description = 'Audit database columns that still reference local Laravel storage paths';

    public function handle(StorageReferenceAuditService $audit): int
    {
        $rows = $audit->localReferenceCounts();
        $this->table(['Table', 'Column', 'Local references'], array_map(
            fn (array $row): array => [$row['table'], $row['column'], $row['references']],
            $rows,
        ));
        $this->line('This is read-only. It does not rewrite database paths.');

        return self::SUCCESS;
    }
}
