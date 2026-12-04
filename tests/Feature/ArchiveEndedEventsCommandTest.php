<?php

use App\Enums\Role;
use App\Models\Attendance;
use App\Models\CommandRun;
use App\Models\Event;
use App\Models\MembershipSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    MembershipSetting::current()->update(['auto_archive_events' => true, 'auto_archive_events_after_days' => 30]);
    $this->systemUser = User::factory()->create(['email' => config('membership.system_user_email'), 'active' => false, 'role' => Role::Admin]);
    $this->travelTo(now()->setTime(12, 0));
});

function eventEndedDaysAgo(int $days): Event
{
    $end = now()->subDays($days);

    return Event::factory()->create([
        'event_date' => $end->toDateString(),
        'starts_at' => $end->copy()->subHours(4),
        'ends_at' => $end,
    ]);
}

test('an event that ended longer ago than the setting is archived by the system user', function () {
    $event = eventEndedDaysAgo(31);
    Attendance::factory()->for($event)->create(['checked_in_at' => $event->starts_at]);

    $this->artisan('events:archive-ended')->assertSuccessful();

    $event->refresh();
    expect($event->isArchived())->toBeTrue()
        ->and($event->archived_by)->toBe($this->systemUser->id)
        ->and($event->attendance()->count())->toBe(1)
        ->and(CommandRun::firstWhere('command', 'events:archive-ended')?->last_success_at)->not->toBeNull();
});

test('an event still inside the wait is left alone, and the setting moves the line', function () {
    $event = eventEndedDaysAgo(10);

    $this->artisan('events:archive-ended')->assertSuccessful();
    expect($event->fresh()->isArchived())->toBeFalse();

    MembershipSetting::current()->update(['auto_archive_events_after_days' => 7]);
    $this->artisan('events:archive-ended')->assertSuccessful();
    expect($event->fresh()->isArchived())->toBeTrue();
});

test('upcoming and running events are never archived', function () {
    $upcoming = Event::factory()->create(['event_date' => today()->addDays(5), 'starts_at' => today()->addDays(5)->setTime(20, 0), 'ends_at' => today()->addDays(6)->setTime(2, 0)]);
    $running = Event::factory()->create(['event_date' => today(), 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(3)]);

    $this->artisan('events:archive-ended')->assertSuccessful();

    expect($upcoming->fresh()->isArchived())->toBeFalse()
        ->and($running->fresh()->isArchived())->toBeFalse();
});

test('an event with no end time counts from its date', function () {
    $old = Event::factory()->create(['event_date' => today()->subDays(31), 'starts_at' => null, 'ends_at' => null]);
    $recent = Event::factory()->create(['event_date' => today()->subDays(29), 'starts_at' => null, 'ends_at' => null]);

    $this->artisan('events:archive-ended')->assertSuccessful();

    expect($old->fresh()->isArchived())->toBeTrue()
        ->and($recent->fresh()->isArchived())->toBeFalse();
});

test('an event someone already archived keeps who archived it and when', function () {
    $admin = User::factory()->create(['role' => Role::Admin]);
    $event = eventEndedDaysAgo(60);
    $event->archive($admin);
    $archivedAt = $event->fresh()->archived_at;

    $this->travel(1)->hours();
    $this->artisan('events:archive-ended')->assertSuccessful();

    $event->refresh();
    expect($event->archived_by)->toBe($admin->id)
        ->and($event->archived_at->equalTo($archivedAt))->toBeTrue();
});

test('nothing is archived while the flag is off', function () {
    MembershipSetting::current()->update(['auto_archive_events' => false]);
    $event = eventEndedDaysAgo(90);

    $this->artisan('events:archive-ended')->assertSuccessful();

    expect($event->fresh()->isArchived())->toBeFalse();
});

test('it fails without archiving anything when the system user is missing', function () {
    $this->systemUser->delete();
    $event = eventEndedDaysAgo(90);

    $this->artisan('events:archive-ended')->assertFailed();

    expect($event->fresh()->isArchived())->toBeFalse();
});

test('the ended-event summary still goes out for an event archived after it ended', function () {
    Mail::fake();
    User::factory()->create(['role' => Role::Owner, 'active' => true]);
    $event = eventEndedDaysAgo(31);

    $this->artisan('events:archive-ended')->assertSuccessful();
    $this->artisan('events:notify-ended')->assertSuccessful();

    expect($event->fresh()->ended_notification_sent_at)->not->toBeNull();
});
