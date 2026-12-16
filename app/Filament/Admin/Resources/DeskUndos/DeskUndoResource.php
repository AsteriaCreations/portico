<?php

namespace App\Filament\Admin\Resources\DeskUndos;

use App\Filament\Admin\Resources\DeskUndos\Pages\ListDeskUndos;
use App\Filament\Admin\Resources\DeskUndos\Tables\DeskUndosTable;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Models\DeskUndo;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

// List only: an undo is written only by the Desk Undo screen via
// DeskUndoService, never a generic Filament form (see DeskUndoPolicy --
// view is Manager+, create/update/delete are hard-false for everyone).
class DeskUndoResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = DeskUndo::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Records';

    // After Issue reports (7). Listed even with desk_undo_enabled off: a
    // flag never hides data already collected.
    protected static ?int $navigationSort = 8;

    public static function table(Table $table): Table
    {
        return DeskUndosTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeskUndos::route('/'),
        ];
    }
}
