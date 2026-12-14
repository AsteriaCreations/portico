<?php

namespace App\Filament\Admin\Resources\Skills;

use App\Filament\Admin\Resources\Skills\Pages\CreateSkill;
use App\Filament\Admin\Resources\Skills\Pages\EditSkill;
use App\Filament\Admin\Resources\Skills\Pages\ListSkills;
use App\Filament\Admin\Resources\Skills\Schemas\SkillForm;
use App\Filament\Admin\Resources\Skills\Tables\SkillsTable;
use App\Filament\Concerns\InClubSetup;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Models\Skill;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class SkillResource extends Resource
{
    use InClubSetup;
    use TranslatesResourceLabels;

    protected static ?string $model = Skill::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAcademicCap;

    protected static string|UnitEnum|null $navigationGroup = 'Members & Events';

    protected static ?int $navigationSort = 13;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return SkillForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SkillsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSkills::route('/'),
            'create' => CreateSkill::route('/create'),
            'edit' => EditSkill::route('/{record}/edit'),
        ];
    }
}
