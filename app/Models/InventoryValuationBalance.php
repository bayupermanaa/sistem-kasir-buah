<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryValuationBalance extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'product_id',
        'quantity',
        'inventory_value',
        'average_cost',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'inventory_value' => 'decimal:2',
        'average_cost' => 'decimal:2',
    ];

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryValuationMovement::class, 'outlet_id', 'outlet_id')
            ->where('product_id', $this->product_id);
    }
}
