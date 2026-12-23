<?php

namespace App\Providers;

use App\Events\CommentCreated;
use App\Events\CommentReplyCreated;
use App\Events\ContentRequested;
use App\Events\EpisodePublished;
use App\Events\MoviePublished;
use App\Events\PaymentFailed;
use App\Events\PaymentSucceeded;
use App\Events\PlaybackIssueReported;
use App\Events\ShowPublished;
use App\Events\UserRegistered;
use App\Listeners\HandlePlaybackIssueReported;
use App\Listeners\HandlePublishedContent;
use App\Listeners\SendCommentNotifications;
use App\Listeners\SendContentRequestNotifications;
use App\Listeners\SendPaymentCommunications;
use App\Listeners\SendWelcomeCommunication;
use App\Models\CreatorApplication;
use App\Models\CreatorVerificationEvidence;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\User;
use App\Observers\CreatorApplicationObserver;
use App\Policies\CreatorVerificationEvidencePolicy;
use App\Policies\EpisodePolicy;
use App\Policies\MoviePolicy;
use App\Policies\TVShowPolicy;
use App\Services\Storage\LaravelAssetObjectStorageService;
use App\Support\AdminPermissionRegistry;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class AppServiceProvider extends ServiceProvider
{
    protected $policies = [
        Movie::class => MoviePolicy::class,
        TVShow::class => TVShowPolicy::class,
        Episode::class => EpisodePolicy::class,
        CreatorVerificationEvidence::class => CreatorVerificationEvidencePolicy::class,
    ];

    public function register(): void
    {
        // Memoises per-request lookups ("3 New Episodes" badges on show cards).
        $this->app->scoped(\App\Services\Catalog\ShowFreshness::class);
        $this->app->scoped(\App\Services\Search\TitleDictionary::class);
        $this->app->scoped(\App\Services\Storage\LaravelAssetUrlResolver::class);
    }

    public function boot(): void
    {
        $this->registerPolicies();

        try {
            app(LaravelAssetObjectStorageService::class)->configureApplicationDisks();
        } catch (\Throwable $exception) {
            // The public/private aliases are deliberately fail-closed S3
            // disks. Keep the application available for reads, but never
            // downgrade a failed object target into a local write location.
            Log::warning('Laravel asset object-storage aliases were not configured.', [
                'error' => $exception->getMessage(),
            ]);
        }

        Gate::before(function (User $user, string $ability, array $arguments = []): ?bool {
            $permission = AdminPermissionRegistry::permissionForGate($ability, $arguments[0] ?? null);

            if ($permission === null) {
                return null;
            }

            if ($user->isAdmin()) {
                return true;
            }

            // Existing customers and creator roles keep their current policy behavior.
            // Only admin-panel staff roles enter the resource permission layer.
            if (! $user->hasPermission(AdminPermissionRegistry::ACCESS_ADMIN)) {
                return null;
            }

            return $user->hasPermission($permission);
        });

        CreatorApplication::observe(CreatorApplicationObserver::class);
        \App\Services\Search\TitleDictionary::watch();

        // Every new title (admin, creator portal, imports) and every TMDB ID
        // change fetches its logo, artwork and trailer. Fill-only.
        foreach ([\App\Models\Movie::class, \App\Models\TVShow::class] as $titleModel) {
            $titleModel::created(fn ($title) => \App\Jobs\ImportTitleArtwork::schedule($title));
            $titleModel::updated(function ($title): void {
                if ($title->wasChanged('tmdb_id')) {
                    \App\Jobs\ImportTitleArtwork::schedule($title);
                }
            });
        }

        Event::listen(UserRegistered::class, SendWelcomeCommunication::class);
        Event::listen(PaymentSucceeded::class, [SendPaymentCommunications::class, 'handleSuccess']);
        Event::listen(PaymentFailed::class, [SendPaymentCommunications::class, 'handleFailure']);
        Event::listen(CommentCreated::class, [SendCommentNotifications::class, 'handleComment']);
        Event::listen(CommentReplyCreated::class, [SendCommentNotifications::class, 'handleReply']);
        Event::listen(ContentRequested::class, SendContentRequestNotifications::class);
        Event::listen(PlaybackIssueReported::class, HandlePlaybackIssueReported::class);
        Event::listen(MoviePublished::class, [HandlePublishedContent::class, 'handleMovie']);
        Event::listen(ShowPublished::class, [HandlePublishedContent::class, 'handleShow']);
        Event::listen(EpisodePublished::class, [HandlePublishedContent::class, 'handleEpisode']);
    }
}
