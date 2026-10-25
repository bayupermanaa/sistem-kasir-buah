<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockOpnameCorrection extends \Illuminate\Database\Eloquent\Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'stock_opname_id',
        'correction_date',
        'reason',
        'notes',
        'created_by',
        'status',
        'idempotency_key',
    ];

    protected $casts = ['correction_date' => 'date'];

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockOpnameCorrectionItem::class);
    }
}
