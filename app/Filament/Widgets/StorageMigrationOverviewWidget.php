<?php

namespace App\Filament\Widgets;

use App\Models\StorageMigrationRun;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Number;

class StorageMigrationOverviewWidget extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $run = StorageMigrationRun::query()->latest('id')->first();
        if (! $run) {
            return [Stat::make('Storage migration', 'No scan yet')->description('Scan Laravel-owned assets before queuing a migration.')];
        }

        $pending = max(0, $run->eligible_files - $run->successful_files - $run->failed_files);

        return [
            Stat::make('Discovered', number_format($run->total_files))->description(Number::fileSize($run->total_bytes)),
            Stat::make('Verified', number_format($run->successful_files))->description("{$run->status} · ".Number::fileSize($run->transferred_bytes)),
            Stat::make('Pending', number_format($pending))->description("{$run->skipped_files} skipped"),
            Stat::make('Failed', number_format($run->failed_files))->description('Retry only failed items'),
        ];
    }
}
