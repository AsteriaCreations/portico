<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\Analytics;
use App\Filament\Admin\Pages\ChangePassword;
use App\Filament\Admin\Pages\MyAccount;
use App\Filament\Admin\Pages\Technical;
use App\Filament\Admin\Resources\AddOns\AddOnResource;
use App\Filament\Admin\Resources\Categories\CategoryResource;
use App\Filament\Admin\Resources\CompReasons\CompReasonResource;
use App\Filament\Admin\Resources\DeskUndos\DeskUndoResource;
use App\Filament\Admin\Resources\DoorDiscounts\DoorDiscountResource;
use App\Filament\Admin\Resources\Events\EventResource;
use App\Filament\Admin\Resources\EventTimelineCategories\EventTimelineCategoryResource;
use App\Filament\Admin\Resources\EventTypes\EventTypeResource;
use App\Filament\Admin\Resources\IssueReports\IssueReportResource;
use App\Filament\Admin\Resources\Members\MemberResource;
use App\Filament\Admin\Resources\PaperworkTypes\PaperworkTypeResource;
use App\Filament\Admin\Resources\PaymentCorrections\PaymentCorrectionResource;
use App\Filament\Admin\Resources\PaymentMethods\PaymentMethodResource;
use App\Filament\Admin\Resources\Plans\PlanResource;
use App\Filament\Admin\Resources\PrivateRentals\PrivateRentalResource;
use App\Filament\Admin\Resources\Registers\RegisterResource;
use App\Filament\Admin\Resources\RegisterShifts\RegisterShiftResource;
use App\Filament\Admin\Resources\RoleTasks\RoleTaskResource;
use App\Filament\Admin\Resources\Rooms\RoomResource;
use App\Filament\Admin\Resources\ShiftRoles\ShiftRoleResource;
use App\Filament\Admin\Resources\ShowrunnerPayoutTiers\ShowrunnerPayoutTierResource;
use App\Filament\Admin\Resources\Skills\SkillResource;
use App\Filament\Admin\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Admin\Resources\TaskAreas\TaskAreaResource;
use App\Filament\Admin\Resources\Users\UserResource;
use App\Filament\Admin\Resources\VisitRemovals\VisitRemovalResource;
use App\Filament\Admin\Resources\Vouchers\VoucherResource;
use App\Filament\Admin\Widgets\EventTimelineNowWidget;
use App\Filament\Admin\Widgets\RecordDeparturesWidget;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\SetLocale;
use App\Models\MembershipSetting;
use App\Support\ViteBuild;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            // Owner-editable via /admin/membership-settings (manage-org-name
            // gate); null org_name falls back to the existing config('app.name')
            // behavior, so an upgrade never changes what's displayed.
            ->brandName(fn (): string => MembershipSetting::current()->org_name ?: config('app.name'))
            // Same page and gate; null shows brandName as text, as before.
            ->brandLogo(fn (): ?string => MembershipSetting::current()->orgLogoUrl())
            ->brandLogoHeight('2.5rem')
            // A closure, read when the panel boots -- once per request under
            // Apache/PHP-FPM, after the session has started -- so a user with
            // "Colorblind-friendly colors" on (My account) gets
            // static::colorblindPalette(). (A long-lived worker like Octane
            // boots the panel once and would need this moved to middleware.)
            ->colors(fn (): array => [
                'primary' => Color::Amber,
                ...(auth()->user()?->colorblind_palette ? static::colorblindPalette() : []),
            ])
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\Filament\Admin\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\Filament\Admin\Pages')
            ->discoverClusters(in: app_path('Filament/Admin/Clusters'), for: 'App\Filament\Admin\Clusters')
            // Explicit order for the left rail. Dashboard, the Check-In Desk,
            // and Analytics stay ungrouped and render above all of these.
            // The admin and config groups are collapsed by default so the rail
            // isn't a wall of text -- the operational groups and each staff
            // member's own pages (My work) are not. Collapsing is remembered
            // per browser. The setup catalogs aren't in the rail at all: they
            // share one "Club setup" entry under System (ClubSetupCluster),
            // with their own side menu grouped Desk & Money / Members & Events.
            //
            // Keyed by the English name each Resource/Page still gives as its
            // `$navigationGroup`, with the label as a closure: the panel is built
            // at boot, before SetLocale has applied the installation's language,
            // so a plain __() here would always resolve in the default locale.
            ->navigationGroups([
                'Front of House' => NavigationGroup::make()->label(fn (): string => __('Front of House')),
                'My work' => NavigationGroup::make()->label(fn (): string => __('My work')),
                'Records' => NavigationGroup::make()->label(fn (): string => __('Records')),
                'Staff admin' => NavigationGroup::make()->label(fn (): string => __('Staff admin'))->collapsed(),
                'System' => NavigationGroup::make()->label(fn (): string => __('System'))->collapsed(),
            ])
            // Every role's way to its own account settings. Neither page is
            // in the nav rail (both shouldRegisterNavigation() false).
            ->userMenuItems([
                Action::make('myAccount')
                    ->label('My account')
                    ->icon('heroicon-o-user-circle')
                    ->url(fn (): string => MyAccount::getUrl()),
                Action::make('changePassword')
                    ->label('Change password')
                    ->icon('heroicon-o-key')
                    ->url(fn (): string => ChangePassword::getUrl()),
                IssueReportResource::suggestImprovementAction(),
            ])
            ->databaseNotifications()
            // Warns before leaving a create/edit form (or closing an action
            // modal) with unsaved changes. Custom settings pages opt in with
            // Filament's HasUnsavedDataChangesAlert trait.
            ->unsavedChangesAlerts()
            ->favicon(fn (): string => asset('favicon.ico'))
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                // favicon.ico stays as the fallback for browsers without SVG icons.
                fn (): string => '<link rel="icon" type="image/svg+xml" href="'.e(asset('favicon.svg')).'">'
                    .'<link rel="apple-touch-icon" href="'.e(asset('apple-touch-icon.png')).'">',
            )
            ->renderHook(
                PanelsRenderHook::FOOTER,
                fn (): string => view('filament.admin.footer')->render(),
            )
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                AccountWidget::class,
                RecordDeparturesWidget::class,
                EventTimelineNowWidget::class,
            ])
            ->middleware([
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
            // Persistent so a Livewire update request keeps the installation's
            // language, not just the initial page load.
            ->middleware([SetLocale::class], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
                RequirePasswordChange::class,
            ]);

        // A collapsed "How to use this screen" panel on every resource/page that has
        // no hand-written Blade view of its own to insert <x-screen-instructions>
        // into directly (see CheckIn/ActivePatrons/FeatureFlags/RoleLabels/... for
        // that other case). Scoping to a Resource class fires the hook on that
        // resource's List/Create/Edit/View pages alike (Filament\Resources\Pages\
        // Page::getRenderHookScopes() includes both the concrete page and its
        // resource), so one entry per resource covers every one of its pages.
        foreach ([
            Dashboard::class => 'dashboard',
            Analytics::class => 'analytics',
            Technical::class => 'technical',
            AddOnResource::class => 'add-ons',
            CategoryResource::class => 'categories',
            CompReasonResource::class => 'comp-reasons',
            DeskUndoResource::class => 'desk-undos',
            DoorDiscountResource::class => 'door-discounts',
            EventTypeResource::class => 'event-types',
            EventResource::class => 'events',
            EventTimelineCategoryResource::class => 'event-timeline-categories',
            IssueReportResource::class => 'issue-reports',
            MemberResource::class => 'members',
            PaperworkTypeResource::class => 'paperwork-types',
            PaymentCorrectionResource::class => 'payment-corrections',
            PaymentMethodResource::class => 'payment-methods',
            PrivateRentalResource::class => 'private-rentals',
            PlanResource::class => 'plans',
            RegisterShiftResource::class => 'register-shifts',
            RegisterResource::class => 'registers',
            RoleTaskResource::class => 'role-tasks',
            RoomResource::class => 'rooms',
            ShiftRoleResource::class => 'shift-roles',
            ShowrunnerPayoutTierResource::class => 'showrunner-payout-tiers',
            SkillResource::class => 'skills',
            SubscriptionResource::class => 'subscriptions',
            TaskAreaResource::class => 'task-areas',
            UserResource::class => 'users',
            VisitRemovalResource::class => 'visit-removals',
            VoucherResource::class => 'vouchers',
        ] as $scope => $view) {
            $panel->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn (): string => view("filament.admin.instructions.{$view}")->render(),
                scopes: $scope,
            );
        }

        // Compiles the Tailwind utilities this app's own Blade views use, which
        // Filament's stylesheet doesn't ship -- see the theme file. Only once
        // `npm run build` has produced it (deploy.ps1 does, unless -SkipNpm):
        // without a build, Vite would fail every panel page looking for it, so
        // an install that never built assets keeps working, just without
        // those utilities, exactly as before the theme existed.
        if (static::themeIsBuilt()) {
            $panel->viteTheme(self::THEME);
        }

        return $panel;
    }

    private const THEME = 'resources/css/filament/admin/theme.css';

    private static function themeIsBuilt(): bool
    {
        return ViteBuild::has(self::THEME);
    }

    /**
     * The Okabe-Ito colorblind-safe palette in place of Filament's
     * green/red/amber/blue: good is blue, bad is vermillion, warning orange,
     * info reddish purple (so it isn't mistaken for "good"). Every --success-*
     * etc. CSS variable follows, including the desk's own .desk-text-* lines.
     *
     * @return array<string, array<int, string>>
     */
    public static function colorblindPalette(): array
    {
        return [
            'success' => Color::hex('#0072B2'),
            'danger' => Color::hex('#D55E00'),
            'warning' => Color::hex('#E69F00'),
            'info' => Color::hex('#CC79A7'),
        ];
    }
}
