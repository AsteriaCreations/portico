<?php

use App\Enums\Role;
use App\Enums\UserAccessField;
use App\Filament\Admin\Resources\Users\Pages\CreateUser;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Admin\Resources\Users\RelationManagers\AccessChangesRelationManager;
use App\Models\User;
use App\Models\UserAccessChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['active' => true, 'role' => Role::Admin]);
    $this->door = User::factory()->create(['active' => true, 'role' => Role::Door]);
});

test('changing a login\'s role, desk access and Active switch on the Users page logs one row each, with who and from/to', function () {
    $this->actingAs($this->admin);

    Livewire::test(EditUser::class, ['record' => $this->door->getRouteKey()])
        ->fillForm([
            'desk_comp_without_pin' => true,
            'desk_undo_without_pin' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->fillForm(['role' => Role::Manager->value, 'active' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    $rows = UserAccessChange::where('user_id', $this->door->id)->get()->keyBy(fn ($row) => $row->field->value);

    expect($rows)->toHaveCount(4)
        ->and($rows->every(fn ($row) => $row->changed_by === $this->admin->id))->toBeTrue()
        ->and([$rows['desk_comp_without_pin']->old_value, $rows['desk_comp_without_pin']->new_value])->toBe(['0', '1'])
        ->and([$rows['desk_undo_without_pin']->old_value, $rows['desk_undo_without_pin']->new_value])->toBe(['0', '1'])
        ->and([$rows['role']->old_value, $rows['role']->new_value])->toBe(['door', 'manager'])
        ->and([$rows['active']->old_value, $rows['active']->new_value])->toBe(['1', '0']);
});

test('a save that changes no access field, or a change the observer refuses, logs nothing', function () {
    $owner = User::factory()->create(['active' => true, 'role' => Role::Owner]);
    $this->actingAs($this->admin);

    $this->door->update(['name' => 'Renamed']);
    expect(fn () => $owner->update(['role' => Role::Door]))->toThrow(ValidationException::class);

    expect(UserAccessChange::count())->toBe(0);
});

test('creating an account logs its role, and any access beyond the defaults', function () {
    $this->actingAs($this->admin);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'New Door',
            'email' => 'new-door@example.test',
            'password' => 'Correct-Horse-9!',
            'role' => Role::Door->value,
            'desk_comp_without_pin' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = User::where('email', 'new-door@example.test')->sole();

    expect($created->accessChanges()->get()->map(fn ($row) => [$row->field, $row->old_value, $row->new_value])->sortBy(fn ($row) => $row[0]->value)->values()->all())
        ->toBe([
            [UserAccessField::DeskCompWithoutPin, null, '1'],
            [UserAccessField::Role, null, 'door'],
        ]);
});

test('a console write (no signed-in user) logs nothing', function () {
    $this->door->update(['role' => Role::Manager, 'active' => false]);
    User::factory()->create(['role' => Role::Admin]);

    expect(UserAccessChange::count())->toBe(0);
});

test('the log is append-only, and only Admin+ can see it', function () {
    $row = UserAccessChange::factory()->create(['user_id' => $this->door->id, 'changed_by' => $this->admin->id]);
    $manager = User::factory()->create(['active' => true, 'role' => Role::Manager]);
    $owner = User::factory()->create(['active' => true, 'role' => Role::Owner]);

    expect($this->admin->can('viewAny', UserAccessChange::class))->toBeTrue()
        ->and($manager->can('viewAny', UserAccessChange::class))->toBeFalse()
        ->and($owner->can('create', UserAccessChange::class))->toBeFalse()
        ->and($owner->can('update', $row))->toBeFalse()
        ->and($owner->can('delete', $row))->toBeFalse()
        ->and($owner->can('deleteAny', UserAccessChange::class))->toBeFalse();
});

test('the user\'s page lists the changes with readable labels', function () {
    $this->actingAs($this->admin);
    UserAccessChange::factory()->create([
        'user_id' => $this->door->id,
        'field' => UserAccessField::DeskUndoAccess,
        'old_value' => 'not_allowed',
        'new_value' => 'with_approval',
        'changed_by' => $this->admin->id,
    ]);

    Livewire::test(AccessChangesRelationManager::class, ['ownerRecord' => $this->door, 'pageClass' => EditUser::class])
        ->assertSuccessful()
        ->assertSee('Desk Undo for any member')
        ->assertSee('Not allowed')
        ->assertSee("With a Manager's PIN")
        ->assertSee($this->admin->name);
});

test('rows logged before the per-person settings were retired still read', function () {
    $row = UserAccessChange::factory()->create([
        'user_id' => $this->door->id,
        'changed_by' => $this->admin->id,
        'field' => UserAccessField::DeskCompAccess,
        'old_value' => 'door_allowed_only',
        'new_value' => 'with_approval',
    ]);

    expect($row->fresh()->field->getLabel())->toBe('Comp entry at the desk')
        ->and($row->field->displayValue('with_approval'))->toBe("Any reason, with a Manager's PIN")
        ->and($row->field->isCurrent())->toBeFalse();
});
