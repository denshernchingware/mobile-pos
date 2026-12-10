<?php
namespace App\Models;

use App\Models\Concerns\PostedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Purchase extends Model
{
    use PostedRecord;

    public $timestamps = false;
    protected $guarded = ['id'];

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseLine::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPaymentEntry::class);
    }

    public function voidRecord(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PurchaseVoid::class);
    }

    public function paidMinor(): int
    {
        return (int) $this->payments()->sum('amount_delta_minor');
    }

    public function outstandingMinor(): int
    {
        return $this->voidRecord()->exists() ? 0 : $this->total_minor - $this->paidMinor();
    }

    public function receivedQuantity(int $productId): int
    {
        return (int) StockReceiptLine::query()
            ->join('stock_receipts', 'stock_receipts.id', '=', 'stock_receipt_lines.stock_receipt_id')
            ->where('stock_receipts.purchase_id', $this->id)
            ->where('stock_receipt_lines.product_id', $productId)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('posting_reversals')
                ->where('original_type', 'stock_receipt')->whereColumn('original_id', 'stock_receipts.id'))
            ->sum('stock_receipt_lines.quantity');
    }
}
