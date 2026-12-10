<?php
namespace App\Http\Controllers;

use App\Enums\{PaymentMethod, ShopRole};
use App\Models\{PostingReversal, Sale, ShopSetting, User};
use App\Support\LocalPdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\{Request, Response};

final class SaleReceiptController
{
    public function __invoke(Request $request, int $sale, LocalPdf $pdf): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active
            && in_array($user->role, [ShopRole::Owner, ShopRole::Shopkeeper], true), 403);
        $sale = Sale::query()->when(!$user->isOwner(), fn ($query) => $query->where('actor_id', $user->id))->findOrFail($sale);

        $settings = ShopSetting::query()->findOrFail(ShopSetting::ID);
        $zone = $settings->timezone ?? 'UTC';
        $reversal = PostingReversal::query()->where('original_type', 'sale')->where('original_id', $sale->id)->first();
        $sale->load(['lines' => fn ($query) => $query->orderBy('id')]);

        return $pdf->download('filament.pages.sale-receipt-pdf', [
            'sale' => $sale, 'label' => $sale->receipt_label ?? $settings->till_label ?? config('app.name'),
            'currency' => $sale->tender_currency !== null ? 'USD' : ($settings->currency ?? 'Unconfigured currency'),
            'localDateTime' => CarbonImmutable::parse($sale->occurred_at, 'UTC')->setTimezone($zone)->format('Y-m-d H:i').' ('.$zone.')',
            'method' => PaymentMethod::options()[$sale->payment_method->value],
            'reversal' => $reversal,
        ], $sale->reference.'.pdf');
    }
}
