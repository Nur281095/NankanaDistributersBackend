<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\Reward;

class RewardPolicy extends AdminResourcePolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $this->adminIsActive($admin);
    }

    public function view(Admin $admin, Reward $reward): bool
    {
        return $this->adminIsActive($admin);
    }

    public function create(Admin $admin): bool
    {
        return $this->adminIsActive($admin);
    }

    public function update(Admin $admin, Reward $reward): bool
    {
        return $this->adminIsActive($admin);
    }

    /** A redeemed reward is part of the history: deactivate it instead. */
    public function delete(Admin $admin, Reward $reward): bool
    {
        return $this->adminIsActive($admin) && ! $reward->redemptions()->exists();
    }

    public function deleteAny(Admin $admin): bool
    {
        return false;
    }
}
