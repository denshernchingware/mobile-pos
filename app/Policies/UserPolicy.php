<?php

namespace App\Policies;

use App\Enums\ShopRole;
use App\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isOwner();
    }

    public function create(User $actor): bool
    {
        return $actor->isOwner();
    }

    public function update(User $actor, User $target): bool
    {
        return $actor->isOwner() && $target->role !== ShopRole::Owner;
    }
}
