<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryValuationCorrection extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id', 'production_batch_id', 'product_id', 'inventory_valuation_movement_id',
        'created_by', 'original_value', 'expected_value', 'correction_value', 'reason', 'idempotency_key',
    ];

    protected $casts = [
        'original_value' => 'decimal:2',
        'expected_value' => 'decimal:2',
        'correction_value' => 'decimal:2',
    ];

    public function batch(): BelongsTo { return $this->belongsTo(ProductionBatch::class, 'production_batch_id'); }
    public function movement(): BelongsTo { return $this->belongsTo(InventoryValuationMovement::class, 'inventory_valuation_movement_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
