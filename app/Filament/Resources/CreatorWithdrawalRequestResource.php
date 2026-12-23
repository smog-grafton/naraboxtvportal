<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorWithdrawalRequestResource\Pages;
use App\Models\CreatorWithdrawalRequest;
use App\Services\WithdrawalService;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CreatorWithdrawalRequestResource extends Resource
{
    protected static ?string $model = CreatorWithdrawalRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-trending-up';

    protected static ?string $navigationLabel = 'Creator Withdrawals';

    protected static ?string $modelLabel = 'Withdrawal Request';

    protected static ?string $pluralModelLabel = 'Creator Withdrawals';

    protected static ?string $navigationGroup = 'Creator Finance';

    protected static ?int $navigationSort = 3;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('beneficiary_type', 'creator');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label('Beneficiary')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('beneficiary_type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ucfirst($state ?: 'creator'))
                    ->color(fn (?string $state): string => $state === 'partner' ? 'success' : 'gray')
                    ->sortable(),
                Tables\Columns\TextColumn::make('amount')
                    ->label('Requested')
                    ->money('UGX')
                    ->sortable(),
                Tables\Columns\TextColumn::make('fee_rate_bps')
                    ->label('Fee')
                    ->formatStateUsing(fn ($state, $record) => number_format(((int) ($state ?? 0)) / 100, 2).'% / UGX '.number_format((int) ($record->fee_amount_minor ?? 0))),
                Tables\Columns\TextColumn::make('net_amount_minor')
                    ->label('Net payout')
                    ->money('UGX', divideBy: 1),
                Tables\Columns\TextColumn::make('method_display')
                    ->label('Method')
                    ->getStateUsing(fn ($record) => $record->payoutMethod
                        ? ($record->payoutMethod->method_type === 'mobile_money'
                            ? ($record->payoutMethod->masked_phone ?? 'Mobile Money')
                            : (($record->payoutMethod->bank_name ?? '').' '.($record->payoutMethod->masked_account ?? '')))
                        : '—'),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'pending' => 'warning',
                        'under_review' => 'info',
                        'approved' => 'primary',
                        'processing' => 'gray',
                        'paid' => 'success',
                        'failed', 'rejected' => 'danger',
                        'cancelled' => 'gray',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state)))
                    ->sortable(),
                Tables\Columns\TextColumn::make('reference')
                    ->searchable(),
                Tables\Columns\TextColumn::make('external_id')->label('External ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('gateway_reference')->label('ioTec transaction')->copyable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('requested_at')
                    ->label('Requested')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'under_review' => 'Under Review',
                        'approved' => 'Approved',
                        'processing' => 'Processing',
                        'paid' => 'Paid',
                        'failed' => 'Failed',
                        'rejected' => 'Rejected',
                        'cancelled' => 'Cancelled',
                    ]),
                Tables\Filters\SelectFilter::make('beneficiary_type')
                    ->options([
                        'creator' => 'Creator',
                    ]),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label('Approve & Pay')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (CreatorWithdrawalRequest $record) => in_array(
                        $record->status,
                        [CreatorWithdrawalRequest::STATUS_PENDING, CreatorWithdrawalRequest::STATUS_UNDER_REVIEW]
                    ))
                    ->action(function (CreatorWithdrawalRequest $record): void {
                        app(WithdrawalService::class)->approveAndPay($record, auth()->user());
                        Notification::make()->title('Withdrawal approved; payout processing started.')->success()->send();
                    }),
                Tables\Actions\Action::make('process')
                    ->label('Process')
                    ->icon('heroicon-o-play')
                    ->color('primary')
                    ->visible(fn (CreatorWithdrawalRequest $record) => $record->status === CreatorWithdrawalRequest::STATUS_APPROVED)
                    ->action(function (CreatorWithdrawalRequest $record): void {
                        try {
                            app(WithdrawalService::class)->process($record);
                            Notification::make()->title('Withdrawal processed.')->success()->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('Processing failed: '.$e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Tables\Actions\Action::make('reconcile')
                    ->label('Check provider')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (CreatorWithdrawalRequest $record) => $record->status === CreatorWithdrawalRequest::STATUS_PROCESSING
                        && $record->gateway_used === 'iotec')
                    ->action(function (CreatorWithdrawalRequest $record): void {
                        app(WithdrawalService::class)->reconcile($record);
                        Notification::make()->title('Provider status refreshed')->success()->send();
                    }),
                Tables\Actions\Action::make('confirm_manual_paid')
                    ->label('Confirm manual payment')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (CreatorWithdrawalRequest $record) => $record->status === CreatorWithdrawalRequest::STATUS_PROCESSING
                        && $record->gateway_used === 'manual')
                    ->form([
                        \Filament\Forms\Components\TextInput::make('amount')
                            ->label('Net amount paid (UGX)')
                            ->integer()->required()
                            ->default(fn (CreatorWithdrawalRequest $record) => $record->netAmountMinor()),
                        \Filament\Forms\Components\TextInput::make('recipient')->label('Recipient / number')->required(),
                        \Filament\Forms\Components\Select::make('payment_method')->options([
                            'mobile_money' => 'Mobile Money',
                            'bank' => 'Bank',
                            'cash' => 'Cash',
                        ])->required()->default('mobile_money'),
                        \Filament\Forms\Components\TextInput::make('external_reference')
                            ->required()
                            ->maxLength(255),
                        \Filament\Forms\Components\DateTimePicker::make('paid_at')->required()->default(now()),
                        \Filament\Forms\Components\Textarea::make('notes')->required(),
                        \Filament\Forms\Components\FileUpload::make('payment_evidence')
                            ->label('Private payment evidence')
                            ->helperText('Upload the provider receipt or bank confirmation. It remains outside the public disk.')
                            ->disk('private')
                            ->directory('creator-payout-evidence')
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])
                            ->maxSize(10240)
                            ->required(false),
                    ])
                    ->requiresConfirmation()
                    ->action(function (CreatorWithdrawalRequest $record, array $data): void {
                        app(WithdrawalService::class)->markManualPaid($record, $data, auth()->user());
                        if (! empty($data['payment_evidence'])) {
                            $record->refresh()->update(['meta' => array_merge($record->meta ?? [], [
                                'manual_payment_evidence' => $data['payment_evidence'],
                            ])]);
                        }
                        Notification::make()->title('Manual payout confirmed')->success()->send();
                    }),
                Tables\Actions\Action::make('mark_manual_paid')
                    ->label('Mark manually paid')
                    ->icon('heroicon-o-banknotes')
                    ->color('warning')
                    ->visible(fn (CreatorWithdrawalRequest $record) => in_array($record->status, [
                        CreatorWithdrawalRequest::STATUS_PENDING,
                        CreatorWithdrawalRequest::STATUS_UNDER_REVIEW,
                        CreatorWithdrawalRequest::STATUS_APPROVED,
                    ], true))
                    ->form([
                        \Filament\Forms\Components\TextInput::make('amount')
                            ->label('Net amount paid (UGX)')
                            ->integer()->required()
                            ->default(fn (CreatorWithdrawalRequest $record) => $record->netAmountMinor()),
                        \Filament\Forms\Components\TextInput::make('recipient')->label('Recipient / number')->required(),
                        \Filament\Forms\Components\Select::make('payment_method')->options([
                            'mobile_money' => 'Mobile Money',
                            'bank' => 'Bank',
                            'cash' => 'Cash',
                        ])->required()->default('mobile_money'),
                        \Filament\Forms\Components\TextInput::make('external_reference')->label('Manual payment reference')->required(),
                        \Filament\Forms\Components\DateTimePicker::make('paid_at')->required()->default(now()),
                        \Filament\Forms\Components\Textarea::make('notes')->required(),
                    ])
                    ->requiresConfirmation()
                    ->action(function (CreatorWithdrawalRequest $record, array $data): void {
                        app(WithdrawalService::class)->markManualPaid($record, $data, auth()->user());
                        Notification::make()->title('Manual payout recorded and settled.')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->form([
                        \Filament\Forms\Components\Textarea::make('admin_notes')
                            ->label('Rejection reason')
                            ->required(),
                    ])
                    ->visible(fn (CreatorWithdrawalRequest $record) => in_array(
                        $record->status,
                        [CreatorWithdrawalRequest::STATUS_PENDING, CreatorWithdrawalRequest::STATUS_UNDER_REVIEW, CreatorWithdrawalRequest::STATUS_APPROVED]
                    ))
                    ->action(function (CreatorWithdrawalRequest $record, array $data): void {
                        app(WithdrawalService::class)->reject($record, $data['admin_notes']);
                        Notification::make()->title('Withdrawal rejected.')->success()->send();
                    }),
                Tables\Actions\ViewAction::make()
                    ->url(fn (CreatorWithdrawalRequest $record) => Pages\ViewCreatorWithdrawal::getUrl(['record' => $record])),
            ])
            ->bulkActions([])
            ->defaultSort('requested_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorWithdrawalRequests::route('/'),
            'view' => Pages\ViewCreatorWithdrawal::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
