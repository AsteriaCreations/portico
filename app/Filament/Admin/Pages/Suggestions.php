<?php

namespace App\Filament\Admin\Pages;

use App\Enums\IssueReportKind;
use App\Enums\IssueReportStatus;
use App\Filament\Concerns\TranslatesPageLabels;
use App\Models\IssueReport;
use App\Services\IssueReportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Staff (Volunteer+) read each other's suggestions and +1 the ones they'd
 * like, most votes first. Only suggestions, never desk problem reports, and
 * never who sent one: Manager+ sees that under Reports & suggestions.
 */
class Suggestions extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesPageLabels;

    protected string $view = 'filament.admin.pages.suggestions';

    protected static ?string $slug = 'suggestions';

    protected static ?string $title = 'Suggestions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static string|UnitEnum|null $navigationGroup = 'My work';

    protected static ?int $navigationSort = 20;

    public static function canAccess(): bool
    {
        return Gate::allows('vote-on-suggestions');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => IssueReport::query()
                ->where('kind', IssueReportKind::Suggestion)
                ->with('latestStatusChange')
                ->withCount('votes')
                ->withExists(['votes as voted_by_me' => fn (Builder $vote): Builder => $vote->where('user_id', auth()->id())]))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('votes_count')->orderByDesc('created_at'))
            ->columns([
                TextColumn::make('note')
                    ->label('Suggestion')
                    ->wrap(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (IssueReport $record): IssueReportStatus => $record->status())
                    ->description(fn (IssueReport $record): ?string => $record->latestStatusChange?->note),
                TextColumn::make('votes_count')
                    ->label('Votes')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Sent')
                    ->date()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('open')
                    ->label('Status')
                    ->placeholder(__('All'))
                    ->trueLabel(__('Open (not Done or Not doing)'))
                    ->falseLabel(__('Done or Not doing'))
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereDoesntHave('latestStatusChange', fn (Builder $change): Builder => $change->whereIn('status', IssueReportStatus::closedValues())),
                        false: fn (Builder $query): Builder => $query->whereHas('latestStatusChange', fn (Builder $change): Builder => $change->whereIn('status', IssueReportStatus::closedValues())),
                    ),
            ])
            ->recordActions([
                Action::make('vote')
                    ->label(fn (IssueReport $record): string => $record->voted_by_me ? __('Voted') : __('+1'))
                    ->icon(fn (IssueReport $record): Heroicon => $record->voted_by_me ? Heroicon::HandThumbUp : Heroicon::OutlinedHandThumbUp)
                    ->color(fn (IssueReport $record): string => $record->voted_by_me ? 'primary' : 'gray')
                    ->tooltip(fn (IssueReport $record): string => $record->voted_by_me ? __('Take your vote back') : __('Vote for this suggestion'))
                    ->hidden(fn (IssueReport $record): bool => $record->reported_by === auth()->id())
                    ->action(function (IssueReport $record): void {
                        try {
                            app(IssueReportService::class)->vote(auth()->user(), $record, ! $record->voted_by_me);
                        } catch (ValidationException $exception) {
                            Notification::make()->title($exception->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->emptyStateHeading(__('No suggestions yet'))
            ->emptyStateDescription(__('Use "Suggest an improvement" in the user menu (top right) to send one.'));
    }
}
