<?php

namespace App\Providers;

use App\Enums\Role;
use App\Models\AttendanceBehaviorNote;
use App\Models\CompReason;
use App\Models\Event as EventModel;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\User;
use App\Observers\CompReasonObserver;
use App\Observers\MemberObserver;
use App\Observers\UserObserver;
use App\Services\BehaviorNoteRetractionService;
use App\Services\EventTimelineService;
use App\Services\RoleTaskService;
use App\Services\ShiftAvailabilityService;
use App\Services\ShiftScheduleService;
use App\Services\ShiftWorkService;
use App\Services\StaffLoginCheckInService;
use App\Support\TrainingMode;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Per request: only the desk in training mode turns it on.
        $this->app->scoped(TrainingMode::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Staff logins are the keys to check-in, payments, and member PII, so
        // hold every set/reset password to a real strength bar. No
        // ->uncompromised() (HIBP) check: the target deployment is a LAN box
        // with no guaranteed outbound internet, where that rule fails open
        // silently -- worse than not claiming the check at all.
        Password::defaults(fn (): Password => Password::min(12)->mixedCase()->numbers()->symbols());

        // The kiosk's endpoints (routes/kiosk.php): generous for a door
        // queue scanning one code every couple of seconds, low enough to stop
        // anyone guessing codes. Counted per endpoint, so the tablet's
        // show-code poll never eats into the scans' budget. The limit is
        // membership_settings.kiosk_requests_per_minute (default 30, never
        // below 30, so the poll's 20 a minute always fits).
        RateLimiter::for('kiosk', fn (Request $request): Limit => Limit::perMinute(MembershipSetting::current()->kiosk_requests_per_minute)->by($request->ip().'|'.$request->path()));

        // A linked login checks its member in on sign-in when
        // staff_login_checkin_enabled is on. A failure there must never stop
        // the sign-in, so it is reported and the sign-in goes on.
        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            try {
                app(StaffLoginCheckInService::class)->handle($event->user);
            } catch (Throwable $exception) {
                report($exception);
            }

            // Signing in during a scheduled shift marks it worked.
            try {
                $shifts = app(ShiftWorkService::class)->recordSignIn($event->user);

                if ($shifts->isNotEmpty()) {
                    FilamentNotification::make()
                        ->title(__('Checked in for your shift'))
                        ->body($shifts->map(fn ($slot): string => $slot->displayName())->implode(', '))
                        ->success()
                        ->send();
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        Gate::define('view-sensitive-member-fields', fn (User $user): bool => $user->role->atLeast(Role::Manager));

        // Manager and Owner, not Admin — the deliberate exception to the
        // nested role model. Owner sits above Admin in atLeast() but still
        // needs this explicit allow-list since Admin is excluded in between.
        // See docs/BLUEPRINT.md "Monthly Manager Subscription perk".
        Gate::define('grant-manager-subscription-perk', fn (User $user): bool => in_array($user->role, [Role::Manager, Role::Owner], true)
            && MembershipSetting::current()->manager_perk_enabled);

        // Manager+ comps with any reason. Door may comp with an active reason
        // an Admin marked door_allowed (e.g. "Brought donation items"), or
        // with any active one when its comp access allows it
        // (User::canCompWith()) -- under "with a Manager's PIN" only once
        // DeskApprovalService has checked that Manager's PIN and passed them
        // here as $approver. A forged payload naming any other reason -- or
        // none -- is still ignored. Callers pass the chosen reason:
        // Gate::allows('grant-event-comp', [$reason]). The approver may also
        // be $event's own showrunner (User::canApproveCompAt()).
        Gate::define('grant-event-comp', fn (User $user, ?CompReason $reason = null, ?User $approver = null, ?EventModel $event = null): bool => $user->canCompWith($reason)
            || ($user->needsApprovalToCompWith($reason) && $approver !== null && $approver->canApproveCompAt($event)));

        // A fixed amount off entry at check-in (App\Models\DoorDiscount,
        // e.g. a food donation). Anyone who checks people in may apply one.
        Gate::define('apply-door-discount', fn (User $user): bool => $user->role->atLeast(Role::Door));

        // Who may mark a comp reason door_allowed, i.e. delegate a comp to
        // Door. Above the Manager+ floor of the rest of the reason form,
        // enforced on every save path by CompReasonObserver.
        Gate::define('manage-door-comp-reasons', fn (User $user): bool => $user->role->atLeast(Role::Admin));

        // Same-night "convert entry to subscription" -- see
        // App\Services\EntryCorrectionService. Its own gate rather than a
        // bare Manager+ check, same idiom as grant-event-comp.
        Gate::define('correct-entry-payment', fn (User $user): bool => $user->role->atLeast(Role::Manager));

        // Stronger than MemberResource's own Manager+ policy floor -- a
        // Manager can edit everything else on the form, but only Admin+ can
        // associate a skill with a member. See MemberForm's skills field,
        // hidden (and, per Filament's own saveRelationships() guard on
        // isHidden(), not synced) for anyone below this.
        Gate::define('assign-member-skills', fn (User $user): bool => $user->role->atLeast(Role::Admin));

        Gate::define('record-departures', fn (User $user): bool => $user->role->atLeast(Role::Volunteer));

        // Distinct from record-departures and from each other despite
        // sharing both a role floor and a page (ActivePatrons) -- same
        // idiom as grant-event-comp being its own gate rather than
        // overloading a general Manager+ check. The flag is baked directly
        // into each gate (same shape as grant-manager-subscription-perk
        // below) since both actions are standalone -- their entire purpose
        // is the flagged feature, so a forged call gets a hard 403 via the
        // existing abort_unless(Gate::allows(...)) in each action closure,
        // not a silent no-op.
        Gate::define('manage-visit-notes', fn (User $user): bool => $user->role->atLeast(Role::Volunteer)
            && MembershipSetting::current()->visit_notes_enabled);

        Gate::define('manage-behavior-notes', fn (User $user): bool => $user->role->atLeast(Role::Volunteer)
            && MembershipSetting::current()->behavior_notes_enabled);

        // An event's run of show: its own showrunner while it's current or
        // upcoming, Admin+ for any event. The rule (flag included) lives in
        // EventTimelineService, which re-checks it on every write.
        Gate::define('edit-event-timeline', fn (User $user, EventModel $event): bool => app(EventTimelineService::class)->canEdit($user, $event));

        // Taking back one behavior note: Manager+ for any note, the author
        // for their own. The rule (incl. the feature flag) lives in
        // BehaviorNoteRetractionService so the gate and the write agree.
        Gate::define('retract-behavior-note', fn (User $user, AttendanceBehaviorNote $note): bool => app(BehaviorNoteRetractionService::class)->refusalReason($note, $user) === null);

        // Owner-only, not Manager+ like the rest of MembershipSettings --
        // the panel's displayed name is club identity, not an operational
        // tunable. Ordinary atLeast() monotonicity (Owner already outranks
        // everyone), unlike grant-manager-subscription-perk's allow-list.
        Gate::define('manage-org-name', fn (User $user): bool => $user->role->atLeast(Role::Owner));

        // The House Policy wording on the desk's status bar is a club-level
        // call, so Managers can read it on Membership Settings but not change it.
        Gate::define('manage-house-policy', fn (User $user): bool => $user->role->atLeast(Role::Admin));

        // How far Door logins reach at the desk (comps, Desk Undo) on
        // Membership Settings: Admin+, as the per-person Users page settings
        // it replaced were. Managers read it.
        Gate::define('manage-desk-access', fn (User $user): bool => $user->role->atLeast(Role::Admin));

        // Taking anyone off the watchlist is the Owner's call -- Manager+ can
        // still put someone on it and set/change its review date. Enforced on
        // every save path by MemberObserver, and re-checked by EditMember's
        // review action. See Member::resolveWatchlistReview().
        Gate::define('resolve-watchlist', fn (User $user): bool => $user->role->atLeast(Role::Owner));

        // Wiping every member and event (OperationalDataReset) is the
        // Owner's call alone; the Technical page hosts it for Admin+ but
        // shows and re-checks this gate.
        Gate::define('reset-operational-data', fn (User $user): bool => $user->role->atLeast(Role::Owner));

        // Manager+ always; Door too once the club turns on
        // door_username_rename_enabled. Either way the rename is logged by
        // MemberObserver. Re-checked server-side by the shared
        // RenamesMemberUsername action on both the Member edit page and the
        // Check-In Desk.
        Gate::define('rename-member-username', fn (User $user): bool => $user->role->atLeast(Role::Manager)
            || ($user->role->atLeast(Role::Door) && MembershipSetting::current()->door_username_rename_enabled));

        // Same shape for the desk's "Change preferred name": Manager+
        // always (they can edit it on the member page anyway), Door once the
        // club turns on door_preferred_name_change_enabled. Not logged, like
        // the member page. Re-checked server-side in
        // CheckIn::changePreferredNameAction().
        Gate::define('change-member-preferred-name', fn (User $user): bool => $user->role->atLeast(Role::Manager)
            || ($user->role->atLeast(Role::Door) && MembershipSetting::current()->door_preferred_name_change_enabled));

        // Door+ once the club turns on desk_refunds_enabled; the window and
        // the rest of the rules are DeskRefundService::refusalReason().
        Gate::define('refund-visit-at-desk', fn (User $user): bool => $user->role->atLeast(Role::Door)
            && MembershipSetting::current()->desk_refunds_enabled);

        // The Desk Undo screen: Door+ for their own last member, Manager+ for
        // any member tonight, once the club turns on desk_undo_enabled. A
        // Door login's undo access (User::deskUndoAccess()) can give it the
        // Manager reach, on its own or with a Manager's PIN (asked for by
        // DeskUndoService when used). The rest of the rules are DeskUndoService.
        Gate::define('undo-desk-activity', fn (User $user): bool => $user->role->atLeast(Role::Door)
            && MembershipSetting::current()->desk_undo_enabled);
        Gate::define('undo-desk-activity-any-member', fn (User $user): bool => ($user->hasManagerUndoReach() || $user->mayUndoWithApproval())
            && MembershipSetting::current()->desk_undo_enabled);

        // Door+, no flag: fix the method on tonight's paid visit, amount
        // unchanged. The rest of the rules are
        // PaymentMethodCorrectionService::refusalReason(); re-checked in
        // CorrectsPaymentMethodAtDesk.
        Gate::define('correct-visit-payment-method', fn (User $user): bool => $user->role->atLeast(Role::Door));

        // Door+ once the club turns on private_rentals_enabled: book a room
        // for a member's private rental at the desk. Re-checked server-side
        // in BooksPrivateRentals; who may be booked for is
        // PrivateRentalService::refusalFor().
        Gate::define('book-private-rental', fn (User $user): bool => $user->role->atLeast(Role::Door)
            && MembershipSetting::current()->private_rentals_enabled);

        // Manager+: cancel a paid booking and give the money back. Re-checked
        // in BooksPrivateRentals::refundPrivateRentalAction().
        Gate::define('refund-private-rental', fn (User $user): bool => $user->role->atLeast(Role::Manager)
            && MembershipSetting::current()->private_rentals_enabled);

        // Door+ once the club turns on auctions_enabled: record lot winners,
        // check out a bidder, print bidder signs. Re-checked in every action
        // closure; AuctionService re-checks the flag and the event.
        Gate::define('run-auction', fn (User $user): bool => $user->role->atLeast(Role::Door)
            && MembershipSetting::current()->auctions_enabled);

        // Manager+: give back an auction checkout's money and leave its lots
        // unpaid again (AuctionService::reverseCheckout()).
        Gate::define('reverse-auction-checkout', fn (User $user): bool => $user->role->atLeast(Role::Manager)
            && MembershipSetting::current()->auctions_enabled);

        // Door+ once the club turns on kiosk_checkin_enabled: show or print a
        // member's kiosk QR code. Same "role + flag baked into the gate"
        // shape as manage-visit-notes; re-checked server-side by
        // ShowsKioskQrCode and the printable card route.
        Gate::define('manage-kiosk-token', fn (User $user): bool => $user->role->atLeast(Role::Door)
            && MembershipSetting::current()->kiosk_checkin_enabled);

        // Replacing a code makes the member's old card stop working (a lost
        // card), so it's Manager+, from the member's page only.
        Gate::define('replace-kiosk-token', fn (User $user): bool => $user->role->atLeast(Role::Manager)
            && MembershipSetting::current()->kiosk_checkin_enabled);

        // Issuing the kiosk tablet's device secret is an infra/setup step, so
        // Admin+, like events and user accounts. Re-checked server-side by
        // FeatureFlags::setUpKioskDeviceAction().
        Gate::define('set-up-kiosk-device', fn (User $user): bool => $user->role->atLeast(Role::Admin)
            && MembershipSetting::current()->kiosk_checkin_enabled);

        // Sending a member's code to the kiosk tablet for them to photograph:
        // whoever may show the code at the desk, once the club turns this on.
        // Re-checked server-side by ShowsKioskQrCode.
        Gate::define('show-kiosk-code-on-kiosk', fn (User $user): bool => $user->role->atLeast(Role::Door)
            && MembershipSetting::current()->kiosk_checkin_enabled
            && MembershipSetting::current()->kiosk_show_code_enabled);

        // Emailing every subscriber at once is a mass mailing in the club's
        // name, so Manager+ (Door can still email one member from the desk).
        Gate::define('email-kiosk-codes', fn (User $user): bool => $user->role->atLeast(Role::Manager)
            && MembershipSetting::current()->kiosk_checkin_enabled);

        Gate::define('work-role-tasks', fn (User $user): bool => app(RoleTaskService::class)->canUseTasks($user));

        Gate::define('build-staff-schedule', fn (User $user): bool => $user->role->atLeast(Role::Admin) && MembershipSetting::current()->staff_scheduling_enabled);

        // The Suggestions page: read and +1 other staff's suggestions. Sending
        // one (the user menu) is open to every role; Showrunner stays out of
        // everything else. See IssueReportService::vote().
        Gate::define('vote-on-suggestions', fn (User $user): bool => $user->role->atLeast(Role::Volunteer) && MembershipSetting::current()->suggestions_enabled);

        Gate::define('record-shifts-worked', fn (User $user): bool => $user->role->atLeast(Role::Manager) && MembershipSetting::current()->staff_scheduling_enabled);

        // For staff who don't use the app yet. See ShiftAvailabilityService.
        Gate::define('enter-staff-availability', fn (User $user): bool => $user->role->atLeast(Role::Manager) && MembershipSetting::current()->staff_scheduling_enabled);

        // Anyone who has a shift role, is on a shift, or builds the schedule.
        Gate::define('view-staff-schedule', fn (User $user): bool => app(ShiftScheduleService::class)->canViewSchedule($user));

        // Any role: what matters is having a shift role to answer for. See
        // ShiftAvailabilityService.
        Gate::define('give-shift-availability', fn (User $user): bool => app(ShiftAvailabilityService::class)->canGiveAvailability($user));

        // Same "role + flag(s) baked into the gate itself" shape as
        // manage-visit-notes/manage-behavior-notes above -- triggerDeployAction()
        // on App\Filament\Admin\Pages\UpstreamUpdates is a standalone action
        // whose entire purpose is this feature, so a forged call gets a hard
        // 403 via abort_unless(Gate::allows(...)), not a silent no-op. Same
        // role floor as the rest of that page (Admin+) -- deliberately not
        // stricter, unlike manage-org-name. Also requires upstream_check_enabled
        // since this only makes sense once that's already configured, and a
        // configured deploy_task_name since an unconfigured fork has nothing
        // to run. See App\Services\DeployTrigger.
        Gate::define('trigger-deploy', fn (User $user): bool => $user->role->atLeast(Role::Admin)
            && MembershipSetting::current()->upstream_check_enabled
            && MembershipSetting::current()->deploy_trigger_enabled
            && filled(MembershipSetting::current()->deploy_task_name));

        // Panel-wide default so every Filament ->money() table column (there
        // are ~30 of them across Resources/RelationManagers) picks up the
        // club-configured currency without touching each one individually --
        // ->money() itself already falls back to $table->getDefaultCurrency()
        // when no explicit currency is passed. Hand-formatted money strings
        // (Analytics widgets, the check-in desk's live totals) don't go
        // through a Table at all -- see MembershipSetting::formatMoney().
        Table::configureUsing(fn (Table $table): Table => $table->defaultCurrency(fn (): string => MembershipSetting::current()->currency));

        // Every form field, table column, filter, and action label -- whether
        // set with ->label('...') or derived from the attribute name ("first_name"
        // -> "First name") -- is looked up in the translator, English text as the
        // key. Set once here so no resource has to remember ->translateLabel();
        // an untranslated label just falls back to its English text.
        Field::configureUsing(fn (Field $field): Field => $field->translateLabel());
        Column::configureUsing(fn (Column $column): Column => $column->translateLabel());
        BaseFilter::configureUsing(fn (BaseFilter $filter): BaseFilter => $filter->translateLabel());
        Action::configureUsing(fn (Action $action): Action => $action->translateLabel());

        CompReason::observe(CompReasonObserver::class);
        Member::observe(MemberObserver::class);
        User::observe(UserObserver::class);
    }
}
