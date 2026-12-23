<?php

namespace App\Services;

use App\Models\CreatorContentSubmission;
use App\Models\FinancialSetting;
use App\Models\User;
use App\Models\VideoSource;
use App\Services\Media\TelegramProcessingProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The one authority for Creator Program media safeguards.
 *
 * Creator-facing requests never get to choose raw encoder flags. This service
 * reads the administrator-owned settings snapshot, converts it into the
 * structured Teletyde contract, and applies the same compact limits to direct
 * NBX uploads.
 */
class CreatorMediaProcessingPolicy
{
    public const DEFAULT_PROFILE = '720p_compact';

    public function __construct(private readonly CreatorProgramService $programs) {}

    /**
     * These values are deliberately conservative and become persisted as soon
     * as an administrator saves the Filament page. They also protect a fresh
     * deployment before its first settings save.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'default_telescope_profile' => self::DEFAULT_PROFILE,
            'maximum_resolution' => 720,
            'default_rf' => 26,
            'maximum_frame_rate' => 30,
            'fast_start' => true,
            'encoder_preset' => 'veryfast',
            // Keep the existing creator-upload ceiling as the initial policy
            // value, then let Filament persist an operational override.
            'maximum_source_bytes' => (int) config('creator.max_upload_bytes', 20 * 1024 * 1024 * 1024),
            'maximum_active_jobs_per_creator' => 1,
            'daily_submission_limit' => 5,
            'default_storage_target' => 'auto',
            'allow_original_quality_ingest' => false,
            'allow_1080p' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $stored = FinancialSetting::current()?->creator_upload_settings;

        // This setting bag also drives existing administrator/non-creator
        // ingestion. Creator requests take the separate user-aware branch in
        // effectiveProcessing(), which resolves the seeded Program profile.
        return $this->normalizeSettings(is_array($stored) ? $stored : []);
    }

    /**
     * Normalize form input before it is persisted. The guardrails here are
     * repeated in effectiveProcessing() so a manually edited JSON value cannot
     * weaken the free creator path.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalizeSettings(array $input): array
    {
        $settings = array_replace(self::defaults(), $input);
        $settings['allow_original_quality_ingest'] = (bool) $settings['allow_original_quality_ingest'];
        $settings['allow_1080p'] = (bool) $settings['allow_1080p'];
        $settings['fast_start'] = (bool) $settings['fast_start'];

        $settings['maximum_resolution'] = $this->enumInt(
            $settings['maximum_resolution'],
            [480, 720, 1080],
            720,
        );
        if (! $settings['allow_1080p']) {
            $settings['maximum_resolution'] = min(720, $settings['maximum_resolution']);
        }

        $profiles = $this->permittedProfiles($settings);
        $profile = (string) $settings['default_telescope_profile'];
        $settings['default_telescope_profile'] = in_array($profile, $profiles, true)
            ? $profile
            : self::DEFAULT_PROFILE;

        $settings['default_rf'] = max(18, min(30, (int) $settings['default_rf']));
        $settings['maximum_frame_rate'] = $this->enumInt(
            $settings['maximum_frame_rate'],
            [24, 25, 30],
            30,
        );
        $settings['encoder_preset'] = in_array((string) $settings['encoder_preset'], TelegramProcessingProfile::PRESETS, true)
            ? (string) $settings['encoder_preset']
            : 'veryfast';
        $settings['maximum_source_bytes'] = max(
            100 * 1024 * 1024,
            min(100 * 1024 * 1024 * 1024, (int) $settings['maximum_source_bytes']),
        );
        $settings['maximum_active_jobs_per_creator'] = max(1, min(10, (int) $settings['maximum_active_jobs_per_creator']));
        $settings['daily_submission_limit'] = max(1, min(100, (int) $settings['daily_submission_limit']));
        $storageTarget = trim((string) $settings['default_storage_target']);
        $settings['default_storage_target'] = $storageTarget === '' ? 'auto' : $storageTarget;

        return $settings;
    }

    /** @return array<int, string> */
    public function profileOptions(): array
    {
        $settings = $this->settings();

        return $this->permittedProfiles($settings);
    }

    /** @return array<string, mixed> */
    public function effectiveProcessing(?User $user = null): array
    {
        if ($user) {
            $configuration = $this->programs->processingConfiguration($user);

            return TelegramProcessingProfile::normalize($configuration['processing']);
        }

        $settings = $this->settings();
        $mode = (string) $settings['default_telescope_profile'];

        // A lower administrative height ceiling is still honored even though
        // Teletyde's named 720p profile naturally uses 720 as its target.
        if ((int) $settings['maximum_resolution'] === 480) {
            $mode = 'custom';
        }

        if ($mode === '1080p_balanced' && ! $settings['allow_1080p']) {
            $mode = self::DEFAULT_PROFILE;
        }
        if ($mode === 'keep_original' && ! $settings['allow_original_quality_ingest']) {
            $mode = self::DEFAULT_PROFILE;
        }

        $input = [
            'mode' => $mode,
            'rf' => (int) $settings['default_rf'],
            'max_frame_rate' => (int) $settings['maximum_frame_rate'],
            'fast_start' => (bool) $settings['fast_start'],
            'encoder_preset' => (string) $settings['encoder_preset'],
        ];
        if ($mode === 'custom') {
            $input['target_height'] = (int) $settings['maximum_resolution'];
        }

        return TelegramProcessingProfile::normalize($input);
    }

    /** @return array<string, mixed> */
    public function creatorConfiguration(User $user): array
    {
        return $this->programs->processingConfiguration($user);
    }

