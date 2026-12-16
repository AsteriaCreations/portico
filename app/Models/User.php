<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\DeskCompAccess;
use App\Enums\DeskPermission;
use App\Enums\Role;
use App\Support\TemporaryPassword;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

#[Fillable(['name', 'email', 'contact_email', 'email_opt_in', 'colorblind_palette', 'password', 'role', 'desk_comp_without_pin', 'desk_undo_without_pin', 'active', 'member_id', 'default_register_id', 'must_change_password'])]
#[Hidden(['password', 'desk_pin', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Mirrors the column default, so a just-created user (not re-read from
     * the database) still counts as opted in to club email.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'email_opt_in' => true,
        'desk_comp_without_pin' => false,
        'desk_undo_without_pin' => false,
    ];

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->active;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'desk_comp_without_pin' => 'boolean',
            'desk_undo_without_pin' => 'boolean',
            'desk_pin' => 'hashed',
            'active' => 'boolean',
            'must_change_password' => 'boolean',
            'email_opt_in' => 'boolean',
            'colorblind_palette' => 'boolean',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function defaultRegister(): BelongsTo
    {
        return $this->belongsTo(Register::class, 'default_register_id');
    }

    public function createdEvents(): HasMany
    {
        return $this->hasMany(Event::class, 'created_by');
    }

    public function recordedSubscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'recorded_by');
    }

    public function checkIns(): HasMany
    {
        return $this->hasMany(Attendance::class, 'checked_in_by');
    }

    public function recordedVouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'recorded_by');
    }

    /**
     * The shift roles (Door, Bar…) this person can be scheduled for.
     */
    public function shiftRoles(): BelongsToMany
    {
        return $this->belongsToMany(ShiftRole::class);
    }

    /**
     * What this person said about each shift on My availability.
     */
    public function shiftAvailabilities(): HasMany
    {
        return $this->hasMany(ShiftAvailability::class);
    }

    /**
     * The shifts this person is scheduled on.
     */
    public function shiftAssignments(): HasMany
    {
        return $this->hasMany(ShiftAssignment::class);
    }

    /**
     * Oversight view of what this staff member has written into the
     * behavior-note audit trail -- "who is entering notes," not "what notes
     * exist on a member" (that's Member::behaviorNotes()). See
     * BehaviorNotesWrittenRelationManager, Admin+ via UserResource.
     */
    public function writtenBehaviorNotes(): HasMany
    {
        return $this->hasMany(AttendanceBehaviorNote::class, 'created_by');
    }

    /**
     * Every change to this login's role, desk access or Active switch, and
     * who made it. Written by UserObserver; see AccessChangesRelationManager.
     */
    public function accessChanges(): HasMany
    {
        return $this->hasMany(UserAccessChange::class);
    }

    /**
     * Which comp reasons this login reaches at the desk: every one for
     * Manager+ or a Door login trusted to comp without a PIN
     * (desk_comp_without_pin), otherwise the club's own setting
     * (membership_settings.desk_comp_access), the same for every Door login.
     */
    public function deskCompAccess(): DeskCompAccess
    {
        if ($this->role->atLeast(Role::Manager) || $this->desk_comp_without_pin) {
            return DeskCompAccess::AnyReason;
        }

        return MembershipSetting::current()->desk_comp_access;
    }

    /**
     * How far this login undoes at the desk, as deskCompAccess() does for
     * comps: Manager+ or a trusted login (desk_undo_without_pin) always may,
     * otherwise the club's setting (membership_settings.desk_undo_access).
     */
    public function deskUndoAccess(): DeskPermission
    {
        if ($this->role->atLeast(Role::Manager) || $this->desk_undo_without_pin) {
            return DeskPermission::Allowed;
        }

        return MembershipSetting::current()->desk_undo_access;
    }

    /**
     * Whether this login may comp an entry with $reason at the desk on its
     * own: Manager+ with any reason, Door with an active door-allowed reason
     * or, under "Any reason" (deskCompAccess()), any active one. The
     * grant-event-comp gate builds on this.
     */
    public function canCompWith(?CompReason $reason): bool
    {
        if ($this->role->atLeast(Role::Manager)) {
            return true;
        }

        return $this->role->atLeast(Role::Door)
            && $reason !== null
            && $reason->active
            && ($reason->door_allowed || $this->deskCompAccess() === DeskCompAccess::AnyReason);
    }

    /**
     * Whether $reason is one this login may use only with a Manager's desk
     * PIN ("Any reason, with a Manager's PIN"): an active reason it couldn't
     * use on its own.
     */
    public function needsApprovalToCompWith(?CompReason $reason): bool
    {
        return $this->role->atLeast(Role::Door)
            && $this->deskCompAccess() === DeskCompAccess::AnyReasonWithApproval
            && $reason !== null
            && $reason->active
            && ! $this->canCompWith($reason);
    }

    /**
     * Whether this login undoes like a Manager on its own: any member, any
     * time tonight (DeskUndoService). Manager+, or Door under "Allowed"
     * (deskUndoAccess()).
     */
    public function hasManagerUndoReach(): bool
    {
        return $this->role->atLeast(Role::Door) && $this->deskUndoAccess() === DeskPermission::Allowed;
    }

    /**
     * Whether this login undoes like a Manager only once a Manager types
     * their desk PIN ("With a Manager's PIN").
     */
    public function mayUndoWithApproval(): bool
    {
        return $this->role->atLeast(Role::Door)
            && $this->deskUndoAccess() === DeskPermission::WithApproval;
    }

    /**
     * Whether this login can approve another's comp or Desk Undo at the
     * desk: an active Manager+ who has set a desk PIN on My account.
     */
    public function canApproveAtDesk(): bool
    {
        return $this->active && $this->role->atLeast(Role::Manager) && $this->desk_pin !== null;
    }

    /**
     * Whether this login can approve another's comp at $event: any desk
     * approver, or -- with showrunner_comp_approval_enabled -- the event's
     * own showrunner (a login linked to the member set as its showrunner)
     * who has set a desk PIN. A showrunner gives up their own payout by
     * approving (ShowrunnerPayoutService counts no comped entry). Never
     * extends to Desk Undo, which stays canApproveAtDesk().
     */
    public function canApproveCompAt(?Event $event): bool
    {
        return $this->canApproveAtDesk() || $this->isShowrunnerApproverFor($event);
    }

    /**
     * The showrunner half of canApproveCompAt().
     */
    public function isShowrunnerApproverFor(?Event $event): bool
    {
        return $event !== null
            && $this->active
            && $this->desk_pin !== null
            && $this->member_id !== null
            && (int) $event->showrunner_id === (int) $this->member_id
            && MembershipSetting::current()->showrunner_comp_approval_enabled;
    }

    /**
     * Whether this login may set a desk PIN on My account: a desk approver's
     * role, or a showrunner of an event still to come while showrunners may
     * approve comps.
     */
    public function maySetDeskPin(): bool
    {
        if ($this->role->atLeast(Role::Manager)) {
            return true;
        }

        return $this->member_id !== null
            && MembershipSetting::current()->showrunner_comp_approval_enabled
            && Event::currentOrFutureQuery()->where('showrunner_id', $this->member_id)->exists();
    }

    /**
     * Who may approve a comp at $event, for the desk's picker: the desk
     * approvers, plus the event's own showrunner when they qualify.
     *
     * @return array<int, string>
     */
    public static function compApproverOptions(?Event $event): array
    {
        $options = self::query()->deskApprovers()->orderBy('name')->pluck('name', 'id')->all();

        if ($event?->showrunner_id && MembershipSetting::current()->showrunner_comp_approval_enabled) {
            self::query()
                ->where('member_id', $event->showrunner_id)
                ->whereNotIn('id', array_keys($options))
                ->get()
                ->filter(fn (self $user): bool => $user->isShowrunnerApproverFor($event))
                ->each(function (self $user) use (&$options): void {
                    $options[$user->id] = __(':name (showrunner)', ['name' => $user->name]);
                });
        }

        return $options;
    }

    /**
     * Active Manager+ logins with a desk PIN, for the desk's approver picker.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDeskApprovers(Builder $query): void
    {
        $query->where('active', true)
            ->whereIn('role', collect(Role::cases())->filter(fn (Role $role): bool => $role->atLeast(Role::Manager))->map->value->all())
            ->whereNotNull('desk_pin');
    }

    /**
     * Replaces this account's password with a random temporary one and
     * returns it, so the admin who reset it can pass it on. The account must
     * choose its own at next sign-in (RequirePasswordChange), and every
     * session it has open now is ended, so a browser left signed in doesn't
     * outlive the reset. UserObserver's rank rule applies to the save.
     */
    public function resetToTemporaryPassword(): string
    {
        $password = TemporaryPassword::generate();

        $this->forceFill(['password' => $password, 'must_change_password' => true])->save();
        $this->endSessions();

        return $password;
    }

    /**
     * Signs this account out everywhere, or everywhere but $exceptSessionId.
     * Only possible with the database session driver, which is the default
     * (config/session.php); with another driver this does nothing.
     */
    public function endSessions(?string $exceptSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $this->getKey())
            ->when($exceptSessionId, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();
    }

    /**
     * Where mail for this account goes. `email` is the sign-in name, and a
     * club may hand out made-up ones (e.g. door1@club.local) that no one
     * reads, so the account's own contact_email (set on My account) wins
     * when there is one.
     */
    public function preferredEmail(): ?string
    {
        return $this->contact_email ?: $this->email;
    }

    /**
     * Where to actually send club email: preferredEmail(), or null when the
     * user has turned email off on My account. In-app notifications (the
     * bell) are unaffected.
     */
    public function mailAddress(): ?string
    {
        return $this->email_opt_in ? $this->preferredEmail() : null;
    }

    /**
     * Laravel's mail channel asks this for the address, so any mail
     * notification follows mailAddress() too, not just EventEndedSummary.
     */
    public function routeNotificationForMail(): ?string
    {
        return $this->mailAddress();
    }

    /**
     * Whether someone holding $actorRole may give an account $role. Normally
     * only up to your own rank. The one exception: while the installation
     * has no active Owner, an Admin may grant Owner -- otherwise an install
     * seeded with only an Admin (or one whose Owners were all deactivated)
     * could never get one back. The same rule backs the Users form's role
     * picker, CreateUser and UserObserver.
     */
    public static function canGrantRole(Role $actorRole, Role $role): bool
    {
        if ($actorRole->atLeast($role)) {
            return true;
        }

        return $role === Role::Owner
            && $actorRole->atLeast(Role::Admin)
            && ! static::query()->where('role', Role::Owner->value)->where('active', true)->exists();
    }

    /**
     * Volunteer+ staff don't pass through check-in the way a patron does,
     * so Attendance says nothing about whether they're in the building --
     * but an unexpired session does. "Signed in" is deliberately defined as
     * "session not yet expired" (sessions.last_activity within
     * config('session.lifetime')), not a separate, shorter activity window
     * -- if Laravel still considers the session valid, the person is still
     * authenticated into the system right now. See ActivePatrons, which
     * notes these staff alongside the checked-in patron roster.
     */
    public static function signedInStaffQuery(): Builder
    {
        $activeSince = now()->subMinutes(config('session.lifetime'))->getTimestamp();

        $staffRoles = collect(Role::cases())
            ->filter(fn (Role $role) => $role->atLeast(Role::Volunteer))
            ->map(fn (Role $role) => $role->value);

        return static::query()
            ->where('active', true)
            ->whereIn('role', $staffRoles)
            ->whereIn('id', DB::table('sessions')
                ->whereNotNull('user_id')
                ->where('last_activity', '>=', $activeSince)
                ->pluck('user_id'));
    }
}
