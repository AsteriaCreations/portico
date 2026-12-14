<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\MyAvailability;
use App\Filament\Admin\Pages\MyShifts;
use App\Filament\Admin\Pages\MyTasks;
use App\Filament\Admin\Pages\ShiftsWorked;
use App\Filament\Admin\Pages\Staffing;
use App\Filament\Admin\Pages\StaffSchedule;
use App\Filament\Admin\Pages\Suggestions;
use App\Filament\Admin\Pages\TaskProposals;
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
