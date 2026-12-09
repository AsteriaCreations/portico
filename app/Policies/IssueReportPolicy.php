<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class IssueReportPolicy extends RoleGatedPolicy
{
    // view/viewAny: Manager+ can read and copy the snapshots.
    protected Role $minimumRole = Role::Manager;

    // Append-only: no edit or delete path for anyone, ever. Rows are written
    // only by IssueReportService (the desk's "Report a problem" and the user
    // menu's "Suggest an improvement"), never through a form.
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

    /**
     * Manager+ sets a report's status (a new IssueReportStatusChange row;
     * the report itself never changes).
     */
    public function changeStatus(User $user, Model $model): bool
    {
        return $user->role->atLeast(Role::Manager);
    }
}
