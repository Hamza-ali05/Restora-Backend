<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class StaffPolicy
{
    /**
     * Roles a floor manager may create, update, and see on the roster.
     *
     * @return list<UserRole>
     */
    public function managerManageableRoles(): array
    {
        return [UserRole::Kitchen, UserRole::Waiter];
    }

    /**
     * Roles an owner/admin may assign (never owner or customer).
     *
     * @return list<UserRole>
     */
    public function adminAssignableRoles(): array
    {
        return [UserRole::Admin, UserRole::Manager, UserRole::Kitchen, UserRole::Waiter];
    }

    public function viewAny(User $actor): bool
    {
        return in_array($actor->role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::Manager], true);
    }

    public function view(User $actor, User $staff): bool
    {
        if ($actor->tenant_id !== $staff->tenant_id) {
            return false;
        }

        if (in_array($actor->role, [UserRole::SuperAdmin, UserRole::Admin], true)) {
            return true;
        }

        if ($actor->role === UserRole::Manager) {
            return in_array($staff->role, $this->managerManageableRoles(), true);
        }

        return false;
    }

    public function create(User $actor): bool
    {
        return in_array($actor->role, [UserRole::SuperAdmin, UserRole::Admin, UserRole::Manager], true);
    }

    public function update(User $actor, User $staff): bool
    {
        return $this->view($actor, $staff);
    }

    public function delete(User $actor, User $staff): bool
    {
        if ($staff->role === UserRole::SuperAdmin) {
            return false;
        }

        return $this->view($actor, $staff);
    }

    public function canAssignRole(User $actor, UserRole $role): bool
    {
        if ($actor->role === UserRole::SuperAdmin) {
            return in_array($role, $this->adminAssignableRoles(), true);
        }

        // Staff can never create peers of their own role (an Admin cannot add another Admin).
        if ($actor->role === UserRole::Admin) {
            return $role !== UserRole::Admin && in_array($role, $this->adminAssignableRoles(), true);
        }

        if ($actor->role === UserRole::Manager) {
            return in_array($role, $this->managerManageableRoles(), true);
        }

        return false;
    }
}
