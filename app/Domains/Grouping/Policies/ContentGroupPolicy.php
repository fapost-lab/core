<?php

declare(strict_types=1);

namespace App\Domains\Grouping\Policies;

use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Authorization policy for {@see ContentGroup}.
 *
 * Full CRUD requires {@see Permission::ManageContentGroups}.
 */
final class ContentGroupPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $this->canManage($authUser);
    }

    public function view(AuthUser $authUser, ContentGroup $group): bool
    {
        return $this->canManage($authUser);
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->canManage($authUser);
    }

    public function update(AuthUser $authUser, ContentGroup $group): bool
    {
        return $this->canManage($authUser);
    }

    public function delete(AuthUser $authUser, ContentGroup $group): bool
    {
        return $this->canManage($authUser);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $this->canManage($authUser);
    }

    private function canManage(AuthUser $authUser): bool
    {
        return $authUser instanceof User
               && $authUser->can(Permission::ManageContentGroups->value);
    }
}
