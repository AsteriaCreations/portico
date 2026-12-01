<?php

namespace App\Filament\Admin\Resources\Users\RelationManagers;

use App\Filament\Concerns\RetractsBehaviorNotes;
use App\Filament\Concerns\TranslatesRelationManagerTitle;
use App\Models\AttendanceBehaviorNote;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Oversight, not the note record itself -- "who is writing behavior notes
 * and what are they writing," scoped to one staff member, reachable only
 * through UserResource (Admin+). See Member's own BehaviorNotesRelationManager
 * for "what notes exist on this member" (Manager+). Same append-only shape:
 * no create/update/delete path here either, enforced by
 * AttendanceBehaviorNotePolicy.
 */
class BehaviorNotesWrittenRelationManager extends RelationManager
{
    use RetractsBehaviorNotes;
    use TranslatesRelationManagerTitle;

    protected static string $relationship = 'writtenBehaviorNotes';

    protected static ?string $title = 'Behavior notes written';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('note')->wrap(),
                // A visit voided on the Desk Undo screen is gone; its notes
                // hang off the undo instead.
                TextColumn::make('attendance.member.username')->label('Member')
                    ->state(fn (AttendanceBehaviorNote $record): ?string => ($record->attendance ?? $record->deskUndo)?->member?->username),
                TextColumn::make('attendance.event.name')->label('Event')
                    ->state(fn (AttendanceBehaviorNote $record): ?string => ($record->attendance ?? $record->deskUndo)?->event?->name)
                    ->description(fn (AttendanceBehaviorNote $record): ?string => $record->desk_undo_id ? __('Visit voided at the desk') : null),
                TextColumn::make('created_at')->dateTime()->sortable(),
                $this->retractionColumn(),
            ])
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
