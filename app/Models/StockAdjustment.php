<?php
namespace App\Models;

use App\Models\Concerns\PostedRecord;
use Illuminate\Database\Eloquent\Model;

class StockAdjustment extends Model
{
    use PostedRecord;
    public $timestamps = false;
    protected $guarded = ['id'];
}
