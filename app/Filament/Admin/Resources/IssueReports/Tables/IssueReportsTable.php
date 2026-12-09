<?php

namespace App\Filament\Admin\Resources\IssueReports\Tables;

use App\Enums\IssueReportKind;
use App\Enums\IssueReportStatus;
use App\Models\IssueReport;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class IssueReportsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('latestStatusChange')->withCount('votes'))
            ->columns([
                TextColumn::make('id')
                    ->label('#'),
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('kind')
                    ->label('Kind')
                    ->badge()
                    ->color(fn (IssueReport $record): string => $record->kind === IssueReportKind::Suggestion ? 'info' : 'danger'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (IssueReport $record): IssueReportStatus => $record->status()),
                TextColumn::make('votes_count')
                    ->label('Votes')
                    ->sortable(),
                TextColumn::make('snapshot.event.name')
                    ->label('Event')
                    ->placeholder(__('—')),
                TextColumn::make('note')
                    ->limit(80)
                    ->wrap(),
                TextColumn::make('reportedBy.name')
                    ->label('Reported by'),
                IconColumn::make('posted_at')
                    ->label('Posted')
                    ->boolean()
                    ->state(fn (IssueReport $record): bool => $record->posted_at !== null)
                    ->tooltip(fn (IssueReport $record): string => $record->posted_at !== null
                        ? __('Posted to GitHub')
                        : __('Not posted')),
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
                SelectFilter::make('kind')
                    ->label('Kind')
                    ->options(IssueReportKind::class),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([]);
    }
}
