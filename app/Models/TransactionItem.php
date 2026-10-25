<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'transaction_id',
        'product_id',
        'unit_name_snapshot',
        'unit_symbol_snapshot',
        'unit_type_snapshot',
        'quantity',
        'weight_grams',
        'price_per_unit',
        'cost_per_unit',
        'hpp_amount',
        'subtotal',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'weight_grams' => 'integer',
        'price_per_unit' => 'decimal:2',
        'cost_per_unit' => 'decimal:2',
        'hpp_amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
