<?php

namespace App\Filament\Resources\PartnerResource\Pages;

use App\Filament\Resources\PartnerResource;
use App\Services\CreatorAuditService;
use App\Services\MoneyService;
use App\Services\PartnerWalletService;
use App\Services\WithdrawalPolicyService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EditPartner extends EditRecord
{
    protected static string $resource = PartnerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('open_partner_finance')
                ->label('Open partner finance')
                ->icon('heroicon-o-chart-bar-square')
                ->url(fn (): string => PartnerResource::getUrl('view', ['record' => $this->record])),
            Actions\Action::make('release_pending_earnings')
                ->label('Approve & release pending earnings')
                ->icon('heroicon-o-arrow-up-circle')
                ->color('success')
                ->visible(fn (): bool => PartnerResource::canManagePartnerFinance())
                ->requiresConfirmation()
                ->modalHeading('Release pending partner earnings now?')
                ->modalDescription('This moves every pending eligible partner commission into Available to withdraw immediately, bypassing the normal hold period.')
                ->action(function (): void {
                    $result = app(\App\Services\PartnerWalletService::class)->releasePendingForPartner($this->record, auth()->user());
                    Notification::make()
                        ->title('Pending partner earnings released')
                        ->body($result['count'].' earning(s) moved to available: UGX '.number_format($result['amount_minor']))
                        ->success()
                        ->send();
                }),
            Actions\Action::make('adjust_partner_balance')
                ->label('Adjust partner balance')
                ->icon('heroicon-o-banknotes')
                ->visible(fn (): bool => PartnerResource::canManagePartnerFinance())
                ->form([
                    Forms\Components\Select::make('direction')
                        ->label('Adjustment')
                        ->options([
                            'credit' => 'Add money to partner balance',
                            'debit' => 'Deduct money from partner balance',
                        ])
                        ->required()
                        ->default('credit'),
                    Forms\Components\TextInput::make('amount')
                        ->label('Amount (UGX)')
                        ->integer()
                        ->minValue(1)
                        ->required(),
                    Forms\Components\Select::make('category')
                        ->options([
                            'bonus' => 'Bonus',
                            'correction' => 'Correction',
                            'commission_correction' => 'Commission correction',
                            'manual_payment' => 'Manual payment',
                            'refund' => 'Refund',
                            'penalty' => 'Penalty',
                            'other' => 'Other',
                        ])
                        ->required()
                        ->default('correction'),
                    Forms\Components\Textarea::make('reason')->required()->maxLength(500),
                    Forms\Components\Textarea::make('internal_note')->maxLength(2000),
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
                        $data['category'],
                        'PARTNER-ADJUST-'.strtoupper(Str::random(12)),
                    );
                    Notification::make()->title('Partner balance updated')->success()->send();
                }),
            Actions\Action::make('record_office_payout')
                ->label('Record office/manual payout')
                ->icon('heroicon-o-receipt-percent')
                ->color('warning')
                ->visible(fn (): bool => PartnerResource::canManagePartnerFinance())
                ->form([
                    Forms\Components\TextInput::make('gross_amount')
                        ->label('Gross amount deducted from balance (UGX)')
                        ->integer()
                        ->minValue(1)
                        ->required()
                        ->helperText('The configured partner withdrawal fee is included in this deduction.'),
                    Forms\Components\TextInput::make('net_amount')
                        ->label('Net amount handed to partner (UGX)')
                        ->integer()
                        ->minValue(1)
                        ->required(),
                    Forms\Components\TextInput::make('recipient')
                        ->label('Recipient / mobile number')
                        ->required(),
                    Forms\Components\Select::make('payment_method')
                        ->label('Payment method')
                        ->options([
                            'mobile_money' => 'Mobile Money',
                            'bank' => 'Bank transfer',
                            'cash' => 'Cash at office',
                        ])
                        ->required()
                        ->default('cash'),
                    Forms\Components\TextInput::make('reference')
                        ->label('Receipt / payment reference')
                        ->required()
                        ->maxLength(255),
                    Forms\Components\DateTimePicker::make('paid_at')
                        ->label('Paid at')
                        ->required()
                        ->default(now()),
                    Forms\Components\Textarea::make('notes')
                        ->label('Payment notes')
                        ->required()
                        ->maxLength(2000),
                ])
                ->requiresConfirmation()
                ->modalHeading('Record a manual partner payout')
                ->modalDescription('This deducts the gross amount from the partner balance and records the office/mobile-money payment in the audit ledger.')
                ->action(function (array $data): void {
                    $gross = MoneyService::toMinor((string) $data['gross_amount']);
                    $net = MoneyService::toMinor((string) $data['net_amount']);
                    $calculation = app(WithdrawalPolicyService::class)->calculate($gross, 'partner');
                    if ($net !== (int) $calculation['net_amount_minor']) {
                        throw ValidationException::withMessages([
                            'net_amount' => ['For the configured fee, the net payment should be UGX '.number_format((int) $calculation['net_amount_minor']).'.'],
                        ]);
                    }

                    $reference = trim((string) $data['reference']);
                    $entry = app(PartnerWalletService::class)->adjust(
                        $this->record,
                        -$gross,
                        'Manual partner payout: '.$reference,
                        $data['notes'],
                        auth()->user(),
                        'manual_payment',
                        $reference,
                    );
                    app(CreatorAuditService::class)->record(
                        'partner.manual_payout_recorded',
                        auth()->user(),
                        $this->record->user,
                        $entry,
                        [],
                        [
                            'gross_amount_minor' => $gross,
                            'fee_amount_minor' => (int) $calculation['fee_amount_minor'],
                            'net_amount_minor' => $net,
                            'recipient' => $data['recipient'],
                            'payment_method' => $data['payment_method'],
                            'reference' => $reference,
                            'paid_at' => (string) $data['paid_at'],
                            'notes' => $data['notes'],
                        ],
                    );
                    Notification::make()->title('Manual partner payout recorded')->body('UGX '.number_format($net).' paid; UGX '.number_format((int) $calculation['fee_amount_minor']).' fee retained.')->success()->send();
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['slug'] = Str::slug($data['slug'] ?? $this->record->slug);
        $data['referral_code'] = strtoupper(trim((string) $data['referral_code']));

        return $data;
    }
}
