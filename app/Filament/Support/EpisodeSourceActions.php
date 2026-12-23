<?php

namespace App\Filament\Support;

use App\Models\Episode;
use App\Models\Season;
use App\Models\VideoSource;
use App\Services\ContentCreation\SourceDefaults;
use App\Services\ContentCreation\VideoSourceProvisioner;
use Closure;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Tables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fast episode source creation. Links are bound only to an explicitly
 * identified episode (the row itself, or an episode chosen from the season);
 * nothing is inferred from captions. Defaults come from the show's stored
 * source-defaults snapshot (episode → season → show), never from a template
 * change made later.
 */
final class EpisodeSourceActions
{
    /**
     * Link + provider settings fields.
     *
     * @param  Closure(Get, ?Model): ?Model  $owner  resolves the (possibly unsaved) episode for validation
     * @return array<int, Forms\Components\Component>
     */
    public static function fields(Closure $owner, bool $required, string $prefix = ''): array
    {
        $names = [
            'type' => $prefix.'type',
            'quality' => $prefix.'quality',
            'format' => $prefix.'format',
            'storage_target' => $prefix.'storage_target',
            'processing_mode' => $prefix.'processing_mode',
        ];

        return [
            Forms\Components\TextInput::make($prefix.'link')
                ->label(fn (Get $get): string => match ($get($names['type'])) {
                    'telescope_remote_url' => 'Remote video URL',
                    'url' => 'Playable video URL',
                    default => 'Telegram message link',
                }.($required ? '' : ' (optional)'))
                ->placeholder(fn (Get $get): string => $get($names['type']) === 'telescope' ? 'https://t.me/c/1234567890/45' : 'https://…')
                ->required($required)
                ->maxLength(2048)
                ->rules([
                    fn (Get $get, ?Model $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record, $owner, $names, $prefix): void {
                        if (blank($value)) {
                            return;
                        }
                        $episode = $owner($get, $record);
                        if (! $episode instanceof Episode) {
                            $fail('Choose the episode this link belongs to.');

                            return;
                        }
                        try {
                            app(VideoSourceProvisioner::class)->validate($episode, self::input($get, $names, $prefix));
                        } catch (ValidationException $exception) {
                            $fail((string) collect($exception->errors())->flatten()->first());
                        }
                    },
                ]),
            Forms\Components\Section::make('Source settings')
                ->schema(SourceSettingsFields::make($names, $prefix.'link'))
                ->columns(3)
                ->collapsible()
                ->collapsed()
                ->compact(),
            Forms\Components\Hidden::make($prefix.'submission_key'),
        ];
    }

    /** @return array<string, mixed> form state for a new source on this owner */
    public static function defaults(?Model $owner, string $prefix = ''): array
    {
        $defaults = app(SourceDefaults::class)->forOwner($owner);

        return [
            $prefix.'link' => null,
            $prefix.'type' => $defaults['type'],
            $prefix.'quality' => $defaults['quality'],
            $prefix.'format' => $defaults['format'],
            $prefix.'storage_target' => $defaults['storage_target'],
            $prefix.'processing_mode' => $defaults['processing_mode'],
            $prefix.'submission_key' => (string) Str::uuid(),
        ];
    }

    /** Row action on an episode: add one link-based source to that episode. */
    public static function forEpisode(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('addVideoSource')
            ->label('Add video source')
            ->icon('heroicon-o-link')
            ->color('success')
            ->visible(fn (Episode $record): bool => (bool) auth()->user()?->can('update', $record))
            ->modalHeading(fn (Episode $record): string => 'Add video source — E'.$record->number.' '.$record->title)
            ->fillForm(fn (Episode $record): array => self::defaults($record))
            ->form(fn (): array => self::fields(fn (Get $get, ?Model $record) => $record, required: true))
            ->action(function (array $data, Episode $record): void {
                self::reserve($record, $data, 'episode_quick_action');
            });
    }

    /** Row action on a season: pick the episode explicitly, then add a link. */
    public static function addToSeason(): Tables\Actions\Action
    {
        $episode = fn (Get $get, ?Model $season): ?Episode => $season instanceof Season && filled($get('episode_id'))
            ? Episode::query()->where('season_id', $season->id)->find((int) $get('episode_id'))
            : null;

        return Tables\Actions\Action::make('addEpisodeSource')
            ->label('Add episode source')
            ->icon('heroicon-o-link')
            ->color('success')
            ->visible(fn (Season $record): bool => (bool) auth()->user()?->can('update', $record->tvShow ?? $record))
            ->modalHeading(fn (Season $record): string => 'Add episode source — '.($record->title ?: 'Season '.$record->number))
            ->fillForm(fn (Season $record): array => self::defaults($record->tvShow))
            ->form(fn (): array => [
                Forms\Components\Select::make('episode_id')
                    ->label('Episode')
                    ->options(fn (?Model $record): array => $record instanceof Season
                        ? $record->episodes()->get(['id', 'number', 'title'])
                            ->mapWithKeys(fn (Episode $episode) => [$episode->id => 'E'.$episode->number.' — '.$episode->title])->all()
                        : [])
                    ->searchable()
                    ->required()
                    ->live(),
                ...self::fields($episode, required: true),
            ])
            ->action(function (array $data, Season $record): void {
                $target = Episode::query()->where('season_id', $record->id)->findOrFail((int) $data['episode_id']);
                self::reserve($target, $data, 'season_quick_action');
            });
    }

    /** @param  array<string, mixed>  $data */
    public static function reserve(Episode $episode, array $data, string $via, string $prefix = ''): ?VideoSource
    {
        $input = [];
        foreach (['link', 'type', 'quality', 'format', 'storage_target', 'processing_mode'] as $key) {
            if (array_key_exists($prefix.$key, $data)) {
                $input[$key] = $data[$prefix.$key];
            }
        }
        if (blank($input['link'] ?? null)) {
            return null;
        }

        $source = app(VideoSourceProvisioner::class)->reserve($episode, $input, [
            'created_via' => $via,
            'submission_key' => $data[$prefix.'submission_key'] ?? null,
            'requested_by' => auth()->id(),
        ]);

        Notification::make()->success()
            ->title('Video source added to E'.$episode->number)
            ->body($source->type === 'url'
                ? 'It activates after playback is verified.'
                : 'The import starts in the background; status is shown on the episode\'s Video Sources.')
            ->send();

        return $source;
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function input(Get $get, array $names, string $prefix): array
    {
        $input = ['link' => $get($prefix.'link')];
        foreach ($names as $key => $path) {
            if (filled($get($path))) {
                $input[$key] = $get($path);
            }
        }

        return $input;
    }
}
