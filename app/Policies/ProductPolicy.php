<?php

namespace App\Policies;

use App\Enums\ShopRole;
use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->is_active && in_array($actor->role, [ShopRole::Owner, ShopRole::Shopkeeper], true);
    }

    public function view(User $actor, Product $product): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->isOwner();
    }

    public function update(User $actor, Product $product): bool
    {
        return $actor->isOwner();
    }

    public function delete(User $actor, Product $product): bool
    {
        return false;
    }
}
