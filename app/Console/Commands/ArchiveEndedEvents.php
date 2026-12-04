<?php

namespace App\Console\Commands;

use App\Models\CommandRun;
use App\Models\Event;
use App\Models\MembershipSetting;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Archives events that ended more than auto_archive_events_after_days ago
 * (default 30), as the system user, so the events list keeps to what's
 * current without anyone tidying it by hand. The wait matters: archiving
 * makes an event's tabs read-only, and the weeks after an event are when
 * late corrections, visit removals and comp approvals happen. An event with
 * no ends_at counts from the end of its event_date. Never touches an event
 * that hasn't ended. Archived events still count in every report, and
 * Unarchive puts one back. Run daily from Windows Task Scheduler; does
 * nothing while the auto_archive_events flag is off.
 */
#[Signature('events:archive-ended')]
#[Description('Archive events that ended more than the configured number of days ago.')]
class ArchiveEndedEvents extends Command
{
    public function handle(): int
    {
        $settings = MembershipSetting::current();

        if (! $settings->auto_archive_events) {
            $this->info('Auto-archive is off (Feature Flags).');

            return self::SUCCESS;
        }

        $systemEmail = config('membership.system_user_email');
        $systemUser = User::where('email', $systemEmail)->first();

        if (! $systemUser) {
            $this->error("The system user ({$systemEmail}) was not found — run the database seeder first.");
            CommandRun::recordFailure('events:archive-ended', 'system user not found');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($settings->auto_archive_events_after_days);

        $events = Event::query()
            ->whereNull('archived_at')
            ->where(fn ($query) => $query
                ->where(fn ($timed) => $timed->whereNotNull('ends_at')->where('ends_at', '<', $cutoff))
                ->orWhere(fn ($dated) => $dated->whereNull('ends_at')->whereDate('event_date', '<', $cutoff->toDateString())))
            ->get();

        foreach ($events as $event) {
            $event->archive($systemUser);
        }

        $this->info("Archived: {$events->count()}");
        CommandRun::recordSuccess('events:archive-ended');

        return self::SUCCESS;
    }
}
