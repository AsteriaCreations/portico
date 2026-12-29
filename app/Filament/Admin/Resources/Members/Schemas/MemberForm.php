<?php

namespace App\Filament\Admin\Resources\Members\Schemas;

use App\Models\Member;
use App\Models\MembershipSetting;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;

class MemberForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Identity'))
                    ->columns(2)
                    ->components([
                        TextInput::make('member_number')
                            ->numeric()
                            ->default(null)
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder(__('Assigned automatically'))
                            ->helperText(__('System-assigned on create. Only fixable via a direct database edit, e.g. for a legacy-import correction.')),
                        TextInput::make('username')
                            ->required()
                            // Free to set on create, but locked once a member
                            // exists -- renames go through the audited
                            // "Rename username" header action instead, which
                            // checks for a duplicate and logs who/when/from/to
                            // (members change their chosen name periodically).
                            ->disabled(fn (?Member $record): bool => (bool) $record)
                            ->dehydrated(fn (?Member $record): bool => ! $record)
                            ->helperText(fn (?Member $record): ?string => $record
                                ? __('Use the "Rename username" button above to change this.')
                                : null),
                        TextInput::make('preferred_name')
                            ->default(null),
                        TextInput::make('first_name')
                            ->default(null),
                        TextInput::make('last_name')
                            ->default(null),
                        TextInput::make('email')
                            ->label('Email address')
                            ->email()
                            ->default(null),
                        Toggle::make('email_opt_in')
                            ->label('OK to email (bulk list)')
                            ->helperText(__('Included in the Members list\'s bulk email export when on and an email address is set.')),
                    ]),
                Section::make(__('Membership'))
                    ->columns(2)
                    ->components([
                        Select::make('category_id')
                            ->relationship('category', 'name')
                            ->required(),
                        Select::make('sponsor_id')
                            ->label('Sponsor (for a Guest)')
                            ->relationship('sponsor', 'username')
                            ->searchable()
                            ->helperText(__('The member responsible for this guest, if this record is a Guest.')),
                        DatePicker::make('date_vetted'),
                        TextInput::make('prior_visits')
                            ->label('Visits before these records')
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText(__('Visits this member made before the club started using this system, e.g. from an old spreadsheet. Any at all means they have been before: no first-visit badge or exception, and no probation. They count toward subscription eligibility unless Membership Settings sets a window.')),
                        DatePicker::make('dob'),
                        // Signed paperwork/waiver dates live in the
                        // "Paperwork & waivers" relation manager now, one
                        // row per signing (a renewable waiver like the Pool
                        // Waiver needs a history, not a single field).
                        // Matches the column's DB default -- a new member is
                        // active unless someone deliberately says otherwise.
                        Toggle::make('is_active')
                            ->default(true)
                            ->required(),
                        Toggle::make('subscription_eligible')
                            ->label('Subscription eligible (manual override)')
                            ->required(),
                    ]),
                Section::make(__('Status flags'))
                    ->columns(2)
                    ->components([
                        // Only an Owner can switch this off (resolve-watchlist).
                        // Locked here for everyone else; MemberObserver
                        // enforces it on every save path regardless.
                        Toggle::make('on_watchlist')
                            ->live()
                            ->required()
                            ->disabled(fn (?Member $record): bool => (bool) $record?->on_watchlist && Gate::denies('resolve-watchlist'))
                            ->helperText(fn (?Member $record): ?string => $record?->on_watchlist && Gate::denies('resolve-watchlist')
                                ? __('Only an Owner can take a member off the watchlist.')
                                : null),
                        TextInput::make('watchlist_reason')
                            ->required(fn (Get $get): bool => (bool) $get('on_watchlist'))
                            ->default(null),
                        DatePicker::make('watchlist_review_on')
                            ->label('Watchlist review date')
                            ->helperText(__('When an Owner should decide whether this member comes off the watchlist. Leave blank to keep them on indefinitely.'))
                            ->visible(fn (Get $get): bool => (bool) $get('on_watchlist')),
                        Placeholder::make('watchlist_probation')
                            ->label('Watchlist probation')
                            ->content(fn (?Member $record): string => __('Until :date', ['date' => $record->watchlistProbationEndsOn()->isoFormat('ll')]))
                            ->visible(fn (?Member $record): bool => (bool) $record?->isOnWatchlistProbation()),
                        Toggle::make('is_banned')
                            ->live()
                            ->required(),
                        TextInput::make('ban_reason')
                            ->required(fn (Get $get): bool => (bool) $get('is_banned'))
                            ->default(null),
                        DatePicker::make('banned_until')
                            ->label('Suspended until')
                            ->helperText(__('Leave blank for a permanent ban. Set a date to make this a suspension that lifts on its own — no one has to remember to manually un-ban.'))
                            ->visible(fn (Get $get): bool => (bool) $get('is_banned') && MembershipSetting::current()->suspensions_enabled),
                        DatePicker::make('probation_override_start')
                            ->label('Probation start override')
                            ->helperText(__('Leave blank to start probation on the member\'s first entry. On probation for :days days from whichever date applies — reporting-only, never affects admission.', ['days' => MembershipSetting::current()->probation_period_days])),
                        Toggle::make('missing_paperwork')
                            ->required(),
                        Toggle::make('is_deceased')
                            ->required(),
                        // Shown while private rentals are on, or whenever it's
                        // already set: a flag never hides collected data.
                        Toggle::make('rentals_blocked')
                            ->label(__('No private rentals'))
                            ->helperText(__('Stops the Check-In Desk booking a private room rental for this member.'))
                            ->live()
                            ->visible(fn (?Member $record): bool => MembershipSetting::current()->private_rentals_enabled || (bool) $record?->rentals_blocked),
                        TextInput::make('rentals_blocked_reason')
                            ->label(__('No private rentals reason'))
                            ->required(fn (Get $get): bool => (bool) $get('rentals_blocked'))
                            ->visible(fn (Get $get): bool => (bool) $get('rentals_blocked'))
                            ->default(null),
                        TextInput::make('hospitality_note')
                            ->default(null),
                    ]),
                Section::make(__('Notes'))
                    ->columns(2)
                    ->components([
                        TextInput::make('desk_note')
                            ->label(__('Desk note'))
                            ->maxLength(255)
                            ->helperText(__('Shown to everyone at the Check-In Desk, Door included, whenever this member is picked. Keep anything sensitive in Notes below.')),
                        DatePicker::make('desk_note_until')
                            ->label(__('Show desk note until'))
                            ->helperText(__('The last day the desk shows it. Leave blank to show it until someone clears it.')),
                        Textarea::make('notes')
                            ->default(null)
                            ->columnSpanFull(),
                    ]),
                Section::make(__('Skills'))
                    ->visible(fn (): bool => Gate::allows('assign-member-skills'))
                    ->components([
                        Select::make('skills')
                            ->label('')
                            ->relationship('skills', 'name')
                            ->multiple()
                            ->preload()
                            // The Section's ->visible() above only controls
                            // rendering -- Filament's saveRelationships()
                            // checks isHidden() on this component itself,
                            // not an ancestor's, so the gate must be
                            // repeated here to actually stop the sync for
                            // anyone below Admin (matches "never trust
                            // visibility alone" elsewhere in this app).
                            ->visible(fn (): bool => Gate::allows('assign-member-skills'))
                            ->helperText(__('Admin+ only.')),
                    ]),
            ]);
    }
}
