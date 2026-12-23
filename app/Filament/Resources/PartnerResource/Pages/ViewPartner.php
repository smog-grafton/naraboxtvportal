<?php

namespace App\Filament\Resources\PartnerResource\Pages;

use App\Filament\Resources\PartnerResource;
use App\Models\CreatorAuditLog;
use App\Models\CreatorLedgerEntry;
use App\Models\Partner;
use App\Models\PartnerCommissionOverride;
use App\Models\PaymentTransaction;
use App\Services\FrontendUrlService;
use App\Services\PartnerAdministrationService;
use App\Services\PartnerAnalyticsService;
use App\Services\PartnerCommissionPolicy;
use App\Services\PartnerTransactionAssignmentService;
use App\Services\PartnerWalletService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class ViewPartner extends ViewRecord
{
    protected static string $resource = PartnerResource::class;

    protected static string $view = 'filament.resources.partner-resource.pages.view-partner';

    public string $range = 'all';

    public ?string $fromDate = null;

    public ?string $toDate = null;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
            Actions\Action::make('manage_partner_withdrawals')
                ->label('Manage partner withdrawals')
                ->icon('heroicon-o-banknotes')
                ->color('warning')
                ->visible(fn (): bool => PartnerResource::canManagePartnerFinance())
                ->url(fn (): string => PartnerResource::getUrl('edit', ['record' => $this->record])),
            Actions\Action::make('release_pending_earnings')
                ->label('Approve & release pending earnings')
                ->icon('heroicon-o-arrow-up-circle')
                ->color('success')
                ->visible(fn (): bool => PartnerResource::canManagePartnerFinance())
                ->requiresConfirmation()
                ->modalHeading('Release pending partner earnings now?')
                ->modalDescription('This overrides the normal payout hold for every pending eligible commission belonging to this partner and moves it into Available to withdraw.')
                ->action(function (): void {
                    $result = app(PartnerWalletService::class)->releasePendingForPartner($this->record, auth()->user());
                    Notification::make()
                        ->title('Pending partner earnings released')
                        ->body($result['count'].' earning(s) moved to available: UGX '.number_format($result['amount_minor']))
                        ->success()
                        ->send();
                }),
            Actions\Action::make('manual_adjustment')
                ->label('Adjust funds')
                ->icon('heroicon-o-banknotes')
                ->visible(fn (): bool => PartnerResource::canManagePartnerFinance())
                ->form([
                    Forms\Components\Select::make('direction')
                        ->options(['credit' => 'Credit', 'debit' => 'Debit'])
                        ->required(),
                    Forms\Components\TextInput::make('amount')
                        ->label('Amount (UGX)')
                        ->integer()
                        ->minValue(1)
                        ->required(),
                    Forms\Components\Textarea::make('reason')->required()->maxLength(500),
                    Forms\Components\Textarea::make('internal_note')->maxLength(2000),
                    Forms\Components\Select::make('category')->options([
                        'bonus' => 'Bonus', 'correction' => 'Correction', 'commission_correction' => 'Commission correction',
                        'manual_payment' => 'Manual payment', 'refund' => 'Refund', 'penalty' => 'Penalty', 'other' => 'Other',
                    ])->required()->default('correction'),
                ])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    $amount = (int) $data['amount'];
                    app(PartnerWalletService::class)->adjust(
                        $this->record,
                        $data['direction'] === 'debit' ? -$amount : $amount,
                        $data['reason'],
                        $data['internal_note'] ?? null,
                        auth()->user(),
                        $data['category'] ?? 'correction',
                        (string) \Illuminate\Support\Str::uuid()
                    );
                    Notification::make()->title('Audited partner adjustment posted')->success()->send();
                }),
            Actions\ActionGroup::make([
                Actions\Action::make('boost_commission')
                    ->label('Boost for a while')
                    ->icon('heroicon-o-arrow-trending-up')
                    ->modalHeading('Give this partner a temporary boost')
                    ->modalDescription('When it finishes, or when you end it, the partner goes back to the standard rate.')
                    ->form([
                        ...$this->rateFields('Boosted commission'),
                        Forms\Components\DateTimePicker::make('starts_at')->required()->default(now()),
                        Forms\Components\DateTimePicker::make('ends_at')->required()->after('starts_at'),
                        ...$this->reasonFields(),
                    ])
                    ->action(fn (array $data) => $this->changeRate($data, PartnerCommissionOverride::BOOST, 'Boost saved')),
                Actions\Action::make('lower_commission')
                    ->label('Lower or pause')
                    ->icon('heroicon-o-arrow-trending-down')
                    ->color('danger')
                    ->modalHeading('Lower this partner’s commission')
                    ->modalDescription('Starts now and ends any boost that is running. New payments use the lower rate; money already earned stays. The partner’s portal shows the rate they are on.')
                    ->form([
                        ...$this->rateFields('New commission', 'Enter 0 to pause earnings.'),
                        Forms\Components\DateTimePicker::make('ends_at')
                            ->label('Ends')
                            ->minDate(now())
                            ->helperText('Leave empty to keep it until you end it.'),
                        ...$this->reasonFields(),
                    ])
                    ->requiresConfirmation()
                    ->action(fn (array $data) => $this->changeRate($data, PartnerCommissionOverride::REDUCTION, 'Commission lowered', true)),
                Actions\Action::make('commission_scope')
                    ->label('Which payments pay')
                    ->icon('heroicon-o-arrow-path')
                    ->fillForm(fn (): array => ['scope' => $this->record->commission_scope ?? 'programme'])
                    ->form([
                        Forms\Components\Select::make('scope')
                            ->label('This partner earns on')
                            ->options([
                                'programme' => 'Follow the programme rule in the finance settings',
                                PartnerCommissionPolicy::FIRST_PAYMENT => 'The first payment of each viewer',
                                PartnerCommissionPolicy::ALL_PAYMENTS => 'Every payment inside the commission period',
                            ])
                            ->required(),
                        Forms\Components\Textarea::make('reason')->label('Internal reason')->required()->maxLength(1000),
                    ])
                    ->action(function (array $data): void {
                        app(PartnerAdministrationService::class)->setCommissionScope(
                            $this->record, auth()->user(), $data['scope'] === 'programme' ? null : $data['scope'], $data['reason']
                        );
                        Notification::make()->title('Payment rule saved')->success()->send();
                    }),
                Actions\Action::make('start_earnings_review')
                    ->label('Hold earnings for review')
                    ->icon('heroicon-o-shield-exclamation')
                    ->color('warning')
                    ->visible(fn (): bool => $this->record->earnings_review_at === null)
                    ->modalDescription('Pending earnings stop moving to Available until you close the review. The partner sees that a review is open.')
                    ->form([Forms\Components\Textarea::make('reason')->label('Internal reason')->required()->maxLength(1000)])
                    ->requiresConfirmation()
                    ->action(function (array $data): void {
                        app(PartnerAdministrationService::class)->startEarningsReview($this->record, auth()->user(), $data['reason']);
                        Notification::make()->title('Pending earnings are on hold')->warning()->send();
                    }),
                Actions\Action::make('end_earnings_review')
                    ->label('Close the review')
                    ->icon('heroicon-o-shield-check')
                    ->color('success')
                    ->visible(fn (): bool => $this->record->earnings_review_at !== null)
                    ->form([Forms\Components\Textarea::make('reason')->label('What you found')->required()->maxLength(1000)])
                    ->action(function (array $data): void {
                        app(PartnerAdministrationService::class)->endEarningsReview($this->record, auth()->user(), $data['reason']);
                        Notification::make()->title('Review closed; earnings release as normal again')->success()->send();
                    }),
            ])
                ->label('Commission')
                ->icon('heroicon-o-receipt-percent')
                ->button()
                ->visible(fn (): bool => PartnerResource::canManagePartnerFinance()),
            Actions\Action::make('assign_transaction')
                ->label('Assign / reassign payment')
                ->icon('heroicon-o-link')
                ->visible(fn (): bool => PartnerResource::canManagePartnerFinance())
                ->form([
                    Forms\Components\Select::make('transaction_id')
                        ->label('Successful transaction')
                        ->searchable()
                        ->live()
                        ->getSearchResultsUsing(fn (string $search): array => PaymentTransaction::query()
                            ->where('status', 'SUCCESS')
                            ->where(function (Builder $query) use ($search): void {
                                $query->where('transaction_ref', 'like', "%{$search}%")
                                    ->orWhereHas('user', fn (Builder $query) => $query
                                        ->where('name', 'like', "%{$search}%")
                                        ->orWhere('email', 'like', "%{$search}%"));
                            })
                            ->latest()->limit(30)->get()
                            ->mapWithKeys(fn (PaymentTransaction $transaction): array => [
                                $transaction->id => $transaction->transaction_ref.' · UGX '.number_format((float) $transaction->amount),
                            ])->all())
                        ->getOptionLabelUsing(fn ($value): ?string => ($transaction = PaymentTransaction::find($value))
                            ? $transaction->transaction_ref.' · UGX '.number_format((float) $transaction->amount)
                            : null)
                        ->required(),
                    Forms\Components\Placeholder::make('financial_preview')
                        ->label('Financial effect before confirmation')
                        ->content(function (Forms\Get $get): string {
                            $transactionId = $get('transaction_id');
                            if (! $transactionId || ! ($transaction = PaymentTransaction::find($transactionId))) {
                                return 'Select a transaction to see its current attribution and commission effect.';
                            }
                            $preview = app(PartnerTransactionAssignmentService::class)->preview($transaction, $this->record);

                            return $preview['current_partner'].' → '.$this->record->display_name
                                .' · payment '.$this->money($preview['transaction_amount_minor'])
                                .' · old commission '.$this->money($preview['old_commission_minor'])
                                .' · new commission '.$this->money($preview['new_commission_minor'])
                                .' · net effect '.$this->money($preview['financial_effect_minor']);
                        }),
                    Forms\Components\Textarea::make('reason')
                        ->helperText('Required audit evidence explaining how this partner acquired the viewer.')
                        ->required()->maxLength(2000),
                ])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    $earning = app(PartnerTransactionAssignmentService::class)->assignUnattributed(
                        PaymentTransaction::findOrFail($data['transaction_id']),
                        $this->record,
                        auth()->user(),
                        $data['reason']
                    );
                    Notification::make()
                        ->title('Payment assignment corrected; UGX '.number_format((int) $earning->partner_amount_minor).' commission posted')
                        ->success()->send();
                }),
            Actions\Action::make('suspend')
                ->label('Suspend')
                ->icon('heroicon-o-pause-circle')
                ->color('danger')
                ->visible(fn (): bool => $this->record->status !== 'suspended')
                ->form([Forms\Components\Textarea::make('reason')->required()->maxLength(1000)])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    app(PartnerAdministrationService::class)->suspend($this->record, auth()->user(), $data['reason']);
                    Notification::make()->title('Partner suspended; history was preserved')->warning()->send();
                }),
            Actions\Action::make('resume')
                ->label('Resume')
                ->icon('heroicon-o-play-circle')
                ->color('success')
                ->visible(fn (): bool => $this->record->status === 'suspended')
                ->form([Forms\Components\Textarea::make('reason')->required()->maxLength(1000)])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    app(PartnerAdministrationService::class)->resume($this->record, auth()->user(), $data['reason']);
                    Notification::make()->title('Partner resumed')->success()->send();
                }),
        ];
    }

    /** Shown beside each boost or reduction that is running or scheduled. */
    public function endRateChangeAction(): Actions\Action
    {
        return Actions\Action::make('endRateChange')
            ->label('End now')
            ->color('danger')
            ->size('sm')
            ->authorize(fn (): bool => PartnerResource::canManagePartnerFinance())
            ->modalHeading('End this rate now?')
            ->modalDescription('New payments go back to the standard rate straight away. Payments already started keep the rate they had.')
            ->form([Forms\Components\Textarea::make('reason')->label('Internal reason')->required()->maxLength(1000)])
            ->requiresConfirmation()
            ->action(function (array $data, array $arguments): void {
                app(PartnerAdministrationService::class)->endCommissionOverride(
                    $this->record->commissionOverrides()->findOrFail($arguments['change'] ?? 0),
                    auth()->user(),
                    $data['reason']
                );
                Notification::make()
                    ->title('Back to '.number_format($this->record->rateFor('SUBSCRIPTION') / 100, 2).'%')
                    ->success()->send();
            });
    }

    public function campaignRateAction(): Actions\Action
    {
        return Actions\Action::make('campaignRate')
            ->label('Set rate')
            ->size('sm')
            ->color('gray')
            ->authorize(fn (): bool => PartnerResource::canManagePartnerFinance())
            ->modalHeading('Rate for this campaign')
            ->form([
                Forms\Components\TextInput::make('percentage')->label('Commission')
                    ->numeric()->minValue(0)->maxValue(100)->step(0.01)->suffix('%')
                    ->helperText('Leave empty to use the partner’s own rate.'),
                Forms\Components\Textarea::make('reason')->label('Internal reason')->required()->maxLength(1000),
            ])
            ->action(function (array $data, array $arguments): void {
                app(PartnerAdministrationService::class)->setCampaignRate(
                    $this->record->campaigns()->findOrFail($arguments['campaign'] ?? 0),
                    auth()->user(),
                    filled($data['percentage']) ? (int) round(((float) $data['percentage']) * 100) : null,
                    $data['reason']
                );
                Notification::make()->title('Campaign rate saved')->success()->send();
            });
    }

    public function rejectEarningAction(): Actions\Action
    {
        return Actions\Action::make('rejectEarning')
            ->label('Take back')
            ->size('sm')
            ->color('danger')
            ->authorize(fn (): bool => PartnerResource::canManagePartnerFinance())
            ->modalHeading('Take back this commission?')
            ->modalDescription('Use this for a commission that came from fake sign-ups. The partner sees it as reversed.')
            ->form([Forms\Components\Textarea::make('reason')->label('Internal reason')->required()->maxLength(1000)])
            ->requiresConfirmation()
            ->action(function (array $data, array $arguments): void {
                app(PartnerWalletService::class)->rejectEarning(
                    $this->record->earnings()->findOrFail($arguments['earning'] ?? 0),
                    auth()->user(),
                    $data['reason']
                );
                Notification::make()->title('Commission taken back')->success()->send();
            });
    }

    /** @return array<int, Forms\Components\Component> */
    private function rateFields(string $label, ?string $help = null): array
    {
        return [
            Forms\Components\TextInput::make('percentage')->label($label)
                ->numeric()->minValue(0)->maxValue(100)->step(0.01)->suffix('%')->required()
                ->helperText(trim('Standard rate: '.number_format($this->record->default_commission_bps / 100, 2).'%. '.$help)),
            Forms\Components\Select::make('transaction_type')
                ->label('Applies to')
                ->options([
                    'ALL' => 'All payments', 'RENT' => 'Rentals', 'BUY' => 'Purchases', 'SUBSCRIPTION' => 'Subscriptions',
                ])->default('ALL')->required(),
        ];
    }

    /** @return array<int, Forms\Components\Component> */
    private function reasonFields(): array
    {
        return [
            Forms\Components\Textarea::make('reason')->label('Internal reason')->required()->maxLength(1000)
                ->helperText('Kept in the audit log. Partners do not see it.'),
            Forms\Components\Textarea::make('partner_note')->label('Note to the partner (optional)')->maxLength(500)
                ->helperText('Shown next to the rate in their portal.'),
        ];
    }

    /** @param array<string, mixed> $data */
    private function changeRate(array $data, string $kind, string $title, bool $replace = false): void
    {
        app(PartnerAdministrationService::class)->createCommissionOverride(
            $this->record,
            auth()->user(),
            (int) round(((float) $data['percentage']) * 100),
            CarbonImmutable::parse($data['starts_at'] ?? now()),
            filled($data['ends_at'] ?? null) ? CarbonImmutable::parse($data['ends_at']) : null,
            $data['reason'],
            $data['transaction_type'] === 'ALL' ? null : $data['transaction_type'],
            $data['partner_note'] ?? null,
            $replace,
            $kind,
        );
        Notification::make()->title($title)->success()->send();
    }

    protected function getViewData(): array
    {
        /** @var Partner $partner */
        $partner = $this->record->load('user');
        [$from, $until] = $this->period();
        $apply = function (Builder|Relation $query, string $column) use ($from, $until): Builder|Relation {
            if ($from) {
                $query->where($column, '>=', $from);
            }
            if ($until) {
                $query->where($column, '<=', $until);
            }

            return $query;
        };

        return [
            'partner' => $partner,
            'canManageFinance' => PartnerResource::canManagePartnerFinance(),
            'metrics' => app(PartnerAnalyticsService::class)->summary($partner, $from, $until),
            'attributions' => $apply($partner->attributions()->with(['user:id,name,email,created_at', 'campaign']), 'attributed_at')
                ->latest('attributed_at')->limit(50)->get(),
            'earnings' => $apply($partner->earnings()->with(['transaction.paymentGateway', 'transaction.user:id,name,email', 'campaign']), 'earned_at')
                ->latest('earned_at')->limit(50)->get(),
            'events' => $apply($partner->referralEvents()->with('campaign'), 'occurred_at')
                ->latest('occurred_at')->limit(50)->get(),
            'campaigns' => $partner->campaigns()->withCount(['attributions', 'referralEvents'])->latest()->get(),
            'benefits' => $partner->benefits()->with('benefitType')->withCount('claims')->get(),
            'withdrawals' => $partner->withdrawals()->with(['payoutMethod', 'approvedByUser'])->latest('requested_at')->limit(50)->get(),
            'ledger' => CreatorLedgerEntry::query()
                ->where('user_id', $partner->user_id)
                ->whereIn('reference_type', [\App\Models\PartnerEarning::class, 'partner_withdrawal', 'partner_adjustment'])
                ->latest()->limit(100)->get(),
            'overrides' => $partner->commissionOverrides()->with(['createdBy:id,name', 'endedBy:id,name'])->latest('starts_at')->latest('id')->get(),
            'commission' => app(PartnerCommissionPolicy::class)->describe($partner),
            'auditLogs' => CreatorAuditLog::query()
                ->with('actor:id,name')
                ->where('subject_user_id', $partner->user_id)
                ->where('event', 'like', 'partner.%')
                ->latest()->limit(100)->get(),
            'referralUrl' => app(FrontendUrlService::class)->url('/join/'.rawurlencode($partner->slug)),
        ];
    }

    /** @return array{CarbonInterface|null, CarbonInterface|null} */
    private function period(): array
    {
        return match ($this->range) {
            'today' => [now()->startOfDay(), now()->endOfDay()],
            '7_days' => [now()->subDays(6)->startOfDay(), now()->endOfDay()],
            '30_days' => [now()->subDays(29)->startOfDay(), now()->endOfDay()],
            'this_month' => [now()->startOfMonth(), now()->endOfMonth()],
            'previous_month' => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
            'custom' => [
                $this->fromDate ? CarbonImmutable::parse($this->fromDate)->startOfDay() : null,
                $this->toDate ? CarbonImmutable::parse($this->toDate)->endOfDay() : null,
            ],
            default => [null, null],
        };
    }

    public function money(mixed $amount): string
    {
        return 'UGX '.number_format((int) $amount);
    }

    public function maskedEmail(?string $email): string
    {
        if (! $email || ! str_contains($email, '@')) {
            return '—';
        }
        [$name, $domain] = explode('@', $email, 2);

        return mb_substr($name, 0, 2).'***@'.$domain;
    }

    public function canonical(mixed $minor, mixed $legacyMajor): int
    {
        return app(PartnerAnalyticsService::class)->canonicalAmount($minor, $legacyMajor);
    }
}
