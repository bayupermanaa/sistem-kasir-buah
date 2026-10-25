<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionBatchItem extends Model
{
    use HasFactory;

    protected $fillable = ['production_batch_id', 'product_id', 'item_type', 'quantity', 'unit_cost', 'total_cost'];
    protected $casts = ['quantity' => 'decimal:3', 'unit_cost' => 'decimal:2', 'total_cost' => 'decimal:2'];

    public function batch(): BelongsTo { return $this->belongsTo(ProductionBatch::class, 'production_batch_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
}
