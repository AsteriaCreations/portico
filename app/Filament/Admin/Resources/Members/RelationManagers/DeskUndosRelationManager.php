<?php

namespace App\Filament\Admin\Resources\Members\RelationManagers;

use App\Filament\Admin\Resources\DeskUndos\Tables\DeskUndosTable;
use App\Filament\Concerns\TranslatesRelationManagerTitle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

/**
 * Read-only -- rows are written only by DeskUndoService (see DeskUndoPolicy,
 * which forbids create/update/delete here). The same table as the club-wide
 * Desk undos list, without the member column.
 */
class DeskUndosRelationManager extends RelationManager
{
    use TranslatesRelationManagerTitle;

    protected static string $relationship = 'deskUndos';

    protected static ?string $title = 'Desk undos';

    public function table(Table $table): Table
    {
        return DeskUndosTable::configure($table, showMember: false);
    }
}
