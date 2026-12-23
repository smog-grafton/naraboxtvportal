<?php

namespace App\Filament\Resources\PartnerResource\RelationManagers;

use App\Filament\Resources\PartnerResource;
use App\Models\CreatorWithdrawalRequest;
use App\Services\IoTeCService;
use App\Services\WithdrawalService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class WithdrawalsRelationManager extends RelationManager
{
    protected static string $relationship = 'withdrawals';

    protected static ?string $title = 'Partner withdrawal requests';

    protected static ?string $recordTitleAttribute = 'reference';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('reference')
                    ->label('Request')
                    ->searchable()
                    ->copyable(),
                Tables\Columns\TextColumn::make('amount_minor')
                    ->label('Gross requested')
                    ->money('UGX', divideBy: 1)
                    ->sortable(),
                Tables\Columns\TextColumn::make('fee_amount_minor')
                    ->label('Fee')
                    ->money('UGX', divideBy: 1),
                Tables\Columns\TextColumn::make('net_amount_minor')
                    ->label('Net to partner')
                    ->money('UGX', divideBy: 1),
                Tables\Columns\TextColumn::make('payout_target')
                    ->label('Payout destination')
                    ->getStateUsing(function (CreatorWithdrawalRequest $record): string {
                        $snapshot = $record->payout_snapshot ?? [];
                        if (! empty($snapshot['phone_number'])) {
                            return ($snapshot['provider'] ?? 'Mobile Money').' · '.IoTeCService::maskPhone((string) $snapshot['phone_number']);
                        }
                        if (! empty($snapshot['account_number'])) {
                            return ($snapshot['bank_name'] ?? 'Bank').' · •••• '.substr((string) $snapshot['account_number'], -4);
                        }

                        return 'Manual / not specified';
                    }),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ucfirst(str_replace('_', ' ', $state ?: 'unknown')))
                    ->color(fn (?string $state): string => match ($state) {
                        'pending', 'under_review' => 'warning',
                        'approved' => 'primary',
                        'processing' => 'info',
                        'paid' => 'success',
                        'failed', 'rejected' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                Tables\Columns\TextColumn::make('requested_at')
                    ->label('Requested')
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('provider_status')
                    ->label('Provider status')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    CreatorWithdrawalRequest::STATUS_PENDING => 'Pending',
                    CreatorWithdrawalRequest::STATUS_UNDER_REVIEW => 'Under review',
                    CreatorWithdrawalRequest::STATUS_APPROVED => 'Approved',
                    CreatorWithdrawalRequest::STATUS_PROCESSING => 'Processing',
                    CreatorWithdrawalRequest::STATUS_PAID => 'Paid',
                    CreatorWithdrawalRequest::STATUS_FAILED => 'Failed',
                    CreatorWithdrawalRequest::STATUS_REJECTED => 'Rejected',
                ]),
            ])
            ->headerActions([])
            ->actions([
                Tables\Actions\Action::make('approve_and_pay')
                    ->label('Approve & pay')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Approve this partner withdrawal?')
                    ->modalDescription('The reserved gross balance will be paid through ioTec when automatic payout is enabled, or routed to manual payout review.')
                    ->visible(fn (CreatorWithdrawalRequest $record): bool => in_array($record->status, [
                        CreatorWithdrawalRequest::STATUS_PENDING,
                        CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
                    ], true))
                    ->action(function (CreatorWithdrawalRequest $record): void {
                        app(WithdrawalService::class)->approveAndPay($record, auth()->user());
                        Notification::make()->title('Partner withdrawal approved and routed')->success()->send();
                    }),
                Tables\Actions\Action::make('mark_manual_paid')
                    ->label('Record manual payment')
                    ->icon('heroicon-o-banknotes')
                    ->color('warning')
                    ->visible(fn (CreatorWithdrawalRequest $record): bool => in_array($record->status, [
                        CreatorWithdrawalRequest::STATUS_PENDING,
                        CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
                        CreatorWithdrawalRequest::STATUS_APPROVED,
                        CreatorWithdrawalRequest::STATUS_PROCESSING,
                    ], true))
                    ->form(self::manualPaymentForm())
                    ->requiresConfirmation()
                    ->modalHeading('Record partner payment made outside ioTec')
                    ->modalDescription('Enter the actual payment evidence. The request will be settled and the reserved balance will be moved to paid.')
                    ->action(function (CreatorWithdrawalRequest $record, array $data): void {
                        app(WithdrawalService::class)->markManualPaid($record, $data, auth()->user());
                        Notification::make()->title('Manual partner payment recorded')->success()->send();
                    }),
                Tables\Actions\Action::make('reconcile')
                    ->label('Check ioTec')
                    ->icon('heroicon-o-arrow-path')
                    ->color('info')
                    ->visible(fn (CreatorWithdrawalRequest $record): bool => $record->status === CreatorWithdrawalRequest::STATUS_PROCESSING
                        && $record->gateway_used === 'iotec')
                    ->action(function (CreatorWithdrawalRequest $record): void {
                        app(WithdrawalService::class)->reconcile($record);
                        Notification::make()->title('ioTec status refreshed')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (CreatorWithdrawalRequest $record): bool => in_array($record->status, [
                        CreatorWithdrawalRequest::STATUS_PENDING,
                        CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
                        CreatorWithdrawalRequest::STATUS_APPROVED,
                    ], true))
                    ->form([
                        Forms\Components\Textarea::make('admin_notes')
                            ->label('Reason')
                            ->required()
                            ->maxLength(2000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (CreatorWithdrawalRequest $record, array $data): void {
                        app(WithdrawalService::class)->reject($record, $data['admin_notes']);
                        Notification::make()->title('Partner withdrawal rejected')->success()->send();
                    }),
            ])
            ->defaultSort('requested_at', 'desc');
    }

    /** @return array<int, Forms\Components\Component> */
    private static function manualPaymentForm(): array
    {
        return [
            Forms\Components\TextInput::make('amount')
                ->label('Net amount actually paid (UGX)')
                ->integer()
                ->required()
                ->default(fn (CreatorWithdrawalRequest $record): int => $record->netAmountMinor())
                ->helperText('This must equal the net payout shown in the request.'),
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
            Forms\Components\TextInput::make('external_reference')
                ->label('Receipt / external reference')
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
        ];
    }
}
