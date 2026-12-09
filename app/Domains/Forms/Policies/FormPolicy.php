<?php

declare(strict_types=1);

namespace App\Domains\Forms\Policies;

use App\Domains\Forms\Models\Form;
use App\Domains\Staff\Enums\Permission;
use App\Domains\Staff\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Authorization policy for {@see Form}.
 *
 * Every ability requires {@see Permission::ManageForms}; exporting a form's answers also requires
 * {@see Permission::ViewContacts}, because the answers are data of contacts. Abilities on a concrete form additionally require access to
 * the form's assistant ({@see User::hasAssistantAccess()}): a form is data the assistant owns, like its broadcasts.
 */
final class FormPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $this->canManage($authUser);
    }

    public function view(AuthUser $authUser, Form $form): bool
    {
        return $this->canManageFor($authUser, $form);
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->canManage($authUser);
    }

    public function update(AuthUser $authUser, Form $form): bool
    {
        return $this->canManageFor($authUser, $form);
    }

    public function delete(AuthUser $authUser, Form $form): bool
    {
        return $this->canManageFor($authUser, $form);
    }

    public function exportAnswers(AuthUser $authUser, Form $form): bool
    {
        return $this->canManageFor($authUser, $form)
               && $authUser->can(Permission::ViewContacts->value);
    }

    private function canManage(AuthUser $authUser): bool
    {
        return $authUser instanceof User
               && $authUser->can(Permission::ManageForms->value);
    }

    private function canManageFor(AuthUser $authUser, Form $form): bool
    {
        return $this->canManage($authUser)
               && $authUser instanceof User
               && $authUser->hasAssistantAccess($form->assistant);
    }
}
