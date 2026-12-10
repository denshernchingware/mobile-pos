<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class SaveProduct
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input, ?Product $product = null): Product
    {
        Gate::forUser($actor)->authorize($product ? 'update' : 'create', $product ?? Product::class);

        if (is_string($input['sku'] ?? null)) {
            $input['sku'] = strtoupper(trim($input['sku']));
        }

        $unique = Rule::unique('products', 'sku');
        if ($product) {
            $unique->ignore($product);
        }

        $data = Validator::make($input, [
            'sku' => ['required', 'string', 'max:64', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/D', $unique],
            'name' => ['required', 'string', 'max:160'],
            'unit' => ['required', 'string', 'max:40'],
            'sale_price_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'low_stock_threshold' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'is_active' => ['required', 'boolean'],
        ])->validate();

        return DB::transaction(function () use ($actor, $product, $data): Product {
            $current = $product ? Product::query()->lockForUpdate()->findOrFail($product->getKey()) : new Product;
            $keys = array_keys($data);
            $before = $current->exists ? $current->only($keys) : null;
            $current->fill($data);
            if ($current->exists && !$current->isDirty()) {
                return $current;
            }

            $action = $before === null ? 'products.created' : match (true) {
                $before['is_active'] && !$current->is_active => 'products.archived',
                !$before['is_active'] && $current->is_active => 'products.restored',
                default => 'products.updated',
            };
            $current->save();

            $this->audit->handle($actor, $action, 'product', $current->getKey(), now('UTC'),
                ShopSetting::query()->find(ShopSetting::ID)?->timezone, $before, $current->only($keys));

            return $current;
        }, 3);
    }
}
