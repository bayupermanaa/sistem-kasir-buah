<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class InventoryValuationMovement extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'product_id',
        'source_type',
        'source_id',
        'movement_type',
        'quantity_change',
        'value_change',
        'quantity_before',
        'quantity_after',
        'value_before',
        'value_after',
        'unit_cost',
        'idempotency_key',
        'notes',
    ];

    protected $casts = [
        'quantity_change' => 'decimal:3',
        'quantity_before' => 'decimal:3',
        'quantity_after' => 'decimal:3',
        'value_change' => 'decimal:2',
        'value_before' => 'decimal:2',
        'value_after' => 'decimal:2',
        'unit_cost' => 'decimal:2',
    ];

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function source(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'source_type', 'source_id');
    }
}
