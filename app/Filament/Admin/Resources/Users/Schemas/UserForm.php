<?php

namespace App\Filament\Admin\Resources\Users\Schemas;

use App\Enums\DeskCompAccess;
use App\Enums\DeskPermission;
use App\Enums\Role;
use App\Models\Member;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('email')
                    ->label('Email address')
                    ->email()
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->helperText(__('What this person types to sign in. It does not have to be a real inbox.')),
                TextInput::make('contact_email')
                    ->label('Preferred email for communication')
                    ->email()
                    ->maxLength(255)
                    ->helperText(__('Optional — where club email goes instead of the sign-in email. The user can also set this on My account.')),
                Toggle::make('email_opt_in')
                    ->label('Email club communications')
                    ->default(true)
                    ->helperText(__('Off: no club email, such as event summaries; in-app notifications still arrive. The user can also change this on My account.')),
                TextInput::make('password')
                    ->password()
                    ->revealable()
                    // Start as '' not null: the browser turns an empty password box
                    // into '' as the page loads, which made an untouched user page
                    // ask "Leave site?". new-password keeps Chrome from filling in
                    // the signed-in Admin's own password.
                    ->formatStateUsing(fn (): string => '')
                    ->autocomplete('new-password')
                    ->rule(Password::default())
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrateStateUsing(fn ($state) => Hash::make($state))
                    ->dehydrated(fn ($state) => filled($state))
                    ->helperText(__('At least 12 characters with upper and lower case, a number, and a symbol. Leave blank to keep the current password.')),
                Select::make('role')
                    // Not ->options(Role::class) -- that resolves labels via
                    // Role::getLabel() only, which never consults a club's
                    // own per-role alias. See Role::displayLabel().
                    // Only roles you may grant (User::canGrantRole()) --
                    // UserObserver refuses anything else on save regardless.
                    ->options(fn () => collect(Role::cases())
                        ->filter(fn (Role $role): bool => auth()->check() && User::canGrantRole(auth()->user()->role, $role))
                        ->mapWithKeys(fn (Role $role) => [$role->value => $role->displayLabel()])
                        ->all())
                    ->default(Role::Door)
                    ->live()
                    ->required(),
                // Only Door picks this: below it nobody comps, and Manager+
                // always may (User::canCompWith()).
                Select::make('desk_comp_access')
                    ->label('Comp entry at the desk')
                    ->options(DeskCompAccess::class)
                    ->default(DeskCompAccess::DoorAllowedOnly)
                    ->required()
                    ->helperText(__("Which comp reasons this person may use at the Check-In Desk. Door-allowed reasons (Comp Reasons) are open to every Door login. With a Manager's PIN, any other reason needs a Manager to type their desk PIN on the spot; the visit records who approved."))
                    ->visible(fn (Get $get): bool => $get('role') === Role::Door->value || $get('role') === Role::Door),
                // Door only, likewise: Manager+ always has this reach.
                Select::make('desk_undo_access')
                    ->label('Desk Undo for any member')
                    ->options(DeskPermission::class)
                    ->default(DeskPermission::NotAllowed)
                    ->required()
                    ->helperText(__("Whether this person can undo like a Manager on the Desk Undo screen: for any member checked in tonight, and past the undo window — including voiding a paid check-in. Not allowed: only their own last member, within the window. With a Manager's PIN: a Manager types their desk PIN on the spot, and the undo records who approved."))
                    ->visible(fn (Get $get): bool => $get('role') === Role::Door->value || $get('role') === Role::Door),
                Select::make('member_id')
                    ->label('Linked member')
                    ->relationship('member', 'username')
                    ->getOptionLabelFromRecordUsing(fn (Member $record) => Member::pickerLabel($record))
                    ->searchable(Member::searchableColumns())
                    ->preload()
                    ->unique(ignoreRecord: true)
                    ->helperText(__("Optional — connects this login to the member's own record.")),
                Toggle::make('active')
                    ->default(true)
                    ->required(),
                Toggle::make('must_change_password')
                    ->label('Require password change at next login')
                    // On for a new account: whoever created it chose its
                    // password, so its owner should replace it.
                    ->default(true)
                    ->helperText(__('Forces this user to set a new password the next time they sign in, before they can do anything else in the panel — e.g. after a temporary or shared password.')),
            ]);
    }
}
