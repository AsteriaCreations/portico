<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\AuctionLot;
use App\Models\MembershipSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Setting up an event's lots is Manager+, the same floor as its Prepay List;
 * recording winners and checking out is the run-auction gate (Door+), not
 * this policy. A paid lot is locked: reverse the checkout first.
 */
class AuctionLotPolicy extends RoleGatedPolicy
{
    protected Role $minimumRole = Role::Manager;

    public function viewAny(User $user): bool
    {
        return parent::viewAny($user) && MembershipSetting::current()->auctions_enabled;
    }

    public function create(User $user): bool
    {
        return parent::create($user) && MembershipSetting::current()->auctions_enabled;
    }

    /**
     * @param  AuctionLot  $model
     */
    public function update(User $user, Model $model): bool
    {
        return parent::update($user, $model) && MembershipSetting::current()->auctions_enabled && ! $model->isPaid();
    }

    /**
     * @param  AuctionLot  $model
     */
    public function delete(User $user, Model $model): bool
    {
        return parent::delete($user, $model) && MembershipSetting::current()->auctions_enabled
            && ! $model->isPaid() && $model->winning_member_id === null;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
