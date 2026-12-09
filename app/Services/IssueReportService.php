<?php

namespace App\Services;

use App\Enums\IssueReportKind;
use App\Enums\IssueReportStatus;
use App\Enums\Role;
use App\Filament\Admin\Resources\IssueReports\IssueReportResource;
use App\Models\Event;
use App\Models\EventPriceBand;
use App\Models\IssueReport;
use App\Models\IssueReportStatusChange;
use App\Models\IssueReportVote;
use App\Models\Member;
use App\Models\MembershipSetting;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification as LaravelNotification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * "Report a problem": saves what the Check-In Desk is showing so a fault can
 * be reproduced later, with every personal detail left out. The snapshot is
 * built from an allow-list -- a field is copied only because it is named
 * here -- so a column added to members later never leaks into it by default.
 *
 * Left out: names, username, email, member number, date of birth (an age in
 * whole years stands in), notes, and the ban and watchlist reasons (the
 * AdmissionDecision's $reason). A member is a keyed pseudonym (memberRef()):
 * the same member always gets the same one, so two reports about one person
 * line up, but only this installation's APP_KEY can match it back
 * (findMemberByRef()).
 *
 * "Suggest an improvement" (suggest()) writes the same kind of row from the
 * user menu on any page, with a much smaller snapshot: which page, which
 * role, when. Manager+ moves either kind through IssueReportStatus
 * (changeStatus()), and the sender hears about each change.
 */
class IssueReportService
{
    /**
     * pricingData keys copied as they are. Anything not named here, or in
     * deskSelections(), is dropped and listed by name only.
     */
    private const SAFE_SELECTION_KEYS = ['add_on_ids', 'comp_entry', 'comp_reason_id', 'apply_voucher', 'voucher_amount'];

    /**
     * @param  array<string, mixed>  $pricingData  the desk's live choices (CheckIn::$pricingData)
     * @param  array<string, mixed>  $desk  page-only state: training mode, register, check-in closed, Due
     */
    public function reportFromDesk(
        User $staff,
        string $note,
        ?Member $member,
        ?Event $event,
        array $pricingData,
        ?PriceBreakdown $livePrice,
        array $desk,
        ?EventPriceBand $priceBand = null,
    ): IssueReport {
        $snapshot = [
            'page' => 'check-in',
            'captured_at' => now()->toIso8601String(),
            'timezone' => config('app.timezone'),
            'schema_version' => DB::table('migrations')->max('migration'),
            'staff_role' => $staff->role->value,
            'desk' => $desk,
            'selections' => $this->deskSelections($pricingData),
            'event' => $event ? $this->eventSnapshot($event) : null,
            'member' => $member ? $this->memberSnapshot($member, $event) : null,
            'admission' => $member && $event ? $this->admissionSnapshot($member, $event) : null,
            // A tiered event can't be priced until the desk picks a tier.
            'price_before_choices' => $member && $event && ($priceBand || ! $event->hasPriceBands()) ? $this->priceSnapshot(app(PricingService::class)->price($member, $event, $priceBand)) : null,
            'price_with_choices' => $livePrice ? $this->priceSnapshot($livePrice) : null,
            'existing_visit' => $member && $event ? $this->existingVisitSnapshot($member, $event) : null,
            'capacity' => [
                'occupancy_today' => app(CapacityService::class)->occupancy(today()),
                'capacity' => app(CapacityService::class)->capacity(),
            ],
            'settings' => $this->settingsSnapshot(),
        ];

        $report = IssueReport::create([
            'page' => 'check-in',
            'note' => $this->scrubNote($note, $member),
            'snapshot' => $snapshot,
            'reported_by' => $staff->id,
        ]);

        $this->notifyManagers($report, $staff);

        return $report;
    }

    /**
     * "Suggest an improvement" from the user menu, open to every signed-in
     * role. $url is the page it was sent from (the browser's Referer); only
     * its path is kept, with every number in it swapped for {id}, so a
     * member's edit page doesn't name the member.
     */
    public function suggest(User $staff, string $note, ?string $url): IssueReport
    {
        $path = $this->pagePath($url);

        // "admin/members/{id}/edit" -> "members"; the panel root is "dashboard".
        $segments = explode('/', $path);

        if ($segments[0] === Filament::getPanel('admin')->getPath()) {
            array_shift($segments);
        }

        $page = Str::limit($segments[0] ?? '' ?: 'dashboard', 37);

        $report = IssueReport::create([
            'page' => $page,
            'kind' => IssueReportKind::Suggestion,
            'note' => $note,
            'snapshot' => [
                'page' => $page,
                'path' => $path,
                'captured_at' => now()->toIso8601String(),
                'timezone' => config('app.timezone'),
                'schema_version' => DB::table('migrations')->max('migration'),
                'staff_role' => $staff->role->value,
            ],
            'reported_by' => $staff->id,
        ]);

        $this->notifyManagers($report, $staff);

        return $report;
    }

    /**
     * Manager+ moves a report or suggestion to $status: a new
     * IssueReportStatusChange row, never an edit. The sender gets a bell when
     * the status really changes (setting the same one again only adds a
     * note), unless they set it themselves.
     */
    public function changeStatus(IssueReport $report, User $manager, IssueReportStatus $status, ?string $note = null): IssueReportStatusChange
    {
        $previous = $report->status();

        $change = $report->statusChanges()->create([
            'status' => $status,
            'note' => filled($note) ? $note : null,
            'changed_by' => $manager->id,
        ]);

        $report->unsetRelation('latestStatusChange');

        $sender = $report->reportedBy;

        if ($status !== $previous && $sender && $sender->active && $sender->isNot($manager)) {
            $what = $report->kind === IssueReportKind::Suggestion
                ? __('Your suggestion #:id is now :status', ['id' => $report->id, 'status' => $status->getLabel()])
                : __('Your problem report #:id is now :status', ['id' => $report->id, 'status' => $status->getLabel()]);

            $notification = Notification::make()
                ->title($what)
                ->body(filled($note) ? Str::limit($note, 200) : Str::limit($report->note, 120));

            // sendNow(), not ->sendToDatabase(): this app runs no queue worker.
            LaravelNotification::sendNow($sender, $notification->toDatabase());
        }

        return $change;
    }

    /**
     * A +1 on a suggestion from the Suggestions page ($up true), or taking
     * it back ($up false). Only suggestions, never your own, and only with
     * the vote-on-suggestions gate; problem reports carry a snapshot and stay
     * Manager+.
     *
     * @throws ValidationException when the vote isn't allowed
     */
    public function vote(User $user, IssueReport $report, bool $up): void
    {
        $refuse = fn (string $message) => throw ValidationException::withMessages(['vote' => $message]);

        if (! Gate::forUser($user)->allows('vote-on-suggestions') || $report->kind !== IssueReportKind::Suggestion) {
            $refuse(__('You can\'t vote on this.'));
        }

        if ($report->reported_by === $user->id) {
            $refuse(__('You can\'t vote on your own suggestion.'));
        }

        if (! $up) {
            IssueReportVote::where('issue_report_id', $report->id)->where('user_id', $user->id)->delete();

            return;
        }

        IssueReportVote::firstOrCreate(['issue_report_id' => $report->id, 'user_id' => $user->id]);
    }

    /**
     * The path of the page a suggestion came from, with numbers swapped for
     * {id} and the query string dropped. "unknown" when there is no URL.
     */
    private function pagePath(?string $url): string
    {
        $path = trim((string) parse_url((string) $url, PHP_URL_PATH), '/');

        if ($path === '') {
            return 'unknown';
        }

        return Str::limit((string) preg_replace('#(?<=/|^)\d+(?=/|$)#', '{id}', $path), 200, '');
    }

    /**
     * Whether this installation has a repository and token to post to
     * (config/services.php "github_issues"). Without both, there is no
     * "Post to GitHub" button.
     */
    public function canPostToGitHub(): bool
    {
        return filled(config('services.github_issues.repo')) && filled(config('services.github_issues.token'));
    }

    /**
     * Opens a GitHub issue for the report and stamps its URL, once. Only
     * ever started by a Manager+ who has read the report (ViewIssueReport),
     * so a name typed into the note never leaves the box unread; $note is
     * the wording they chose to send, the stored note is left as it was.
     *
     * @throws RuntimeException when GitHub can't be reached or refuses it
     */
    public function postToGitHub(IssueReport $report, User $poster, string $title, string $note): string
    {
        if ($report->posted_url !== null) {
            return $report->posted_url;
        }

        if (! $this->canPostToGitHub()) {
            throw new RuntimeException(__('Posting to GitHub is not set up on this installation.'));
        }

        if ($report->kind === IssueReportKind::Suggestion) {
            // A suggestion's snapshot is only page/role/time, all in this line.
            $body = implode("\n\n", [
                '**Suggestion:** '.$note,
                "Suggestion #{$report->id} from the {$report->page} page, {$report->created_at->toIso8601String()}, sent by a {$report->snapshot['staff_role']} login.",
            ]);
        } else {
            $json = (string) json_encode($report->snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            // GitHub refuses an issue body over 65,536 characters.
            if (mb_strlen($json) > 60000) {
                $json = mb_substr($json, 0, 60000)."\n… (cut short; the full snapshot is issue report #{$report->id} on the box)";
            }

            $body = implode("\n\n", [
                '**What went wrong:** '.$note,
                "Issue report #{$report->id} from the {$report->page} page, {$report->created_at->toIso8601String()}, reported by a {$report->snapshot['staff_role']} login.",
                "```json\n{$json}\n```",
            ]);
        }

        try {
            $response = Http::withToken((string) config('services.github_issues.token'))
                ->acceptJson()
                ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
                ->timeout(15)
                ->post('https://api.github.com/repos/'.config('services.github_issues.repo').'/issues', [
                    'title' => $title,
                    'body' => $body,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Could not reach GitHub. Check the box is connected to the internet and try again.'));
        }

        if (! $response->successful() || blank($response->json('html_url'))) {
            throw new RuntimeException(__('GitHub refused the issue (:status). Check the repository name and that the token can create issues on it.', ['status' => $response->status()]));
        }

        $report->update([
            'posted_url' => $response->json('html_url'),
            'posted_at' => now(),
            'posted_by' => $poster->id,
        ]);

        return $report->posted_url;
    }

    /**
     * A bell for every active Manager+ (the people who can read reports)
     * except whoever sent it.
     */
    private function notifyManagers(IssueReport $report, User $staff): void
    {
        $managers = User::query()
            ->where('active', true)
            ->whereIn('role', [Role::Manager, Role::Admin, Role::Owner])
            ->whereKeyNot($staff->id)
            ->get();

        if ($managers->isEmpty()) {
            return;
        }

        $notification = Notification::make()
            ->title($report->kind === IssueReportKind::Suggestion
                ? __('Suggestion (#:id)', ['id' => $report->id])
                : __('Problem reported from the desk (#:id)', ['id' => $report->id]))
            ->body(Str::limit($report->note, 120))
            ->actions([
                Action::make('view')
                    ->label(__('View'))
                    ->url(IssueReportResource::getUrl('view', ['record' => $report]))
                    ->markAsRead(),
            ]);

        // sendNow(), not ->sendToDatabase(): this app runs no queue worker.
        LaravelNotification::sendNow($managers, $notification->toDatabase());
    }

    /**
     * A stable, non-reversible stand-in for a member id: an HMAC keyed on
     * APP_KEY, so it can't be guessed from the id alone.
     */
    public function memberRef(int $memberId): string
    {
        return 'm_'.substr(hash_hmac('sha256', 'member:'.$memberId, (string) config('app.key')), 0, 16);
    }

    /**
     * The member a pseudonym stands for, on this installation only. Hashes
     * every member id in turn -- a club-sized roster is a few thousand
     * HMACs, well under a second.
     */
    public function findMemberByRef(string $ref): ?Member
    {
        foreach (Member::query()->pluck('id') as $id) {
            if (hash_equals($this->memberRef($id), $ref)) {
                return Member::find($id);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $pricingData
     * @return array<string, mixed>
     */
    private function deskSelections(array $pricingData): array
    {
        $kept = [];
        $dropped = [];

        foreach ($pricingData as $key => $value) {
            if (in_array($key, self::SAFE_SELECTION_KEYS, true) || str_starts_with($key, 'subscription_')) {
                $kept[$key] = $value;
            } elseif ($key === 'voucher_payer_id') {
                $kept[$key] = filled($value) ? $this->memberRef((int) $value) : null;
            } elseif ($key === 'voucher_reason') {
                $kept['voucher_reason_filled'] = filled($value);
            } else {
                $dropped[] = $key;
            }
        }

        if ($dropped !== []) {
            $kept['_left_out'] = $dropped;
        }

        return $kept;
    }

    /**
     * @return array<string, mixed>
     */
    private function eventSnapshot(Event $event): array
    {
        return [
            'id' => $event->id,
            'name' => $event->name,
            'type' => $event->eventType?->name,
            'event_date' => $event->event_date?->toDateString(),
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            'checkin_closes_at' => $event->checkin_closes_at?->toIso8601String(),
            'entry_fee' => $event->entry_fee,
            'comped_entry_fee' => $event->comped_entry_fee,
            'subscriptions_apply' => $event->subscriptions_apply,
            'pool_fee' => $event->pool_fee,
            'door_prepay_enabled' => (bool) $event->door_prepay_enabled,
            'has_showrunner' => $event->showrunner_id !== null,
            'has_host' => $event->host_id !== null,
            'is_currently_active' => $event->isCurrentlyActive(),
            'is_check_in_closed' => $event->isCheckInClosed(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function memberSnapshot(Member $member, ?Event $event): array
    {
        $coveredMonth = ($event?->event_date ?? today())->copy()->startOfMonth();

        return [
            'ref' => $this->memberRef($member->id),
            'category' => $member->category?->name,
            'age_years' => $member->dob ? (int) floor($member->dob->diffInYears($event?->event_date ?? today())) : null,
            'has_dob' => $member->dob !== null,
            'is_active' => (bool) $member->is_active,
            'has_email' => filled($member->email),
            'has_sponsor' => $member->sponsor_id !== null,
            'sponsor_ref' => $member->sponsor_id ? $this->memberRef($member->sponsor_id) : null,
            'is_event_host' => $event && $event->host_id === $member->id,
            'is_event_showrunner' => $event && $event->showrunner_id === $member->id,
            'subscription_eligible_flag' => (bool) $member->subscription_eligible,
            'eligibility_attendance_count' => $member->eligibilityAttendanceCount(),
            'is_subscription_eligible' => $member->isSubscriptionEligible(),
            'is_first_visit' => $member->isFirstVisit(),
            'is_on_probation' => $member->isOnProbation(),
            'has_probation_override' => $member->probation_override_start !== null,
            'on_watchlist' => (bool) $member->on_watchlist,
            'is_on_watchlist_probation' => $member->isOnWatchlistProbation(),
            'is_banned_flag' => (bool) $member->is_banned,
            'banned_until' => $member->banned_until?->toDateString(),
            'is_currently_banned' => $member->isCurrentlyBanned(),
            'has_ban_exception_for_event' => $event ? $member->hasBanExceptionFor($event) : null,
            'missing_paperwork' => (bool) $member->missing_paperwork,
            'is_deceased' => (bool) $member->is_deceased,
            'voucher_balance' => $member->voucherBalance(),
            'has_used_one_time_method' => $member->hasUsedOneTimeMethod(),
            'subscriptions_for_event_month' => $member->subscriptions()
                ->whereDate('covered_month', $coveredMonth)
                ->with('addOn')
                ->get()
                ->map(fn ($subscription): array => [
                    'add_on' => $subscription->addOn?->name,
                    'amount_paid' => $subscription->amount_paid,
                    'voucher_coverage' => $subscription->voucher_coverage,
                    'comp_source' => $subscription->comp_source,
                    'payment_method' => $subscription->payment_method,
                ])
                ->all(),
        ];
    }

    /**
     * The outcome and the message staff saw, never $reason: that is the
     * ban or watchlist reason itself.
     *
     * @return array<string, mixed>
     */
    private function admissionSnapshot(Member $member, Event $event): array
    {
        $decision = app(AdmissionPolicy::class)->decide($member, $event);

        return [
            'outcome' => $decision->outcome->value,
            'message' => $decision->message,
            'had_reason' => filled($decision->reason),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function priceSnapshot(PriceBreakdown $breakdown): array
    {
        return [
            'entry_fee_cents' => $breakdown->entryFeeCents,
            'entry_coverage_cents' => $breakdown->entryCoverageCents,
            'entry_covered_by' => $breakdown->entryCoveredBy->value,
            'voucher_coverage_cents' => $breakdown->voucherCoverageCents,
            'amount_paid_cents' => $breakdown->amountPaidCents,
            'add_on_lines' => array_map(fn (AddOnPriceLine $line): array => [
                'add_on' => $line->addOn->name,
                'fee_cents' => $line->feeCents,
                'coverage_cents' => $line->coverageCents,
                'covered_by' => $line->coveredBy->value,
            ], $breakdown->addOnLines),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function existingVisitSnapshot(Member $member, Event $event): ?array
    {
        $visit = $member->attendance()->where('event_id', $event->id)->first();

        if (! $visit) {
            return null;
        }

        return [
            'checked_in_at' => $visit->checked_in_at?->toIso8601String(),
            'departed_at' => $visit->departed_at?->toIso8601String(),
            'entry_fee' => $visit->entry_fee,
            'entry_coverage' => $visit->entry_coverage,
            'entry_covered_by' => $visit->entry_covered_by,
            'voucher_coverage' => $visit->voucher_coverage,
            'amount_paid' => $visit->amount_paid,
            'payment_method' => $visit->payment_method,
            'is_comped' => $visit->comp_reason_id !== null,
        ];
    }

    /**
     * Every on/off flag and number from Feature Flags and Membership
     * Settings. Free text (house policy wording, the club's name, the
     * deploy task) is left out.
     *
     * @return array<string, bool|int|float>
     */
    private function settingsSnapshot(): array
    {
        return collect(MembershipSetting::current()->attributesToArray())
            ->filter(fn (mixed $value): bool => is_bool($value) || is_int($value) || is_float($value))
            ->except(['id'])
            ->all();
    }

    /**
     * Staff are asked not to type names, but in case they do: the selected
     * member's own identifiers become "[member]".
     */
    private function scrubNote(string $note, ?Member $member): string
    {
        if (! $member) {
            return $note;
        }

        $identifiers = collect([
            $member->email, $member->username, $member->preferred_name,
            $member->first_name, $member->last_name, $member->member_number,
        ])
            ->filter(fn (mixed $value): bool => filled($value) && mb_strlen((string) $value) >= 3)
            ->map(fn (mixed $value): string => (string) $value)
            ->sortByDesc(fn (string $value): int => mb_strlen($value))
            ->values();

        foreach ($identifiers as $identifier) {
            $note = (string) preg_replace('/\b'.preg_quote($identifier, '/').'\b/iu', '[member]', $note);
        }

        return $note;
    }
}
