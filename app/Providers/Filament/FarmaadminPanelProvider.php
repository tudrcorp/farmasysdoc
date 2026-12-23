<?php

namespace App\Providers\Filament;

use App\Filament\Clusters\Reporting\Pages\FinancialReportPage;
use App\Filament\GlobalSearch\FarmaadminGlobalSearchProvider;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\EmailVerificationPrompt;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\PasswordReset\RequestPasswordReset;
use App\Filament\Pages\Auth\PasswordReset\ResetPassword;
use App\Filament\Pages\Auth\Register;
use App\Filament\Pages\CashierPhysicalCashBoxPage;
use App\Filament\Pages\FarmaadminDashboard;
use App\Filament\Pages\ManageCashierShiftAccessPage;
use App\Filament\Pages\Marketing\MarketingHubPage;
use App\Filament\Resources\Deliveries\DeliveryResource;
use App\Filament\Widgets\FarmaadminAccountWidget;
use App\Http\Middleware\AuditFarmaadminHttpActivity;
use App\Http\Middleware\EnsureCashierShiftNotLocked;
use App\Http\Middleware\EnsureFarmaadminMenuAccess;
use App\Http\Middleware\LogInventoryAuditLivewireRequest;
use App\Livewire\Filament\FarmadocDatabaseNotifications;
use App\Models\User;
use App\Services\WhatsappAgent\WhatsappIncomingCases;
use App\Support\Filament\FarmaadminDeliveryUserAccess;
use App\Support\Filament\FarmaadminQuickShortcuts;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class FarmaadminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('farmaadmin')
            ->path('farmaadmin')
            ->viteTheme('resources/css/filament/farmaadmin/theme.css')
            ->font('League Spartan')
            ->login(Login::class)
            ->registration(Register::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->profile(EditProfile::class)
            ->spa()
            ->spaUrlExceptions([
                '*/fiscal-agent/download',
            ])
            ->emailVerification(EmailVerificationPrompt::class)
            ->emailChangeVerification()
            ->databaseNotifications(livewireComponent: FarmadocDatabaseNotifications::class)
            ->databaseNotificationsPolling('30s')
            ->favicon(asset('images/logos/favicon.png'))
            ->brandLogo(asset('images/logos/farmadoc-ligth.png'))
            ->darkModeBrandLogo(asset('images/logos/farmadoc-dark.png'))
            ->brandLogoHeight('4.6rem')
            ->colors([
                'primary' => Color::hex('#FCE422'),
                'info' => Color::hex('#18ACB2'),
                'success' => Color::hex('#0E949A'),
            ])
            ->navigationGroups([
                'configuration' => NavigationGroup::make('Configuración'),
                'operations' => NavigationGroup::make(function (): string {
                    $user = request()->user();

                    return $user instanceof User
                        ? $user->navigationOperationsGroupLabel()
                        : 'Farmadoc®';
                }),
                'hr' => NavigationGroup::make('Recursos Humanos'),
                'marketing' => NavigationGroup::make('Marketing'),
                'inventory' => NavigationGroup::make('Inventario'),
                'commercial_allies' => NavigationGroup::make('Aliados Comerciales'),
                'purchases_payables' => NavigationGroup::make('Compras y Cuentas por pagar'),
                'sales_billing' => NavigationGroup::make('Ventas y Facturación'),
                'reports' => NavigationGroup::make('Reportes'),
            ])
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                MarketingHubPage::class,
                FinancialReportPage::class,
                CashierPhysicalCashBoxPage::class,
                ManageCashierShiftAccessPage::class,
            ])
            ->homeUrl(function (): string {
                if (FarmaadminDeliveryUserAccess::isRestrictedDeliveryUser()) {
                    return DeliveryResource::getUrl(panel: 'farmaadmin', isAbsolute: false);
                }

                return FarmaadminDashboard::getUrl(panel: 'farmaadmin', isAbsolute: false);
            })
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                FarmaadminAccountWidget::class,
                // FilamentInfoWidget::class,
            ])
            ->middleware([
                LogInventoryAuditLivewireRequest::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->maxContentWidth(Width::Full)
            ->unsavedChangesAlerts()
            ->databaseTransactions()
            ->sidebarCollapsibleOnDesktop()
            ->globalSearch(FarmaadminGlobalSearchProvider::class)
            ->globalSearchDebounce('250ms')
            ->globalSearchFieldKeyBindingSuffix()
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                function (): string {
                    if (Filament::getCurrentPanel()?->getId() !== FarmaadminQuickShortcuts::PANEL_ID) {
                        return '';
                    }

                    $user = Auth::user();
                    $items = FarmaadminQuickShortcuts::visibleItems($user);

                    if ($items === []) {
                        return '';
                    }

                    return view('filament.farmaadmin.components.quick-shortcuts-pill', [
                        'items' => $items,
                    ])->render();
                },
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.farmaadmin.components.notification-bell-script')->render(),
            )
            /** Aviso emergente de caso entrante de la bandeja WhatsApp (tomar, rechazar, derivar), en todas las páginas. */
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => Filament::getCurrentPanel()?->getId() === 'farmaadmin'
                    && WhatsappIncomingCases::receives(Auth::user() instanceof User ? Auth::user() : null)
                    ? view('filament.farmaadmin.components.whatsapp-incoming-modal')->render()
                    : '',
            )
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => Auth::check()
                    ? view('filament.farmaadmin.components.notification-sound-toggle')->render()
                    : '',
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                function (): string {
                    if (Filament::getCurrentPanel()?->getId() !== 'farmaadmin') {
                        return '';
                    }

                    $user = Auth::user();
                    if (! $user instanceof User) {
                        return '';
                    }

                    return view('filament.farmaadmin.components.sidebar-rates-bar', [
                        'showBdv' => $user->canAccessFarmaadminMenuKey('bdv_pagomovil_conciliation'),
                    ])->render();
                },
            )
            ->authMiddleware([
                Authenticate::class,
                EnsureCashierShiftNotLocked::class,
                EnsureFarmaadminMenuAccess::class,
                AuditFarmaadminHttpActivity::class,
            ]);
    }
}
