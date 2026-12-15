<?php

namespace App\Enums;

use BackedEnum;
use Filament\Support\Contracts\HasLabel;

/**
 * The parts of a staff login that decide what it may do, each logged in
 * user_access_changes whenever it changes (UserObserver). The value is the
 * users column. A per-person desk setting added later belongs here too: the
 * log's field column is a plain string, so a new case needs no migration.
 */
enum UserAccessField: string implements HasLabel
{
    case Role = 'role';
    case DeskCompAccess = 'desk_comp_access';
    case DeskUndoAccess = 'desk_undo_access';
    case Active = 'active';

    public function getLabel(): string
    {
        return match ($this) {
            self::Role => __('Role'),
            self::DeskCompAccess => __('Comp entry at the desk'),
            self::DeskUndoAccess => __('Desk Undo for any member'),
            self::Active => __('Active'),
        };
    }

    /**
     * A new account's value that isn't worth a log row: the column default,
     * which every login gets unless someone picks otherwise. Null = always
     * logged (a role is always a choice).
     */
    public function defaultValue(): ?string
    {
        return match ($this) {
            self::Role => null,
            self::DeskCompAccess => DeskCompAccess::DoorAllowedOnly->value,
            self::DeskUndoAccess => DeskPermission::NotAllowed->value,
            self::Active => '1',
        };
    }

    /**
     * A cast attribute value as it's stored in the log: an enum's value, a
     * boolean as '1'/'0'.
     */
    public static function storedValue(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof BackedEnum => (string) $value->value,
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }

    /**
     * A logged value as staff read it: the same label the Users page shows.
     */
    public function displayValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($this) {
            self::Role => Role::tryFrom($value)?->displayLabel(),
            self::DeskCompAccess => DeskCompAccess::tryFrom($value)?->getLabel(),
            self::DeskUndoAccess => DeskPermission::tryFrom($value)?->getLabel(),
            self::Active => $value === '1' ? __('Yes') : __('No'),
        } ?? $value;
    }
}
