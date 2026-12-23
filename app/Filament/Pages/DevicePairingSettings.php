<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\AuthorizesPageAccess;
use App\Services\DeviceSettings;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class DevicePairingSettings extends Page implements Forms\Contracts\HasForms
{
    use AuthorizesPageAccess;
    use Forms\Concerns\InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?string $navigationGroup = 'Settings';

    protected static ?string $title = 'Devices & Pairing';

    protected static string $view = 'filament.pages.device-pairing-settings';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(app(DeviceSettings::class)->all());
    }

    public function form(Form $form): Form
    {
        return $form->statePath('data')->schema([
            Forms\Components\Section::make('Pairing and discovery')->schema([
                Forms\Components\Toggle::make('pairing_enabled')->label('Enable device pairing'),
                Forms\Components\Toggle::make('scanner_enabled')->label('Enable in-app QR scanner'),
                Forms\Components\Toggle::make('web_pairing_enabled')->label('Enable web pairing'),
                Forms\Components\Toggle::make('manual_codes_enabled')->label('Show manual code entry'),
                Forms\Components\Toggle::make('show_onboarding')->label('Show pairing onboarding'),
                Forms\Components\Toggle::make('device_management_enabled')->label('Show device management'),
                Forms\Components\TextInput::make('pairing_expiry_minutes')->numeric()->integer()->minValue(1)->maxValue(30)->required(),
            ])->columns(2)->description('Approval always requires an explicit confirmation. Existing six-character TV codes remain valid until they expire.'),
            Forms\Components\Section::make('Limits and rollout')->schema([
                Forms\Components\Toggle::make('enforce_device_limits')->label('Enforce new-device limits'),
                Forms\Components\Toggle::make('enforce_stream_limits')->label('Enforce simultaneous stream limits'),
                Forms\Components\Toggle::make('sharing_enabled')->label('Enable subscription sharing'),
                Forms\Components\TextInput::make('default_free_account_device_limit')->numeric()->integer()->minValue(1)->maxValue(100)->required(),
                Forms\Components\TextInput::make('default_free_account_stream_limit')->numeric()->integer()->minValue(1)->maxValue(100)->required(),
                Forms\Components\TextInput::make('stream_ttl_seconds')->label('Inactive stream expiry (seconds)')->numeric()->integer()->minValue(60)->maxValue(600)->required(),
            ])->columns(2)->description('Start with enforcement off. Existing sessions stay signed in after a plan downgrade. Plan limits are edited under Subscription Plans; blank means unlimited. Sharing grants only the subscription, never rentals or purchases. Deploy heartbeat-capable apps before enforcing stream limits.'),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        app(DeviceSettings::class)->save($this->form->getState(), auth()->id());
        Notification::make()->title('Device settings saved')->success()->send();
    }
}
