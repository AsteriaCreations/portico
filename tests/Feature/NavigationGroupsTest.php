<?php

use App\Enums\Role;
use App\Filament\Admin\Clusters\ClubSetup\ClubSetupCluster;
use App\Filament\Admin\Pages\MyAvailability;
use App\Filament\Admin\Pages\MyShifts;
use App\Filament\Admin\Pages\MyTasks;
use App\Filament\Admin\Pages\ShiftsWorked;
use App\Filament\Admin\Pages\Staffing;
use App\Filament\Admin\Pages\StaffSchedule;
use App\Filament\Admin\Pages\Suggestions;
use App\Filament\Admin\Pages\TaskProposals;
use App\Filament\Admin\Resources\Plans\PlanResource;
use App\Filament\Admin\Resources\RoleTasks\RoleTaskResource;
use App\Filament\Admin\Resources\ShiftRoles\ShiftRoleResource;
use App\Filament\Admin\Resources\TaskAreas\TaskAreaResource;
use App\Models\MembershipSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('each staff member\'s own pages sit in My work and the scheduling setup in Staff admin', function () {
    foreach ([MyShifts::class, MyTasks::class, MyAvailability::class, Suggestions::class] as $page) {
        expect($page::getNavigationGroup())->toBe('My work');
    }

    foreach ([Staffing::class, StaffSchedule::class, ShiftsWorked::class, TaskProposals::class, RoleTaskResource::class, ShiftRoleResource::class, TaskAreaResource::class] as $page) {
        expect($page::getNavigationGroup())->toBe('Staff admin');
    }
});

test('an Owner\'s rail shows My work open and Staff admin collapsed', function () {
    MembershipSetting::current()->update(['staff_scheduling_enabled' => true, 'suggestions_enabled' => true]);
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Owner]));

    $this->get('/admin')->assertSuccessful()->assertSee('My work')->assertSee('Staff admin');

    $groups = collect(Filament::getNavigation())->keyBy(fn (NavigationGroup $group): ?string => $group->getLabel());

    expect($groups->keys()->all())->not->toContain('Staff')
        ->and($groups['My work']->isCollapsed())->toBeFalse()
        ->and($groups['Staff admin']->isCollapsed())->toBeTrue()
        ->and($groups['Staff admin']->getItems())->toHaveCount(7);
});

test('the setup catalogs share one Club setup entry under System, with their own side menu', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Owner]));

    $this->get('/admin')->assertSuccessful();

    $groups = collect(Filament::getNavigation())->keyBy(fn (NavigationGroup $group): ?string => $group->getLabel());
    $systemItems = collect($groups['System']->getItems())->map(fn ($item): string => $item->getLabel());

    expect($groups->keys()->all())->not->toContain('Desk & Money')
        ->not->toContain('Members & Events')
        ->and($systemItems->first())->toBe('Club setup')
        ->and($systemItems)->not->toContain('Subscription Plans');

    // The cluster's own page sends them to the first catalog in its menu.
    $this->get('/admin/club-setup')->assertRedirect(PlanResource::getUrl());

    $this->get(PlanResource::getUrl())
        ->assertSuccessful()
        ->assertSeeInOrder(['Desk &amp; Money', 'Subscription Plans', 'Registers', 'Members &amp; Events', 'Categories', 'Showrunner Payout Tiers'], false);
});

test('Club setup is hidden from a role that can open none of the catalogs', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Volunteer]));

    expect(ClubSetupCluster::shouldRegisterNavigation())->toBeFalse();
});

test('an old catalog address redirects to its new place under Club setup', function () {
    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Manager]));

    $this->get('/admin/plans')->assertRedirect('/admin/club-setup/plans');
    $this->get('/admin/payment-methods/create')->assertRedirect('/admin/club-setup/payment-methods/create');
    $this->get('/admin/members')->assertSuccessful();
});
