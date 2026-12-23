<x-filament-panels::page>
    <div class="space-y-6" x-data="{ tab: 'overview' }">
        <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900">
            <div class="flex flex-col gap-6 xl:flex-row xl:items-start xl:justify-between">
                <div class="flex items-start gap-4">
                    @if ($partner->profileImageUrl())
                        <img src="{{ $partner->profileImageUrl() }}" alt="{{ $partner->display_name }}" class="h-20 w-20 rounded-full object-cover ring-2 ring-primary-500/30">
                    @else
                        <div class="flex h-20 w-20 items-center justify-center rounded-full bg-primary-500/10 text-2xl font-bold text-primary-600">{{ mb_strtoupper(mb_substr($partner->display_name, 0, 1)) }}</div>
                    @endif
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-2xl font-bold text-gray-950 dark:text-white">{{ $partner->display_name }}</h2>
                            <x-filament::badge :color="$partner->status === 'active' ? 'success' : ($partner->status === 'suspended' ? 'danger' : 'warning')">{{ ucfirst($partner->status) }}</x-filament::badge>
                        </div>
                        <p class="mt-1 text-sm text-gray-500">{{ $partner->user?->name }} · {{ $partner->user?->email }}</p>
                        <div class="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-sm">
                            <span><strong>Code:</strong> {{ $partner->referral_code }}</span>
                            <span><strong>Joined:</strong> {{ $partner->created_at?->format('d M Y') }}</span>
                            @if ($canManageFinance)
                                <span><strong>Base:</strong> {{ number_format($partner->default_commission_bps / 100, 2) }}%</span>
                                <span><strong>Effective now:</strong> {{ number_format($partner->rateFor('SUBSCRIPTION') / 100, 2) }}%</span>
                            @endif
                        </div>
                        @if ($partner->suspension_reason)
                            <p class="mt-3 rounded-lg bg-danger-50 px-3 py-2 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">Suspension reason: {{ $partner->suspension_reason }}</p>
                        @endif
                    </div>
                </div>
                <div class="min-w-0 rounded-lg bg-gray-50 p-4 text-sm dark:bg-white/5 xl:max-w-xl">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Public referral link</p>
                    <a href="{{ $referralUrl }}" target="_blank" rel="noopener" class="mt-2 block break-all font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $referralUrl }}</a>
                </div>
            </div>
        </section>

        <section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-white/10 dark:bg-gray-900">
            <div class="flex flex-wrap items-end gap-3">
                <label class="min-w-44 text-sm font-medium">Reporting period
                    <select wire:model.live="range" class="mt-1 block w-full rounded-lg border-gray-300 bg-white text-sm dark:border-white/10 dark:bg-gray-950">
                        <option value="all">All time</option><option value="today">Today</option><option value="7_days">Last 7 days</option><option value="30_days">Last 30 days</option><option value="this_month">This month</option><option value="previous_month">Previous month</option><option value="custom">Custom</option>
                    </select>
                </label>
                @if ($this->range === 'custom')
                    <label class="text-sm font-medium">From<input type="date" wire:model.live="fromDate" class="mt-1 block rounded-lg border-gray-300 bg-white text-sm dark:border-white/10 dark:bg-gray-950"></label>
                    <label class="text-sm font-medium">To<input type="date" wire:model.live="toDate" class="mt-1 block rounded-lg border-gray-300 bg-white text-sm dark:border-white/10 dark:bg-gray-950"></label>
                @endif
                <p class="pb-2 text-xs text-gray-500">Traffic and earnings respect this period. Wallet balances remain the current ledger balance.</p>
            </div>
        </section>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            @php
                $metricCards = [
                ['Referral visits', $metrics['referral_visits']],
                ['Unique visitors', $metrics['unique_referral_visitors']],
                ['Registrations', $metrics['registrations']],
                ['Paying viewers', $metrics['paying_viewers']],
                ['Successful transactions', $metrics['successful_transactions']],
                ];
                if ($canManageFinance) {
                    $metricCards = array_merge($metricCards, [
                ['Gross referred revenue', $this->money($metrics['gross_referred_revenue_minor'])],
                ['Refunded revenue', $this->money($metrics['refunded_revenue_minor'])],
                ['Net commissionable revenue', $this->money($metrics['net_commissionable_revenue_minor'])],
                ['Commission earned', $this->money($metrics['commission_earned_minor'])],
                ['Pending settlement', $this->money($metrics['pending_commission_minor'])],
                ['Available to withdraw', $this->money($metrics['available_balance_minor'])],
                ['Reserved for payout', $this->money($metrics['reserved_balance_minor'])],
                ['Lifetime earnings', $this->money($metrics['lifetime_earnings_minor'])],
                ['Total paid', $this->money($metrics['total_paid_minor'])],
                    ]);
                }
                $metricCards[] = ['Registration → pay', number_format($metrics['payment_conversion_rate'], 2).'%'];
            @endphp
            @foreach ($metricCards as [$label, $value])
                <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-white/10 dark:bg-gray-900">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500">{{ $label }}</p>
                    <p class="mt-2 text-xl font-bold text-gray-950 dark:text-white">{{ $value }}</p>
                </div>
            @endforeach
        </section>

        <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-white/10 dark:bg-gray-900">
            <h3 class="font-semibold text-gray-950 dark:text-white">Conversion funnel</h3>
            <div class="mt-4 grid gap-3 md:grid-cols-4">
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-white/5"><strong>{{ $metrics['unique_referral_visitors'] }}</strong><span class="ml-2 text-sm text-gray-500">unique visitors</span></div>
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-white/5"><strong>{{ $metrics['registrations'] }}</strong><span class="ml-2 text-sm text-gray-500">registrations ({{ number_format($metrics['registration_conversion_rate'], 2) }}%)</span></div>
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-white/5"><strong>{{ $metrics['paying_viewers'] }}</strong><span class="ml-2 text-sm text-gray-500">unique paying viewers ({{ number_format($metrics['payment_conversion_rate'], 2) }}%)</span></div>
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-white/5"><strong>{{ $metrics['successful_transactions'] }}</strong><span class="ml-2 text-sm text-gray-500">successful payments</span></div>
            </div>
            <p class="mt-3 text-xs text-gray-500">Paying viewers are unique users. Transactions are payment events, so one paying viewer can legitimately produce many transactions.</p>
        </section>

        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white p-2 shadow-sm dark:border-white/10 dark:bg-gray-900">
            <div class="flex min-w-max gap-1">
                @php
                    $tabs = ['overview' => 'Overview', 'referrals' => 'Referrals', 'benefits' => 'Benefits', 'campaigns' => 'Campaigns', 'attribution' => 'Attribution'];
                    if ($canManageFinance) {
                        $tabs = array_merge($tabs, ['earnings' => 'Transactions & earnings', 'withdrawals' => 'Withdrawals', 'audit' => 'Audit log']);
                    }
                @endphp
                @foreach ($tabs as $key => $label)
                    <button type="button" @click="tab = '{{ $key }}'" :class="tab === '{{ $key }}' ? 'bg-primary-600 text-white' : 'text-gray-600 dark:text-gray-300'" class="rounded-lg px-4 py-2 text-sm font-medium">{{ $label }}</button>
                @endforeach
            </div>
        </div>

        <section x-show="tab === 'overview'" class="grid gap-6 xl:grid-cols-2">
            @if ($canManageFinance)
            <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-gray-900">
                <h3 class="font-semibold">Commission-rate evidence</h3>
                <div class="mt-4 space-y-2">
                    @forelse ($metrics['rate_breakdown'] as $row)
                        <div class="flex justify-between rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5"><span>{{ number_format($row['rate_bps'] / 100, 2) }}% · {{ $row['transactions'] }} transactions</span><strong>{{ $this->money($row['commission_minor']) }}</strong></div>
                    @empty <p class="text-sm text-gray-500">No commission rows in this period.</p> @endforelse
                </div>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-gray-900">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 class="font-semibold">Commission now: {{ number_format($commission['rate_bps'] / 100, 2) }}%</h3>
                    <span class="text-sm text-gray-500">Standard {{ number_format($commission['standard_rate_bps'] / 100, 2) }}%</span>
                </div>
                <p class="mt-1 text-sm text-gray-500">
                    {{ $commission['scope'] === 'first_payment' ? 'Earns on the first payment of each viewer.' : 'Earns on every payment inside the commission period.' }}
                    This is what the partner sees too.
                </p>
                @if ($commission['under_review_since'])
                    <p class="mt-3 rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-300">Pending earnings are on hold for review: {{ $partner->earnings_review_reason }}</p>
                @endif
                <div class="mt-4 space-y-2">
                    @forelse ($overrides as $override)
                        <div class="rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                            <div class="flex items-start justify-between gap-3">
                                <strong>{{ number_format($override->percentage_bps / 100, 2) }}% · {{ ['boost' => 'Boost', 'reduction' => 'Lower rate', 'inactive' => 'Inactivity rule'][$override->kind] ?? 'Temporary rate' }}{{ $override->transaction_type ? ' · '.ucfirst(strtolower($override->transaction_type)) : '' }}</strong>
                                <span class="flex items-center gap-2">
                                    <x-filament::badge :color="$override->state() === 'running' ? 'success' : ($override->state() === 'scheduled' ? 'info' : 'gray')">{{ ucfirst($override->state()) }}</x-filament::badge>
                                    @if (in_array($override->state(), ['running', 'scheduled'], true))
                                        {{ ($this->endRateChangeAction)(['change' => $override->id]) }}
                                    @endif
                                </span>
                            </div>
                            <p class="mt-1 text-gray-500">{{ $override->starts_at?->format('d M Y H:i') }} → {{ ($override->ended_at ?? $override->ends_at)?->format('d M Y H:i') ?? 'until you end it' }} · {{ $override->createdBy?->name ?? 'System' }}: {{ $override->reason }}</p>
                            @if ($override->end_reason)<p class="mt-1 text-gray-500">Ended by {{ $override->endedBy?->name ?? 'System' }}: {{ $override->end_reason }}</p>@endif
                        </div>
                    @empty <p class="text-sm text-gray-500">No boosts or lower rates yet. Use the Commission button above.</p> @endforelse
                </div>
            </div>
            @if ($partner->application_details || $partner->social_links)
                <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-gray-900">
                    <h3 class="font-semibold">What they told us when they applied</h3>
                    <dl class="mt-4 space-y-2 text-sm">
                        @foreach (array_merge($partner->application_details ?? [], $partner->social_links ?? []) as $question => $reply)
                            <div class="flex flex-col gap-1 rounded-lg bg-gray-50 p-3 dark:bg-white/5"><dt class="text-gray-500">{{ ucfirst(str_replace('_', ' ', $question)) }}</dt><dd>{{ is_array($reply) ? implode(', ', $reply) : $reply }}</dd></div>
                        @endforeach
                    </dl>
                </div>
            @endif
            @else
                <div class="rounded-xl border border-gray-200 bg-white p-5 text-sm text-gray-500 dark:border-white/10 dark:bg-gray-900">Financial details require the partner-finance permission.</div>
            @endif
        </section>

        <section x-show="tab === 'referrals'" x-cloak>@include('filament.resources.partner-resource.pages.partials.table', ['headers' => ['Viewer', 'Registered', 'Method', 'Campaign', 'Valid until'], 'rows' => $attributions->map(fn ($a) => [$a->user?->name ?: 'Viewer #'.$a->user_id, $a->attributed_at?->format('d M Y H:i'), str_replace('_', ' ', $a->attribution_method), $a->campaign?->name ?: 'Main link', $a->commission_valid_until?->format('d M Y') ?: 'No expiry'])])</section>
        @if ($canManageFinance)
        <section x-show="tab === 'earnings'" x-cloak>@include('filament.resources.partner-resource.pages.partials.table', ['headers' => ['Transaction', 'Viewer', 'Gross', 'Commissionable', 'Rate', 'Partner commission', 'Status', 'Available', ''], 'rows' => $earnings->map(fn ($e) => [$e->transaction?->transaction_ref ?: '#'.$e->transaction_id, ($e->transaction?->user?->name ?: 'Viewer').' · '.$this->maskedEmail($e->transaction?->user?->email), $this->money($this->canonical($e->gross_amount_minor, $e->gross_amount)), $this->money($this->canonical($e->commissionable_amount_minor, $e->commissionable_amount)), number_format($e->partner_rate_bps / 100, 2).'%', $this->money($this->canonical($e->partner_amount_minor, $e->partner_amount)), $e->status, $e->available_at?->format('d M Y H:i') ?: '—', in_array($e->status, ['pending', 'available'], true) ? ($this->rejectEarningAction)(['earning' => $e->id]) : ''])])</section>
        @endif
        <section x-show="tab === 'benefits'" x-cloak>@include('filament.resources.partner-resource.pages.partials.table', ['headers' => ['Benefit', 'Global switch', 'Partner switch', 'Starts', 'Ends', 'Claims'], 'rows' => $benefits->map(fn ($b) => [$b->benefitType?->name, $b->benefitType?->globally_enabled ? 'Enabled' : 'Disabled', $b->enabled ? 'Enabled' : 'Disabled', $b->starts_at?->format('d M Y') ?: 'Any time', $b->ends_at?->format('d M Y') ?: 'No expiry', $b->claims_count])])</section>
        <section x-show="tab === 'campaigns'" x-cloak>@include('filament.resources.partner-resource.pages.partials.table', ['headers' => ['Campaign', 'Code', 'Status', 'Rate', 'Attributions', 'Events', 'Period', ''], 'rows' => $campaigns->map(fn ($c) => [$c->name, $c->referral_code, $c->status, $c->hasApprovedRate() ? number_format($c->commission_bps / 100, 2).'%' : 'Partner rate'.($c->commission_bps !== null ? ' (asked for '.number_format($c->commission_bps / 100, 2).'%)' : ''), $c->attributions_count, $c->referral_events_count, ($c->starts_at?->format('d M Y') ?: 'Now').' → '.($c->ends_at?->format('d M Y') ?: 'No expiry'), $canManageFinance ? ($this->campaignRateAction)(['campaign' => $c->id]) : ''])])</section>
        @if ($canManageFinance)
        <section x-show="tab === 'withdrawals'" x-cloak>
            <div class="mb-4 flex flex-col gap-3 rounded-xl border border-warning-200 bg-warning-50 p-4 text-sm dark:border-warning-500/30 dark:bg-warning-500/10 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-semibold text-gray-950 dark:text-white">Partner payout actions</p>
                    <p class="mt-1 text-gray-600 dark:text-gray-300">Approve a request for ioTec, reject it, or record an office/mobile-money payment from the partner edit screen.</p>
                </div>
                <a href="{{ \App\Filament\Resources\PartnerResource::getUrl('edit', ['record' => $partner]) }}" class="inline-flex shrink-0 items-center justify-center rounded-lg bg-warning-600 px-4 py-2 font-medium text-white hover:bg-warning-500">Open payout manager</a>
            </div>
            @include('filament.resources.partner-resource.pages.partials.table', ['headers' => ['Reference', 'Gross', 'Fee', 'Net', 'Method', 'Status', 'Provider', 'Requested', 'Failure'], 'rows' => $withdrawals->map(fn ($w) => [$w->reference, $this->money($w->amount_minor ?: $w->amount), $this->money($w->fee_amount_minor), $this->money($w->net_amount_minor), $w->payoutMethod?->method_type ?: '—', str_replace('_', ' ', $w->status), trim(($w->gateway_used ?: 'Not routed').' '.($w->provider_status ?: '')), $w->requested_at?->format('d M Y H:i'), $w->failure_reason ?: '—'])])
        </section>
        @endif
        <section x-show="tab === 'attribution'" x-cloak>
            <div class="mb-4 grid gap-4 sm:grid-cols-3"><div class="rounded-xl border p-4 dark:border-white/10"><strong>{{ $metrics['attribution']['open_clicks'] }}</strong><p class="text-xs text-gray-500">Open anonymous clicks</p></div><div class="rounded-xl border p-4 dark:border-white/10"><strong>{{ $metrics['attribution']['recovered_registrations'] }}</strong><p class="text-xs text-gray-500">IP-fallback recoveries</p></div><div class="rounded-xl border p-4 dark:border-white/10"><strong>{{ $metrics['attribution']['ambiguous_events'] }}</strong><p class="text-xs text-gray-500">Ambiguous events (never auto-assigned)</p></div></div>
            @include('filament.resources.partner-resource.pages.partials.table', ['headers' => ['When', 'Event', 'Campaign', 'Referral code', 'Click', 'Status'], 'rows' => $events->map(fn ($e) => [$e->occurred_at?->format('d M Y H:i'), $e->event_type, $e->campaign?->name ?: 'Main link', $e->referral_code, $e->anonymous_click_id ? substr($e->anonymous_click_id, 0, 8).'…' : 'Legacy visit', $e->attribution_status])])
        </section>
        @if ($canManageFinance)
        <section x-show="tab === 'audit'" x-cloak>
            <h3 class="mb-3 font-semibold">Immutable partner ledger</h3>
            @include('filament.resources.partner-resource.pages.partials.table', ['headers' => ['When', 'Type', 'Bucket', 'Amount', 'Reference', 'Description'], 'rows' => $ledger->map(fn ($l) => [$l->created_at?->format('d M Y H:i'), $l->entry_type, $l->bucket, $this->money($l->amount_minor), trim(($l->reference_type ?: '').' #'.($l->reference_id ?: '')), $l->description])])
            <h3 class="mb-3 mt-6 font-semibold">Sensitive admin actions</h3>
            @include('filament.resources.partner-resource.pages.partials.table', ['headers' => ['When', 'Action', 'Admin', 'Reason', 'Before', 'After'], 'rows' => $auditLogs->map(fn ($a) => [$a->created_at?->format('d M Y H:i'), str_replace(['partner.', '_'], ['', ' '], $a->event), $a->actor?->name ?: 'System', data_get($a->metadata, 'reason', '—'), json_encode($a->old_values), json_encode($a->new_values)])])
        </section>
        @endif
    </div>
</x-filament-panels::page>
