<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class UserAccessChangePolicy extends RoleGatedPolicy
{
    // view/viewAny: Admin+, who manage user accounts.
    protected Role $minimumRole = Role::Admin;

    // Append-only audit trail: no edit or delete path for anyone, ever. Rows
    // are written only by UserObserver, never through a form.
    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Model $model): bool
    {
        return false;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
