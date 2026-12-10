<?php

namespace App\Actions;

use App\Models\ShopSetting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class UpdateShopSettings
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): ShopSetting
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }

        $input = Validator::make($input, [
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'timezone' => ['required', 'string', 'max:64', 'timezone:all'],
            'till_label' => ['required', 'string', 'max:100'],
        ])->validate();

        return DB::transaction(function () use ($actor, $input): ShopSetting {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            $keys = ['currency', 'timezone', 'till_label'];
            $before = $settings->only($keys);
            $settings->fill($input);
            if (!$settings->isDirty()) {
                return $settings;
            }

            if ($settings->isDirty(['currency', 'timezone']) && (\App\Models\InventoryMovement::query()->exists() || \App\Models\TillDay::query()->exists() || \App\Models\OperatingExpense::query()->exists()
                || \App\Models\Purchase::query()->whereNotNull('invoice_currency')->exists())) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'currency' => 'Currency and timezone cannot change once inventory, a till day, an expense, or a currency-tagged invoice has been posted.',
                ]);
            }

            $settings->save();
            $this->audit->handle($actor, 'settings.updated', 'shop_settings', $settings->getKey(),
                now('UTC'), $settings->timezone, $before, $settings->only($keys));

            return $settings;
        }, 3);
    }
}
