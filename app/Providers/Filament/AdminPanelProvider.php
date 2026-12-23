<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->renderHook(\Filament\View\PanelsRenderHook::PAGE_END,
                fn () => view('filament.focus-relations'),
                scopes: [\App\Filament\Resources\MovieResource\Pages\EditMovie::class,
                    \App\Filament\Resources\TVShowResource\Pages\EditTVShow::class])
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                Widgets\AccountWidget::class,
                \App\Filament\Widgets\PlatformOverviewWidget::class,
                \App\Filament\Widgets\QuickAccessWidget::class,
                \App\Filament\Widgets\OpsCommandCenterWidget::class,
                \App\Filament\Widgets\QueueRuntimeWidget::class,
                \App\Filament\Widgets\RevenueStatsWidget::class,
                \App\Filament\Widgets\CustomerCommerceWidget::class,
                \App\Filament\Widgets\SubscriptionPlansWidget::class,
                \App\Filament\Widgets\CreatorPartnerOverviewWidget::class,
                \App\Filament\Widgets\TransactionStatusWidget::class,
                \App\Filament\Widgets\CommunicationOverviewWidget::class,
                \App\Filament\Widgets\OnlineAudienceWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
