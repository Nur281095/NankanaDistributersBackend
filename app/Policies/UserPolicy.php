<?php

namespace App\Policies;

use App\Enums\AccountType;
use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\User;

class UserPolicy extends AdminResourcePolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $this->adminIsActive($admin);
    }

    public function view(Admin $admin, User $user): bool
    {
        return $this->adminIsActive($admin);
    }

    public function create(Admin $admin): bool
    {
        return false;
    }

    public function update(Admin $admin, User $user): bool
    {
        return $this->adminIsActive($admin);
    }

    public function manageHomeLayoutAccess(Admin $admin, User $user): bool
    {
        return $this->adminIsActive($admin) && $admin->role === AdminRole::Admin && ! $user->trashed();
    }

    public function setTemporaryPassword(Admin $admin, User $user): bool
    {
        return $this->adminIsActive($admin)
            && in_array($admin->role, [AdminRole::Admin, AdminRole::Manager], true)
            && ! $user->trashed();
    }

    public function managePhoneVerification(Admin $admin, User $user): bool
    {
        return $this->adminIsActive($admin)
            && in_array($admin->role, [AdminRole::Admin, AdminRole::Manager], true)
            && ! $user->trashed();
    }

    public function adjustPoints(Admin $admin, User $user): bool
    {
        return $this->adminIsActive($admin)
            && in_array($admin->role, [AdminRole::Admin, AdminRole::Manager], true)
            && $user->account_type === AccountType::Shop
            && ! $user->trashed();
    }

    public function delete(Admin $admin, User $user): bool
    {
        return $this->adminIsActive($admin);
    }

    public function restore(Admin $admin, User $user): bool
    {
        return false;
    }

    public function forceDelete(Admin $admin, User $user): bool
    {
        return false;
    }
}
