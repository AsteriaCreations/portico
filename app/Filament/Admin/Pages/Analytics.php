<?php

namespace App\Filament\Admin\Pages;

use App\Enums\Role;
use App\Filament\Admin\Widgets\AddOnRevenueWidget;
use App\Filament\Admin\Widgets\ArrivalTimesChartWidget;
use App\Filament\Admin\Widgets\AttendanceTrendChartWidget;
use App\Filament\Admin\Widgets\CategoryBreakdownWidget;
use App\Filament\Admin\Widgets\CheckInChannelWidget;
use App\Filament\Admin\Widgets\CohortRetentionWidget;
use App\Filament\Admin\Widgets\CompCostWidget;
use App\Filament\Admin\Widgets\ConductTrendChartWidget;
use App\Filament\Admin\Widgets\ConductWidget;
use App\Filament\Admin\Widgets\DeskApprovalsWidget;
use App\Filament\Admin\Widgets\DeskExceptionsWidget;
use App\Filament\Admin\Widgets\DeskPinFailuresWidget;
use App\Filament\Admin\Widgets\DeskUndoWidget;
use App\Filament\Admin\Widgets\DoorDiscountWidget;
use App\Filament\Admin\Widgets\EventComparisonWidget;
use App\Filament\Admin\Widgets\EventTypeRollUpWidget;
use App\Filament\Admin\Widgets\EventWeekdayRollUpWidget;
use App\Filament\Admin\Widgets\FirstVisitReturnWidget;
use App\Filament\Admin\Widgets\GuestConversionWidget;
use App\Filament\Admin\Widgets\LapsedMembersWidget;
use App\Filament\Admin\Widgets\LengthOfStayWidget;
use App\Filament\Admin\Widgets\MemberFunnelWidget;
use App\Filament\Admin\Widgets\MembershipCompositionWidget;
use App\Filament\Admin\Widgets\NewMembersChartWidget;
use App\Filament\Admin\Widgets\OccupancySummaryWidget;
use App\Filament\Admin\Widgets\PaymentMethodMixWidget;
use App\Filament\Admin\Widgets\PeakOccupancyChartWidget;
use App\Filament\Admin\Widgets\PeriodHeadlineWidget;
use App\Filament\Admin\Widgets\PriceTierWidget;
use App\Filament\Admin\Widgets\RegisterVarianceWidget;
use App\Filament\Admin\Widgets\RevenueByEventTypeWidget;
use App\Filament\Admin\Widgets\RevenueTrendChartWidget;
use App\Filament\Admin\Widgets\StaffActivityWidget;
use App\Filament\Admin\Widgets\SubscriberMovementChartWidget;
use App\Filament\Admin\Widgets\SubscriptionHealthWidget;
use App\Filament\Admin\Widgets\SubscriptionOverviewWidget;
use App\Filament\Admin\Widgets\SubscriptionUsageWidget;
use App\Filament\Admin\Widgets\TonightOverviewWidget;
use App\Filament\Admin\Widgets\VarianceByCloserWidget;
use App\Filament\Admin\Widgets\VoucherLiabilityWidget;
use App\Filament\Concerns\TranslatesPageLabels;
use App\Support\AnalyticsPeriod;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Livewire\Attributes\Url;

/**
 * Manager+ business reporting, split off the Dashboard so that stays
 * operational-only. One period, chosen at the top, applies to every widget
 * that is about a span of time (App\Support\AnalyticsPeriod); the widgets
 * are grouped into tabs, and only the open tab's widgets are rendered, so a
 * tab nobody is looking at runs no queries.
 */
class Analytics extends Page
{
    use HasFiltersForm;
    use TranslatesPageLabels;

    private const DEFAULT_TAB = 'overview';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Analytics';

    // Ungrouped, pinned near the top alongside Dashboard and the Check-In
    // Desk rather than buried in a group -- it's a landing page, not a
    // record type or a setting.
    protected static ?int $navigationSort = 0;

