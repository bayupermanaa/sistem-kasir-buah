<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionBatchCost extends Model
{
    use HasFactory;

    protected $fillable = ['production_batch_id', 'description', 'amount', 'payment_method'];
    protected $casts = ['amount' => 'decimal:2'];

    public function batch(): BelongsTo { return $this->belongsTo(ProductionBatch::class, 'production_batch_id'); }
}
