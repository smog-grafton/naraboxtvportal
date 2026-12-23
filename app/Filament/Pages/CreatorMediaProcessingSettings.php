<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\AuthorizesPageAccess;
use App\Models\FinancialSetting;
use App\Services\CreatorMediaProcessingPolicy;
use App\Services\CreatorProgramService;
use App\Services\Media\TelegramProcessingProfile;
use Filament\Forms;
use Filament\Forms\Components\Section;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class CreatorMediaProcessingSettings extends Page implements Forms\Contracts\HasForms
{
    use AuthorizesPageAccess;
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-film';

    protected static ?string $navigationLabel = 'Media Processing';

    protected static ?string $title = 'Creator Media Processing';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 20;

    protected static string $view = 'filament.pages.creator-media-processing-settings';

    public ?array $data = [];

    public function mount(CreatorMediaProcessingPolicy $policy): void
    {
        $this->form->fill($policy->settings());
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Creator Program profile')
                    ->description('This policy is enforced by Laravel and Teletyde. A creator cannot raise quality, preserve a massive original, or turn on expensive renditions from the browser.')
                    ->schema([
                        Forms\Components\Select::make('default_telescope_profile')
                            ->label('Default Telescope profile')
                            ->options([
                                '720p_balanced' => TelegramProcessingProfile::MODES['720p_balanced'],
                                '720p_compact' => TelegramProcessingProfile::MODES['720p_compact'],
                                '720p_extra_compact' => TelegramProcessingProfile::MODES['720p_extra_compact'],
                                '1080p_balanced' => TelegramProcessingProfile::MODES['1080p_balanced'],
                                'keep_original' => TelegramProcessingProfile::MODES['keep_original'],
                            ])
                            ->default(CreatorMediaProcessingPolicy::DEFAULT_PROFILE)
                            ->required()
                            ->native(false)
                            ->helperText('Standard default: 720p Compact. 1080p and original-quality profiles are only honored when their matching safeguards below are enabled.'),
                        Forms\Components\Select::make('maximum_resolution')
                            ->label('Maximum creator resolution')
                            ->options([480 => '480p', 720 => '720p — standard default', 1080 => '1080p'])
                            ->default(720)
                            ->required()
                            ->native(false),
                        Forms\Components\TextInput::make('default_rf')
                            ->label('Compact quality (RF)')
                            ->numeric()
                            ->minValue(18)
                            ->maxValue(30)
                            ->default(26)
                            ->required()
                            ->helperText('Higher RF makes a smaller file. 26 is the compact standard default.'),
                        Forms\Components\Select::make('maximum_frame_rate')
                            ->label('Frame-rate ceiling')
                            ->options([24 => '24 fps', 25 => '25 fps', 30 => '30 fps — standard default'])
                            ->default(30)
                            ->required()
                            ->native(false),
                        Forms\Components\Select::make('encoder_preset')
                            ->label('Teletyde encoder speed')
                            ->options([
                                'veryfast' => 'Very fast — standard default',
                                'faster' => 'Faster',
                                'fast' => 'Fast — lower throughput',
                            ])
                            ->default('veryfast')
                            ->required()
                            ->native(false),
                        Forms\Components\Toggle::make('fast_start')
                            ->label('Optimize MP4 for progressive playback')
                            ->default(true),
                        Forms\Components\Toggle::make('allow_1080p')
                            ->label('Allow 1080p creator processing')
                            ->default(false)
                            ->helperText('Enabling this permits the eligible 1080p profile and ceiling.'),
                        Forms\Components\Toggle::make('allow_hls')
                            ->label('Allow HLS creator delivery')
                            ->default(false)
                            ->helperText('Enable only after the Teletyde HLS delivery worker is deployed and verified.'),
                        Forms\Components\Toggle::make('allow_original_quality_ingest')
                            ->label('Allow original-quality ingest')
                            ->default(false)
                            ->helperText('Keep off for free creators. It allows a deliberately unoptimized source only when selected as the admin default.'),
                    ])->columns(2),
                Section::make('Capacity and storage protection')
                    ->description('These checks run before a creator job is sent to Teletyde. Teletyde re-checks the source-size ceiling after it reads Telegram metadata, before downloading bytes.')
                    ->schema([
                        Forms\Components\TextInput::make('maximum_source_bytes')
                            ->label('Maximum original source size')
                            ->numeric()
                            ->minValue(100 * 1024 * 1024)
                            ->maxValue(100 * 1024 * 1024 * 1024)
                            ->suffix('bytes')
                            ->default(CreatorMediaProcessingPolicy::defaults()['maximum_source_bytes'])
                            ->required()
                            ->helperText('20 GiB is the standard default. This applies before Teletyde downloads a Telegram file.'),
                        Forms\Components\TextInput::make('maximum_active_jobs_per_creator')
                            ->label('Maximum active jobs per creator')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(10)
                            ->default(1)
                            ->required(),
                        Forms\Components\TextInput::make('daily_submission_limit')
                            ->label('Daily Telescope submissions per creator')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(100)
                            ->default(5)
                            ->required(),
                        Forms\Components\TextInput::make('default_storage_target')
                            ->label('Default storage destination')
                            ->default('auto')
                            ->required()
                            ->helperText('Use auto unless operations has assigned a specific writable storage target.'),
                    ])->columns(2),
            ])
            ->statePath('data');
    }

    public function save(CreatorMediaProcessingPolicy $policy, CreatorProgramService $programs): void
    {
        $state = (array) $this->form->getState();
        $settings = FinancialSetting::current() ?? new FinancialSetting;
        $settings->creator_upload_settings = $policy->normalizeSettings($state);
        $settings->save();

        $profileSlug = match ((string) ($state['default_telescope_profile'] ?? CreatorMediaProcessingPolicy::DEFAULT_PROFILE)) {
            '1080p_balanced' => '1080-optimized',
            '720p_compact' => '720-compact',
            default => '720-compact',
        };
        $programs->updateSettings([
            'default_creator_profile' => $profileSlug,
            'maximum_creator_resolution' => (int) ($state['maximum_resolution'] ?? 720),
            'creator_fast_start' => (bool) ($state['fast_start'] ?? true),
            'creator_hls_availability' => (bool) ($state['allow_hls'] ?? false),
            'creator_1080p_availability' => (bool) ($state['allow_1080p'] ?? false),
            'maximum_source_size_bytes' => (int) ($state['maximum_source_bytes'] ?? CreatorMediaProcessingPolicy::defaults()['maximum_source_bytes']),
            'concurrent_jobs_per_creator' => (int) ($state['maximum_active_jobs_per_creator'] ?? 1),
        ]);

        $this->form->fill($policy->settings());
        Notification::make()
            ->success()
            ->title('Creator media processing settings saved')
            ->body('New Creator Program Telescope submissions now use this policy. Existing jobs keep their submitted settings.')
            ->send();
    }
}
