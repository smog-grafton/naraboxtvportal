<?php

namespace App\Filament\Resources\CreatorWalletResource\Pages;

use App\Filament\Resources\CreatorWalletResource;
use App\Services\CreatorEarningsService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewCreatorWallet extends ViewRecord
{
    protected static string $resource = CreatorWalletResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('release_pending_earnings')
                ->label('Approve & release pending earnings')
                ->icon('heroicon-o-arrow-up-circle')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Release pending creator earnings now?')
                ->modalDescription('This overrides the normal hold period for eligible pending creator earnings and moves them into Available to withdraw.')
                ->action(function (): void {
                    $result = app(CreatorEarningsService::class)->releasePendingForUser($this->record->user, auth()->user());
                    Notification::make()
                        ->title('Pending creator earnings released')
                        ->body($result['count'].' earning(s) moved to available: UGX '.number_format($result['amount_minor']))
                        ->success()
                        ->send();
                }),
        ];
    }
}
