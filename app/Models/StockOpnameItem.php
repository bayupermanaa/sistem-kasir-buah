<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockOpnameItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_opname_id',
        'product_id',
        'system_quantity',
        'physical_quantity',
        'difference',
        'notes',
        'stock_history_id',
        'inventory_valuation_movement_id',
        'snapshot_stock_history_id',
        'snapshot_inventory_valuation_movement_id',
        'quantity_after_snapshot',
        'inventory_value_after_snapshot',
        'average_cost_before_snapshot',
        'average_cost_after_snapshot',
    ];

    protected $casts = [
        'system_quantity' => 'decimal:3',
        'physical_quantity' => 'decimal:3',
        'difference' => 'decimal:3',
        'quantity_after_snapshot' => 'decimal:3',
        'inventory_value_after_snapshot' => 'decimal:2',
        'average_cost_before_snapshot' => 'decimal:2',
        'average_cost_after_snapshot' => 'decimal:2',
    ];

    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function stockHistory(): BelongsTo
    {
        return $this->belongsTo(StockHistory::class);
    }

    public function valuationMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryValuationMovement::class, 'inventory_valuation_movement_id');
    }

    public function snapshotStockHistory(): BelongsTo
    {
        return $this->belongsTo(StockHistory::class, 'snapshot_stock_history_id');
    }

    public function snapshotValuationMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryValuationMovement::class, 'snapshot_inventory_valuation_movement_id');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(StockOpnameCorrectionItem::class);
    }
}
