<?php

namespace App\Support;

use App\Enums\PostingCurrency;
use App\Models\{ExchangeRate, ShopSetting};
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ExchangeRates
{
    public function quote(PostingCurrency $currency, string $businessDate): ExchangeRateQuote
    {
        Validator::make(['business_date' => $businessDate], ['business_date' => ['required', 'date_format:Y-m-d']])->validate();

        if ($currency === PostingCurrency::BASE) {
            return new ExchangeRateQuote($currency, '1', null, null, null);
        }

        if (ShopSetting::query()->find(ShopSetting::ID)?->currency !== PostingCurrency::BASE->value) {
            throw ValidationException::withMessages(['currency' => 'Configure USD as the shop base currency before converting ZiG.']);
        }

        $rate = ExchangeRate::query()->where('base_currency', PostingCurrency::BASE->value)
            ->where('quote_currency', $currency->value)->where('effective_date', '<=', $businessDate)
            ->orderByDesc('effective_date')->orderByDesc('version')->first();

        if (!$rate) {
            throw ValidationException::withMessages(['currency' => 'No USD to ZiG exchange rate is effective on this shop business date.']);
        }

        return new ExchangeRateQuote($currency, $rate->quote_per_base, $rate->id, $rate->effective_date, $rate->version);
    }
}