    #[Url]
    public string $tab = self::DEFAULT_TAB;

    public static function canAccess(): bool
    {
        return auth()->user()->role->atLeast(Role::Manager);
    }

    public function mount(): void
    {
        $this->updatedTab();
    }

    /**
     * The tab also arrives from the URL: an unknown one would render no tab
     * at all.
     */
    public function updatedTab(): void
    {
        if (! array_key_exists($this->tab, $this->tabWidgets())) {
            $this->tab = self::DEFAULT_TAB;
        }
    }

    public function filtersForm(Schema $schema): Schema
    {
        $isCustom = fn (Get $get): bool => $get('preset') === AnalyticsPeriod::CUSTOM;

        return $schema->components([
            Select::make('preset')
                ->label('Period')
                ->options(fn (): array => AnalyticsPeriod::presets())
                ->default(AnalyticsPeriod::DEFAULT_PRESET)
                ->selectablePlaceholder(false),
            DatePicker::make('from')
                ->label('From')
                ->visible($isCustom),
            DatePicker::make('until')
                ->label('Until')
                ->visible($isCustom),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        $labels = [
            'overview' => __('Overview'),
            'revenue' => __('Revenue'),
            'members' => __('Members'),
            'subscriptions' => __('Subscriptions'),
            'events' => __('Events'),
            'operations' => __('Operations'),
        ];

        return $schema->components([
            EmbeddedSchema::make('filtersForm'),
            Tabs::make(__('Analytics sections'))
                ->livewireProperty('tab')
                ->tabs(collect($this->tabWidgets())
                    ->map(fn (array $widgets, string $tab): Tab => Tab::make($labels[$tab])->schema(fn (): array => [
                        Grid::make(2)->schema(fn (): array => $this->getWidgetsSchemaComponents($widgets)),
                    ]))
                    ->all()),
        ]);
    }

    /**
     * @return array<string, list<class-string<Widget>>> tab key => its widgets, in order
     */
    private function tabWidgets(): array
    {
        return [
            'overview' => [
                TonightOverviewWidget::class,
                PeriodHeadlineWidget::class,
                AttendanceTrendChartWidget::class,
                RevenueTrendChartWidget::class,
            ],
            'revenue' => [
                RevenueByEventTypeWidget::class,
                PaymentMethodMixWidget::class,
                AddOnRevenueWidget::class,
                CompCostWidget::class,
                DoorDiscountWidget::class,
                PriceTierWidget::class,
                RegisterVarianceWidget::class,
                VoucherLiabilityWidget::class,
            ],
            'members' => [
                MembershipCompositionWidget::class,
                MemberFunnelWidget::class,
                CategoryBreakdownWidget::class,
                FirstVisitReturnWidget::class,
                GuestConversionWidget::class,
                CohortRetentionWidget::class,
                NewMembersChartWidget::class,
                LapsedMembersWidget::class,
            ],
            'subscriptions' => [
                SubscriptionOverviewWidget::class,
                SubscriptionHealthWidget::class,
                SubscriberMovementChartWidget::class,
                SubscriptionUsageWidget::class,
            ],
            'events' => [
                EventComparisonWidget::class,
                EventTypeRollUpWidget::class,
                EventWeekdayRollUpWidget::class,
            ],
            'operations' => [
                OccupancySummaryWidget::class,
                CheckInChannelWidget::class,
                PeakOccupancyChartWidget::class,
                ArrivalTimesChartWidget::class,
                LengthOfStayWidget::class,
                DeskExceptionsWidget::class,
                DeskUndoWidget::class,
                DeskApprovalsWidget::class,
                DeskPinFailuresWidget::class,
                VarianceByCloserWidget::class,
                StaffActivityWidget::class,
                ConductWidget::class,
                ConductTrendChartWidget::class,
            ],
        ];
    }
}
