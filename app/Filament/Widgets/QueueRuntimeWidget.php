<?php

namespace App\Filament\Widgets;

use App\Models\CommunicationLog;
use App\Models\PaymentTransaction;
use App\Services\QueueRuntimeService;
use App\Support\AdminPermissionRegistry;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Cache;

class QueueRuntimeWidget extends Widget
{
    protected static ?int $sort = 3;

    protected static string $view = 'filament.widgets.queue-runtime';

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->user()?->hasPermission(AdminPermissionRegistry::OPERATE_SYSTEM) ?? false;
    }

    protected function getViewData(): array
    {
        $runtime = app(QueueRuntimeService::class);
        $rows = [];
        foreach ($runtime->workloads() as [$connection, $queue]) {
            try {
                $rows[] = $runtime->snapshot($connection, $queue);
            } catch (\Throwable $error) {
                report($error);
                $rows[] = compact('connection', 'queue') + ['error' => 'Unavailable — check runtime logs'];
            }
        }

        return [
            'queues' => $rows,
            'scheduler' => Cache::get('runtime:scheduler'),
            'lastEmail' => CommunicationLog::where('channel', 'email')->max('sent_at'),
            'oldestEmail' => CommunicationLog::where('channel', 'email')->where('status', 'pending')->min('created_at'),
            'emailsWaiting' => CommunicationLog::where('channel', 'email')->where('status', 'pending')->count(),
            'lastReconciled' => PaymentTransaction::max('last_reconciled_at'),
            // Observed provider status only; this is not a fresh provider API poll.
            'providerSuccessPending' => PaymentTransaction::where('status', 'PENDING')
                ->whereIn('provider_status', ['Success', 'SUCCESS', 'COMPLETED', 'successful'])->count(),
        ];
    }
}
