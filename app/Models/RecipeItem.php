<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecipeItem extends Model
{
    use HasFactory;

    protected $fillable = ['recipe_id', 'ingredient_product_id', 'quantity_per_batch'];
    protected $casts = ['quantity_per_batch' => 'decimal:3'];

    public function recipe(): BelongsTo { return $this->belongsTo(Recipe::class); }
    public function ingredientProduct(): BelongsTo { return $this->belongsTo(Product::class, 'ingredient_product_id')->withTrashed(); }
}
