<?php
namespace App\Models;

use App\Models\Concerns\PostedRecord;
use Illuminate\Database\Eloquent\Model;

class SupplierPaymentEntry extends Model
{
    use PostedRecord;

    public $timestamps = false;
    protected $guarded = ['id'];

    protected $casts = ['amount_delta_minor' => 'integer', 'native_amount_delta_minor' => 'integer',
        'base_amount_delta_minor' => 'integer', 'suggested_invoice_credit_minor' => 'integer', 'exchange_rate_snapshot' => 'array'];
}
