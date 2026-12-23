<?php

namespace App\Filament\Resources\PartnerResource\RelationManagers;

use App\Filament\Resources\PartnerResource;
use App\Models\CreatorPayoutMethod;
use App\Services\CreatorAuditService;
use App\Services\IoTeCService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class PayoutMethodsRelationManager extends RelationManager
{
    protected static string $relationship = 'payoutMethods';

    protected static ?string $title = 'Partner payout methods';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return PartnerResource::canManagePartnerFinance();
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('method_type')->label('Type')->badge(),
                Tables\Columns\TextColumn::make('provider')->label('Provider')->badge()->placeholder('—'),
                Tables\Columns\TextColumn::make('destination')
                    ->label('Saved destination')
                    ->getStateUsing(function (CreatorPayoutMethod $record): string {
                        if ($record->method_type === 'mobile_money') {
                            return $record->destination('phone_number') ?: '—';
                        }

                        $account = $record->destination('account_number');

                        return $account
                            ? (($record->bank_name ?: 'Bank').' · '.$account)
                            : '—';
                    })
                    ->copyable()
                    ->copyMessage('Payout destination copied'),
                Tables\Columns\TextColumn::make('account_name')
                    ->label('Recipient name')
                    ->getStateUsing(fn (CreatorPayoutMethod $record): ?string => $record->destination('account_name'))
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('verification_status')
                    ->label('Verification')
                    ->badge()
                    ->color(fn (?string $state): string => $state === 'verified' ? 'success' : ($state === 'rejected' ? 'danger' : 'warning')),
                Tables\Columns\IconColumn::make('is_default')->label('Preferred')->boolean(),
                Tables\Columns\TextColumn::make('withdrawal_hold_until')->label('Hold until')->dateTime()->placeholder('No hold'),
            ])
            ->actions([
                Tables\Actions\Action::make('edit_details')
                    ->label('Edit details')
                    ->icon('heroicon-o-pencil-square')
                    ->form(fn (CreatorPayoutMethod $record): array => self::detailsForm($record))
                    ->action(function (CreatorPayoutMethod $record, array $data): void {
                        self::saveDetails($record, $data);
                        Notification::make()->title('Partner payout method updated')->success()->send();
                    }),
                Tables\Actions\Action::make('verify')
                    ->label('Verify')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (CreatorPayoutMethod $record): bool => ! $record->is_verified)
                    ->requiresConfirmation()
                    ->action(function (CreatorPayoutMethod $record): void {
                        $record->update([
                            'is_verified' => true,
                            'verification_status' => 'verified',
                            'verified_by' => auth()->id(),
                            'verified_at' => now(),
                            'withdrawal_hold_until' => null,
                        ]);
                        app(CreatorAuditService::class)->record('partner.payout_method_verified', auth()->user(), $record->user, $record);
                        Notification::make()->title('Partner payout method verified')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (CreatorPayoutMethod $record): bool => $record->verification_status === 'pending')
                    ->requiresConfirmation()
                    ->action(function (CreatorPayoutMethod $record): void {
                        $record->update(['is_verified' => false, 'verification_status' => 'rejected']);
                        app(CreatorAuditService::class)->record('partner.payout_method_rejected', auth()->user(), $record->user, $record);
                        Notification::make()->title('Partner payout method rejected')->warning()->send();
                    }),
            ])
            ->headerActions([])
            ->defaultSort('created_at', 'desc');
    }

    /** @return array<int, Forms\Components\Component> */
    private static function detailsForm(CreatorPayoutMethod $record): array
    {
        return [
            Forms\Components\Select::make('method_type')
                ->label('Method type')
                ->options(['mobile_money' => 'Mobile Money', 'bank' => 'Bank transfer'])
                ->default($record->method_type)
                ->disabled(),
            Forms\Components\TextInput::make('provider')
                ->label('Provider')
                ->default($record->provider)
                ->visible(fn (Forms\Get $get): bool => $get('method_type') === 'mobile_money'),
            Forms\Components\TextInput::make('phone_number')
                ->label('Mobile-money number')
                ->default($record->method_type === 'mobile_money' ? $record->destination('phone_number') : null)
                ->required(fn (Forms\Get $get): bool => $get('method_type') === 'mobile_money')
                ->visible(fn (Forms\Get $get): bool => $get('method_type') === 'mobile_money'),
            Forms\Components\TextInput::make('account_name')
                ->label('Account name')
                ->default($record->destination('account_name'))
                ->required(fn (Forms\Get $get): bool => $get('method_type') === 'bank')
                ->visible(fn (Forms\Get $get): bool => $get('method_type') === 'bank'),
            Forms\Components\TextInput::make('account_number')
                ->label('Account number')
                ->default($record->method_type === 'bank' ? $record->destination('account_number') : null)
                ->required(fn (Forms\Get $get): bool => $get('method_type') === 'bank')
                ->visible(fn (Forms\Get $get): bool => $get('method_type') === 'bank'),
            Forms\Components\TextInput::make('bank_name')
                ->label('Bank name')
                ->default($record->bank_name)
                ->visible(fn (Forms\Get $get): bool => $get('method_type') === 'bank'),
            Forms\Components\TextInput::make('bank_code')
                ->label('Bank code')
                ->default($record->bank_code)
                ->visible(fn (Forms\Get $get): bool => $get('method_type') === 'bank'),
            Forms\Components\Toggle::make('is_default')
                ->label('Use as preferred payout method')
                ->default($record->is_default),
        ];
    }

    private static function saveDetails(CreatorPayoutMethod $record, array $data): void
    {
        $protected = $record->protected_details ?? [];
        if ($record->method_type === 'mobile_money') {
            $phone = IoTeCService::normalizePhone((string) ($data['phone_number'] ?? ''));
            if (! IoTeCService::validatePhone($phone)) {
                throw ValidationException::withMessages(['phone_number' => ['Enter a valid Uganda mobile-money number.']]);
            }
            $protected['phone_number'] = $phone;
            $record->provider = strtoupper(trim((string) ($data['provider'] ?? $record->provider)));
        } else {
            $protected['account_name'] = trim((string) ($data['account_name'] ?? ''));
            $protected['account_number'] = trim((string) ($data['account_number'] ?? ''));
            $record->bank_name = trim((string) ($data['bank_name'] ?? '')) ?: null;
            $record->bank_code = trim((string) ($data['bank_code'] ?? '')) ?: null;
        }

        if (! empty($data['is_default'])) {
            CreatorPayoutMethod::forUser($record->user_id)->where('id', '!=', $record->id)->update(['is_default' => false]);
        }

        $record->protected_details = $protected;
        $record->details_fingerprint = hash_hmac('sha256', json_encode($protected), (string) config('app.key'));
        $record->is_default = (bool) ($data['is_default'] ?? false);
        $record->is_verified = false;
        $record->verification_status = 'pending';
        $record->verified_by = null;
        $record->verified_at = null;
        $record->changed_at = now();
        $record->withdrawal_hold_until = now()->addHours((int) config('creator.payout_change_hold_hours', 48));
        $record->save();

        app(CreatorAuditService::class)->record('partner.payout_method_edited', auth()->user(), $record->user, $record, [], [
            'method_type' => $record->method_type,
            'provider' => $record->provider,
            'destination' => $record->method_type === 'mobile_money' ? IoTeCService::maskPhone((string) $protected['phone_number']) : 'bank account ending '.substr((string) $protected['account_number'], -4),
        ]);
    }
}
