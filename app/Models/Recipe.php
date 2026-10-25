<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recipe extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['outlet_id', 'finished_product_id', 'name', 'standard_output_quantity', 'is_active'];

    protected $casts = ['standard_output_quantity' => 'decimal:3', 'is_active' => 'boolean'];

    public function outlet(): BelongsTo { return $this->belongsTo(Outlet::class); }
    public function finishedProduct(): BelongsTo { return $this->belongsTo(Product::class, 'finished_product_id')->withTrashed(); }
    public function items(): HasMany { return $this->hasMany(RecipeItem::class); }
    public function productionBatches(): HasMany { return $this->hasMany(ProductionBatch::class); }
}
