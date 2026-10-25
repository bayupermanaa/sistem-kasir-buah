<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockOpnameCorrectionItem extends \Illuminate\Database\Eloquent\Model
{
    use HasFactory;

    protected $fillable = [
        'stock_opname_correction_id',
        'stock_opname_item_id',
        'product_id',
        'original_physical_quantity',
        'corrected_physical_quantity',
        'quantity_change',
        'system_quantity_before',
        'unit_cost',
        'value_change',
        'original_stock_history_id',
        'original_inventory_valuation_movement_id',
        'notes',
    ];

    protected $casts = [
        'original_physical_quantity' => 'decimal:3',
        'corrected_physical_quantity' => 'decimal:3',
        'quantity_change' => 'decimal:3',
        'system_quantity_before' => 'decimal:3',
        'unit_cost' => 'decimal:2',
        'value_change' => 'decimal:2',
    ];

    public function correction(): BelongsTo
    {
        return $this->belongsTo(StockOpnameCorrection::class, 'stock_opname_correction_id');
    }

    public function stockOpnameItem(): BelongsTo
    {
        return $this->belongsTo(StockOpnameItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function originalStockHistory(): BelongsTo
    {
        return $this->belongsTo(StockHistory::class, 'original_stock_history_id');
    }

    public function originalValuationMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryValuationMovement::class, 'original_inventory_valuation_movement_id');
    }
}
