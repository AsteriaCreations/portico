<?php

namespace App\Filament\Admin\Resources\IssueReports;

use App\Filament\Admin\Resources\IssueReports\Pages\ListIssueReports;
use App\Filament\Admin\Resources\IssueReports\Pages\ViewIssueReport;
use App\Filament\Admin\Resources\IssueReports\Schemas\IssueReportInfolist;
use App\Filament\Admin\Resources\IssueReports\Tables\IssueReportsTable;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Models\IssueReport;
use App\Models\MembershipSetting;
use App\Services\IssueReportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

// List + view only: a report is written only by the desk's "Report a
// problem" or the user menu's "Suggest an improvement" via
// IssueReportService, never a generic Filament form (see IssueReportPolicy --
// create/update/delete are hard-false for everyone). Stays visible with both
// flags off: a flag never hides collected data.
class IssueReportResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = IssueReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBugAnt;

    protected static string|UnitEnum|null $navigationGroup = 'Records';

    protected static ?int $navigationSort = 7;

    protected static ?string $modelLabel = 'report';

    protected static ?string $pluralModelLabel = 'reports & suggestions';

    protected static ?string $navigationLabel = 'Reports & suggestions';

    /**
     * "Suggest an improvement" in the user menu (AdminPanelProvider), for
     * every signed-in role while suggestions_enabled is on. It lives in the
     * Topbar component, so the page it came from is the Referer.
     */
    public static function suggestImprovementAction(): Action
    {
        return Action::make('suggestImprovement')
            ->label(__('Suggest an improvement'))
            ->icon(Heroicon::OutlinedLightBulb)
            ->visible(fn (): bool => MembershipSetting::current()->suggestions_enabled && auth()->check())
            ->modalHeading(__('Suggest an improvement'))
            ->modalDescription(__('An idea that would make this system easier to use, or something it should do and doesn\'t. A manager reads every one, and you\'ll get a notification when its status changes. Other staff can read it and +1 it on the Suggestions page, without your name.'))
            ->modalSubmitActionLabel(__('Send suggestion'))
            ->schema([
                Textarea::make('note')
                    ->label(__('Your suggestion'))
                    ->helperText(__('Say what you were trying to do and what would help. Please don\'t type anyone\'s name.'))
                    ->required()
                    ->maxLength(2000)
                    ->rows(4),
            ])
            ->action(function (array $data): void {
                abort_unless(MembershipSetting::current()->suggestions_enabled && auth()->check(), 403);

                $report = app(IssueReportService::class)->suggest(
                    staff: auth()->user(),
                    note: $data['note'],
                    url: request()->headers->get('referer'),
                );

                Notification::make()
                    ->title(__('Suggestion #:id sent', ['id' => $report->id]))
                    ->body(__('Thank you. A manager can find it under Reports & suggestions.'))
                    ->success()
                    ->send();
            });
    }

    public static function infolist(Schema $schema): Schema
    {
        return IssueReportInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return IssueReportsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIssueReports::route('/'),
            'view' => ViewIssueReport::route('/{record}'),
        ];
    }
}
