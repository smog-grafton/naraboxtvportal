<x-filament-widgets::widget wire:poll.30s>
    <x-filament::section heading="Queue runtime">
        <p class="text-sm text-gray-500 mb-4">Scheduler last seen: {{ $scheduler ?? 'No heartbeat observed' }}. Worker state below is based on application heartbeats, not a Redis connectivity check.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead><tr class="border-b"><th class="p-2">Connection / queue</th><th>Ready</th><th>Reserved</th><th>Delayed</th><th>Oldest</th><th>Processed/min (5m)</th><th>Failed today</th><th>Worker heartbeat</th></tr></thead>
                <tbody>
                @foreach ($queues as $queue)
                    <tr class="border-b border-gray-200 dark:border-gray-700">
                        <td class="p-2">{{ $queue['connection'] }} / {{ $queue['queue'] }}</td>
                        @if (isset($queue['error']))
                            <td colspan="7">{{ $queue['error'] }}</td>
                        @else
                            <td>{{ number_format($queue['ready']) }}</td><td>{{ number_format($queue['reserved']) }}</td><td>{{ number_format($queue['delayed']) }}</td>
                            <td>{{ $queue['oldest_at'] ? \Carbon\Carbon::createFromTimestamp($queue['oldest_at'])->diffForHumans() : '—' }}{{ $queue['oldest_sampled'] ? ' (sample)' : '' }}</td>
                            <td>{{ $queue['processed_per_minute'] }}</td><td>{{ $queue['failed_today'] }}</td>
                            <td>{{ ($queue['heartbeat']['expires_at'] ?? 0) > time() ? ucfirst($queue['heartbeat']['phase']) : 'No recent heartbeat' }}@if($queue['heartbeat']) · {{ \Carbon\Carbon::createFromTimestamp($queue['heartbeat']['seen_at'])->diffForHumans() }}@endif</td>
                        @endif
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="grid gap-2 mt-4 text-sm sm:grid-cols-2">
            <p>Email delivery logs waiting: {{ number_format($emailsWaiting) }} · oldest {{ $oldestEmail ?? '—' }}</p>
            <p>Last email delivered: {{ $lastEmail ?? 'None recorded' }}</p>
            <p>Provider-success / system-pending recorded: {{ number_format($providerSuccessPending) }}</p>
            <p>Last payment reconciliation: {{ $lastReconciled ?? 'None recorded' }}</p>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
