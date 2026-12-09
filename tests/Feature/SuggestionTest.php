<?php

use App\Enums\IssueReportKind;
use App\Enums\IssueReportStatus;
use App\Enums\Role;
use App\Filament\Admin\Resources\IssueReports\Pages\ListIssueReports;
use App\Filament\Admin\Resources\IssueReports\Pages\ViewIssueReport;
use App\Models\IssueReport;
use App\Models\IssueReportStatusChange;
use App\Models\MembershipSetting;
use App\Models\User;
use App\Services\IssueReportService;
use Filament\Facades\Filament;
use Filament\Livewire\Topbar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * "Suggest an improvement" in the user menu (IssueReportService::suggest())
 * and Manager+ statuses on every report (changeStatus()). Flag
 * suggestions_enabled.
 */
/**
 * The Topbar has no named schema for callAction(data:), so fill the mounted
 * action's data directly.
 */
function sendSuggestion(string $note): Testable
{
    return Livewire::test(Topbar::class)
        ->mountAction('suggestImprovement')
        ->set('mountedActions.0.data.note', $note)
        ->callMountedAction();
}

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    $this->manager = User::factory()->create(['active' => true, 'role' => Role::Manager]);
});

test('suggestions are off by default and the menu item is hidden and refused', function () {
    expect(MembershipSetting::current()->suggestions_enabled)->toBeFalse();

    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Door]));

    // A hidden user-menu item is never cached on the Topbar, so it can't be mounted.
    Livewire::test(Topbar::class)->assertActionDoesNotExist('suggestImprovement');

    expect(IssueReport::count())->toBe(0);
});

test('every role, Showrunner included, can send a suggestion', function (Role $role) {
    MembershipSetting::current()->update(['suggestions_enabled' => true]);
    $staff = User::factory()->create(['active' => true, 'role' => $role]);
    $this->actingAs($staff);

    sendSuggestion('A shortcut to tonight\'s event')->assertHasNoErrors();

    $report = IssueReport::sole();

    expect($report->kind)->toBe(IssueReportKind::Suggestion)
        ->and($report->reported_by)->toBe($staff->id)
        ->and($report->note)->toBe('A shortcut to tonight\'s event')
        ->and($report->status())->toBe(IssueReportStatus::New)
        ->and($report->snapshot['staff_role'])->toBe($role->value);
})->with([Role::Showrunner, Role::Volunteer, Role::Door, Role::Owner]);

test('a note is required', function () {
    MembershipSetting::current()->update(['suggestions_enabled' => true]);
    $this->actingAs($this->manager);

    sendSuggestion('')->assertHasActionErrors(['note' => 'required']);
});

test('the snapshot keeps only the page path, with ids and the query string left out', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);

    $report = app(IssueReportService::class)->suggest($door, 'Idea', 'https://club.test/admin/members/123/edit?tab=notes');

    expect($report->page)->toBe('members')
        ->and($report->snapshot)->toHaveKeys(['page', 'path', 'captured_at', 'timezone', 'schema_version', 'staff_role'])
        ->and(array_keys($report->snapshot))->toHaveCount(6)
        ->and($report->snapshot['path'])->toBe('admin/members/{id}/edit')
        ->and(json_encode($report->snapshot))->not->toContain('123')
        ->and(app(IssueReportService::class)->suggest($door, 'Idea', null)->snapshot['path'])->toBe('unknown')
        ->and(app(IssueReportService::class)->suggest($door, 'Idea', 'https://club.test/admin')->page)->toBe('dashboard');
});

test('a suggestion bells every other active Manager+, not the sender', function () {
    $owner = User::factory()->create(['active' => true, 'role' => Role::Owner]);
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);

    app(IssueReportService::class)->suggest($owner, 'Idea', null);

    expect($this->manager->notifications()->count())->toBe(1)
        ->and($this->manager->notifications()->first()->data['title'])->toContain('Suggestion')
        ->and($owner->notifications()->count())->toBe(0)
        ->and($door->notifications()->count())->toBe(0);
});

