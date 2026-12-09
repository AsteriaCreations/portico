<?php

use App\Enums\IssueReportStatus;
use App\Enums\Role;
use App\Filament\Admin\Pages\Suggestions;
use App\Filament\Admin\Resources\IssueReports\Pages\ListIssueReports;
use App\Models\IssueReport;
use App\Models\IssueReportVote;
use App\Models\MembershipSetting;
use App\Models\User;
use App\Services\IssueReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * The Suggestions page: Volunteer+ reads suggestions (never problem reports,
 * never who sent them) and +1s them (IssueReportService::vote()). Behind
 * suggestions_enabled, via the vote-on-suggestions gate.
 */
beforeEach(function () {
    MembershipSetting::current()->update(['suggestions_enabled' => true]);
    $this->volunteer = User::factory()->create(['active' => true, 'role' => Role::Volunteer]);
    $this->sender = User::factory()->create(['active' => true, 'role' => Role::Door, 'name' => 'Sender Person']);
    $this->manager = User::factory()->create(['active' => true, 'role' => Role::Manager]);
    $this->suggestion = IssueReport::factory()->suggestion()->create(['reported_by' => $this->sender->id, 'note' => 'Bigger buttons']);
});

test('Volunteer+ can open Suggestions, Showrunner cannot, and nobody can with the flag off', function () {
    $this->actingAs($this->volunteer)->get(Suggestions::getUrl())->assertOk();

    $showrunner = User::factory()->create(['active' => true, 'role' => Role::Showrunner]);
    $this->actingAs($showrunner)->get(Suggestions::getUrl())->assertForbidden();

    MembershipSetting::current()->update(['suggestions_enabled' => false]);
    $this->actingAs($this->volunteer)->get(Suggestions::getUrl())->assertForbidden();
});

test('the page lists suggestions only, without who sent them', function () {
    $problem = IssueReport::factory()->create(['reported_by' => $this->sender->id]);
    $this->actingAs($this->volunteer);

    Livewire::test(Suggestions::class)
        ->assertCanSeeTableRecords([$this->suggestion])
        ->assertCanNotSeeTableRecords([$problem])
        ->assertDontSee('Sender Person');
});

test('+1 adds a vote, pressing it again takes it back', function () {
    $this->actingAs($this->volunteer);

    Livewire::test(Suggestions::class)->callTableAction('vote', $this->suggestion);
    expect($this->suggestion->votes()->where('user_id', $this->volunteer->id)->count())->toBe(1);

    Livewire::test(Suggestions::class)->callTableAction('vote', $this->suggestion);
    expect($this->suggestion->votes()->count())->toBe(0);
});

test('a vote is one per person', function () {
    $service = app(IssueReportService::class);
    $service->vote($this->volunteer, $this->suggestion, true);
    $service->vote($this->volunteer, $this->suggestion, true);

    expect(IssueReportVote::count())->toBe(1);
});

test('nobody votes on their own suggestion, and the button is hidden for it', function () {
    expect(fn () => app(IssueReportService::class)->vote($this->sender, $this->suggestion, true))
        ->toThrow(ValidationException::class);

    $this->actingAs($this->sender);
    Livewire::test(Suggestions::class)->assertTableActionHidden('vote', $this->suggestion);

    expect(IssueReportVote::count())->toBe(0);
});

test('a problem report, a Showrunner or the flag off are all refused by the service', function () {
    $problem = IssueReport::factory()->create(['reported_by' => $this->sender->id]);
    $showrunner = User::factory()->create(['active' => true, 'role' => Role::Showrunner]);

    expect(fn () => app(IssueReportService::class)->vote($this->volunteer, $problem, true))->toThrow(ValidationException::class)
        ->and(fn () => app(IssueReportService::class)->vote($showrunner, $this->suggestion, true))->toThrow(ValidationException::class);

    MembershipSetting::current()->update(['suggestions_enabled' => false]);

    expect(fn () => app(IssueReportService::class)->vote($this->volunteer, $this->suggestion, true))->toThrow(ValidationException::class)
        ->and(IssueReportVote::count())->toBe(0);
});

test('most votes first, open ones by default, with the manager note shown', function () {
    $popular = IssueReport::factory()->suggestion()->create(['reported_by' => $this->sender->id]);
    $done = IssueReport::factory()->suggestion()->create(['reported_by' => $this->sender->id]);
    $service = app(IssueReportService::class);
    $service->vote($this->volunteer, $popular, true);
    $service->vote($this->manager, $popular, true);
    $service->vote($this->volunteer, $this->suggestion, true);
    $service->changeStatus($done, $this->manager, IssueReportStatus::Done);
    $service->changeStatus($this->suggestion, $this->manager, IssueReportStatus::Planned, 'Next month');

    $this->actingAs($this->volunteer);

    Livewire::test(Suggestions::class)
        ->assertCanSeeTableRecords([$popular, $this->suggestion], inOrder: true)
        ->assertCanNotSeeTableRecords([$done])
        ->assertSee('Next month');
});

test('the Manager inbox shows the vote count', function () {
    app(IssueReportService::class)->vote($this->volunteer, $this->suggestion, true);
    $this->actingAs($this->manager);

    Livewire::test(ListIssueReports::class)
        ->assertTableColumnStateSet('votes_count', 1, $this->suggestion);
});