    /** @return array<string, mixed> */
    public function nbxPayload(?User $user = null): array
    {
        $processing = $this->effectiveProcessing($user);

        return [
            'nbx_storage_target' => $this->storageTarget(),
            'nbx_faststart' => (bool) $processing['fast_start'],
            'nbx_compress_enabled' => TelegramProcessingProfile::compresses((string) $processing['mode']),
            // The free Creator Program flow produces one compact progressive
            // source. HLS/enhanced renditions remain a separately metered
            // product; they cannot be switched on by a browser request.
            'nbx_hls_480p' => false,
            'nbx_hls_720p' => false,
            'nbx_hls_1080p' => false,
            'nbx_allow_downloads' => true,
            'nbx_allow_hls_streaming' => true,
            'nbx_retention_policy' => 'optimized_only',
            'nbx_processing_preset' => 'automatic',
            'nbx_max_resolution' => (int) ($processing['target_height'] ?? $this->settings()['maximum_resolution']),
            'nbx_crf' => (int) $processing['rf'],
            // NBX has its own preset vocabulary. Keep the known-good setting
            // while Teletyde receives the selected structured preset above.
            'nbx_encoder_preset' => 'medium',
            'nbx_audio_bitrate' => '128k',
        ];
    }

    public function maximumSourceBytes(?User $user = null): int
    {
        if ($user) {
            return (int) $this->programs->processingConfiguration($user)['maximum_source_bytes'];
        }

        return (int) $this->settings()['maximum_source_bytes'];
    }

    public function storageTarget(): string
    {
        return (string) $this->settings()['default_storage_target'];
    }

    /** @return array<string, mixed> */
    public function publicConfiguration(?User $user = null): array
    {
        $processing = $this->effectiveProcessing($user);

        return [
            'source_type' => 'telescope',
            'profile_key' => $processing['mode'],
            'profile_label' => TelegramProcessingProfile::MODES[$processing['mode']] ?? 'Creator Compact',
            'profile_description' => TelegramProcessingProfile::description((string) $processing['mode']),
            'maximum_resolution' => (int) ($processing['target_height'] ?? $this->settings()['maximum_resolution']),
            'maximum_source_bytes' => $this->maximumSourceBytes($user),
            'storage_target' => $this->storageTarget(),
            'retention_policy' => 'optimized_only',
            'free_tier' => true,
        ];
    }

    /** @return array<string, mixed> */
    public function snapshot(?User $user = null): array
    {
        $settings = $this->settings();
        $processing = $this->effectiveProcessing($user);
        $configuration = $user ? $this->programs->processingConfiguration($user) : null;

        return [
            'tier' => $user ? $this->programs->planFor($user)->slug : 'creator_free',
            'profile' => $processing,
            'maximum_source_bytes' => (int) ($configuration['maximum_source_bytes'] ?? $settings['maximum_source_bytes']),
            'maximum_active_jobs_per_creator' => (int) ($configuration['concurrent_limit'] ?? $settings['maximum_active_jobs_per_creator']),
            'priority' => $configuration['priority'] ?? 'standard',
            'retry_limit' => $configuration['retry_limit'] ?? 3,
            'daily_submission_limit' => (int) $settings['daily_submission_limit'],
            'retention_policy' => 'optimized_only',
        ];
    }

    public function assertCanSubmit(User $user, Model $content): void
    {
        if ($user->isAdmin()) {
            return;
        }

        $settings = $this->settings();
        $configuration = $this->programs->processingConfiguration($user);
        $activeStatuses = ['uploading', 'queued', 'processing'];
        $active = CreatorContentSubmission::query()
            ->where('user_id', $user->id)
            ->whereIn('processing_status', $activeStatuses)
            ->count();
        if ($active >= (int) $configuration['concurrent_limit']) {
            throw ValidationException::withMessages([
                'source' => ['You already have the maximum number of Creator Program videos being processed. Wait for one to finish before starting another.'],
            ]);
        }

        // Metadata is intentionally inspected in PHP instead of relying on a
        // database-specific JSON predicate. The same policy is tested with
        // SQLite and MySQL, while this query stays tiny because it is only one
        // creator-day of Telescope submissions.
        $today = now()->startOfDay();
        $submittedToday = VideoSource::query()
            ->where('type', 'telescope')
            ->where('created_at', '>=', $today)
            ->get(['metadata'])
            ->filter(fn (VideoSource $source): bool => (int) data_get($source->metadata, 'creator_user_id', 0) === (int) $user->id)
            ->count();
        if ($submittedToday >= (int) $settings['daily_submission_limit']) {
            throw ValidationException::withMessages([
                'source' => ['You have reached today\'s Creator Program submission limit. Please continue tomorrow or ask NaraBox support for assistance.'],
            ]);
        }
    }

    /** @param array<string, mixed> $settings
     * @return array<int, string>
     */
    private function permittedProfiles(array $settings): array
    {
        $profiles = ['720p_balanced', '720p_compact', '720p_extra_compact'];
        if ((bool) ($settings['allow_1080p'] ?? false)) {
            $profiles[] = '1080p_balanced';
        }
        if ((bool) ($settings['allow_original_quality_ingest'] ?? false)) {
            $profiles[] = 'keep_original';
        }

        return $profiles;
    }

    /** @param array<int, int> $allowed */
    private function enumInt(mixed $value, array $allowed, int $fallback): int
    {
        $value = (int) $value;

        return in_array($value, $allowed, true) ? $value : $fallback;
    }
}
