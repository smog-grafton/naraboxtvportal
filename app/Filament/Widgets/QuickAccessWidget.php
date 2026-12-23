<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\AuthorizesWidgetAccess;
use App\Filament\Resources\CommentResource;
use App\Filament\Resources\ContentRequestResource;
use App\Filament\Resources\EpisodeResource;
use App\Filament\Resources\MediaPlaybackReportResource;
use App\Filament\Resources\MovieResource;
use App\Filament\Resources\PartnerResource;
use App\Filament\Resources\PaymentTransactionResource;
use App\Filament\Resources\SeasonResource;
use App\Filament\Resources\TVShowResource;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\VJClaimRequestResource;
use App\Filament\Resources\VJResource;
use Filament\Widgets\Widget;

class QuickAccessWidget extends Widget
{
    use AuthorizesWidgetAccess;

    protected static string $view = 'filament.widgets.quick-access-widget';

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected function getViewData(): array
    {
        $links = [
            [
                'resource' => UserResource::class,
                'label' => 'Users',
                'description' => 'Manage user profiles and accounts.',
                'icon' => 'heroicon-o-users',
                'url' => UserResource::getUrl('index'),
            ],
            [
                'resource' => PaymentTransactionResource::class,
                'label' => 'Transactions',
                'description' => 'Review payment activity and status changes.',
                'icon' => 'heroicon-o-currency-dollar',
                'url' => PaymentTransactionResource::getUrl('index'),
            ],
            [
                'resource' => MovieResource::class,
                'label' => 'Movies',
                'description' => 'Add and maintain the movie catalog.',
                'icon' => 'heroicon-o-film',
                'url' => MovieResource::getUrl('index'),
            ],
            [
                'resource' => TVShowResource::class,
                'label' => 'TV Shows',
                'description' => 'Manage series and related content.',
                'icon' => 'heroicon-o-tv',
                'url' => TVShowResource::getUrl('index'),
            ],
            [
                'resource' => SeasonResource::class,
                'label' => 'Seasons',
                'description' => 'Organize seasons for TV shows.',
                'icon' => 'heroicon-o-rectangle-stack',
                'url' => SeasonResource::getUrl('index'),
            ],
            [
                'resource' => EpisodeResource::class,
                'label' => 'Episodes',
                'description' => 'Add episodes and maintain playback sources.',
                'icon' => 'heroicon-o-play-circle',
                'url' => EpisodeResource::getUrl('index'),
            ],
            [
                'resource' => MediaPlaybackReportResource::class,
                'label' => 'Playback Issues',
                'description' => 'Investigate and resolve viewer playback reports.',
                'icon' => 'heroicon-o-exclamation-triangle',
                'url' => MediaPlaybackReportResource::getUrl('index'),
            ],
            [
                'resource' => VJResource::class,
                'label' => 'VJs',
                'description' => 'Open creator profiles and updates.',
                'icon' => 'heroicon-o-microphone',
                'url' => VJResource::getUrl('index'),
            ],
            [
                'resource' => VJClaimRequestResource::class,
                'label' => 'VJ Claims',
                'description' => 'Check ownership requests and reviews.',
                'icon' => 'heroicon-o-document-check',
                'url' => VJClaimRequestResource::getUrl('index'),
            ],
            [
                'resource' => PartnerResource::class,
                'label' => 'Partners',
                'description' => 'Manage partner profiles and status.',
                'icon' => 'heroicon-o-megaphone',
                'url' => PartnerResource::getUrl('index'),
            ],
            [
                'resource' => CommentResource::class,
                'label' => 'Comments',
                'description' => 'Moderate feedback from users.',
                'icon' => 'heroicon-o-chat-bubble-left-right',
                'url' => CommentResource::getUrl('index'),
            ],
            [
                'resource' => ContentRequestResource::class,
                'label' => 'Content Requests',
                'description' => 'Review titles requested by viewers.',
                'icon' => 'heroicon-o-inbox-stack',
                'url' => ContentRequestResource::getUrl('index'),
            ],
        ];

        return [
            'links' => array_values(array_filter(
                $links,
                fn (array $link): bool => $link['resource']::canViewAny()
            )),
        ];
    }
}