test('a Manager changes the status and the sender is told, once per real change', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $report = app(IssueReportService::class)->suggest($door, 'Idea', null);
    $this->actingAs($this->manager);

    Livewire::test(ViewIssueReport::class, ['record' => $report->getKey()])
        ->callAction('changeStatus', data: ['status' => IssueReportStatus::Planned->value, 'note' => 'Next month'])
        ->assertHasNoActionErrors();

    expect($report->refresh()->status())->toBe(IssueReportStatus::Planned)
        ->and($door->notifications()->count())->toBe(1)
        ->and($door->notifications()->first()->data['title'])->toContain('Planned')
        ->and($door->notifications()->first()->data['body'])->toBe('Next month');

    // The same status again adds a history row but no second bell.
    app(IssueReportService::class)->changeStatus($report, $this->manager, IssueReportStatus::Planned, 'Still planned');

    expect(IssueReportStatusChange::count())->toBe(2)
        ->and($door->notifications()->count())->toBe(1);
});

test('statuses apply to desk problem reports too', function () {
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $report = IssueReport::factory()->create(['reported_by' => $door->id]);

    expect($report->kind)->toBe(IssueReportKind::Problem)
        ->and($report->status())->toBe(IssueReportStatus::New);

    app(IssueReportService::class)->changeStatus($report, $this->manager, IssueReportStatus::Done);

    expect($report->refresh()->status())->toBe(IssueReportStatus::Done)
        ->and($door->notifications()->first()->data['title'])->toContain('problem report');
});

test('Door cannot change a status and nobody can edit the history', function () {
    $report = IssueReport::factory()->create();
    $door = User::factory()->create(['active' => true, 'role' => Role::Door]);
    $owner = User::factory()->create(['active' => true, 'role' => Role::Owner]);

    $change = app(IssueReportService::class)->changeStatus($report, $this->manager, IssueReportStatus::Considering);

    expect($door->can('changeStatus', $report))->toBeFalse()
        ->and($this->manager->can('changeStatus', $report))->toBeTrue()
        ->and($owner->can('update', $change))->toBeFalse()
        ->and($owner->can('delete', $change))->toBeFalse()
        ->and($owner->can('create', IssueReportStatusChange::class))->toBeFalse();
});

test('the inbox shows open items by default', function () {
    $open = IssueReport::factory()->suggestion()->create();
    $done = IssueReport::factory()->create();
    $dropped = IssueReport::factory()->suggestion()->create();
    app(IssueReportService::class)->changeStatus($done, $this->manager, IssueReportStatus::Done);
    app(IssueReportService::class)->changeStatus($dropped, $this->manager, IssueReportStatus::NotDoing);
    // Reopened: its latest row is open again.
    $reopened = IssueReport::factory()->create();
    app(IssueReportService::class)->changeStatus($reopened, $this->manager, IssueReportStatus::Done);
    app(IssueReportService::class)->changeStatus($reopened, $this->manager, IssueReportStatus::Considering);

    $this->actingAs($this->manager);

    Livewire::test(ListIssueReports::class)
        ->assertCanSeeTableRecords([$open, $reopened])
        ->assertCanNotSeeTableRecords([$done, $dropped])
        ->filterTable('open', false)
        ->assertCanSeeTableRecords([$done, $dropped])
        ->assertCanNotSeeTableRecords([$open, $reopened]);
});

test('posting a suggestion to GitHub sends the note without a JSON block', function () {
    config(['services.github_issues.repo' => 'example/club', 'services.github_issues.token' => 'test-token']);
    Http::fake(['api.github.com/*' => Http::response(['html_url' => 'https://github.com/example/club/issues/8'], 201)]);

    $report = app(IssueReportService::class)->suggest($this->manager, 'Bigger buttons', null);

    app(IssueReportService::class)->postToGitHub($report, $this->manager, 'Suggestion: Bigger buttons', 'Bigger buttons');

    Http::assertSent(fn ($request): bool => str_contains($request['body'], '**Suggestion:** Bigger buttons')
        && ! str_contains($request['body'], '```json'));
});
