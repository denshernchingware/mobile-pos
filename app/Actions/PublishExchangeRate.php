<?php

namespace App\Actions;

use App\Enums\PostingCurrency;
use App\Models\{ExchangeRate, ShopSetting, User};
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\ValidationException;

final class PublishExchangeRate
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function handle(User $actor, array $input): ExchangeRate
    {
        if (!$actor->isOwner()) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'effective_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            'quote_per_base' => ['required', 'string', 'regex:/^\d{1,12}(?:\.\d{1,8})?$/D'],
            'reason' => ['nullable', 'string', 'max:500'],
        ])->validate();
        $rate = BigDecimal::of($data['quote_per_base'])->strippedOfTrailingZeros();
        if (!$rate->isPositive()) {
            throw ValidationException::withMessages(['quote_per_base' => 'Enter a positive ZWG rate per 1 USD.']);
        }

        return DB::transaction(function () use ($actor, $data, $rate): ExchangeRate {
            $settings = ShopSetting::query()->lockForUpdate()->findOrFail(ShopSetting::ID);
            if ($settings->currency !== PostingCurrency::BASE->value || !$settings->timezone) {
                throw ValidationException::withMessages(['quote_per_base' => 'Configure USD and the shop timezone before publishing rates.']);
            }

            $pairDate = [
                'base_currency' => PostingCurrency::BASE->value, 'quote_currency' => PostingCurrency::ZWG->value,
                'effective_date' => $data['effective_date'],
            ];
            $previous = ExchangeRate::query()->where($pairDate)->orderByDesc('version')->first();
            $canonical = (string) $rate;
            if ($previous?->quote_per_base === $canonical) {
                return $previous;
            }

            $reason = trim($data['reason'] ?? '');
            if ($previous && $reason === '') {
                throw ValidationException::withMessages(['reason' => 'Explain why this dated rate is being revised.']);
            }

            $now = now('UTC');
            $published = ExchangeRate::query()->create($pairDate + [
                'version' => ($previous?->version ?? 0) + 1, 'quote_per_base' => $canonical,
                'actor_id' => $actor->id, 'recorded_at' => $now->format('Y-m-d H:i:s'),
            ]);

            $fields = ['base_currency', 'quote_currency', 'effective_date', 'version', 'quote_per_base'];
            $this->audit->handle($actor, $previous ? 'exchange_rate.revised' : 'exchange_rate.published', 'exchange_rate', $published->id,
                $now, $settings->timezone, $previous?->only($fields), $published->only($fields), $reason ?: null);

            return $published;
        }, 3);
    }
}
