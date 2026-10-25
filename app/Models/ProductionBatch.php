<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionBatch extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id', 'recipe_id', 'created_by', 'batch_number', 'idempotency_key',
        'production_date', 'output_quantity', 'total_material_cost', 'total_additional_cost',
        'total_cost', 'output_unit_cost', 'status', 'notes',
    ];

    protected $casts = [
        'production_date' => 'date',
        'output_quantity' => 'decimal:3',
        'total_material_cost' => 'decimal:2',
        'total_additional_cost' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'output_unit_cost' => 'decimal:2',
    ];

    public function outlet(): BelongsTo { return $this->belongsTo(Outlet::class); }
    public function recipe(): BelongsTo { return $this->belongsTo(Recipe::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function items(): HasMany { return $this->hasMany(ProductionBatchItem::class); }
    public function costs(): HasMany { return $this->hasMany(ProductionBatchCost::class); }
}
