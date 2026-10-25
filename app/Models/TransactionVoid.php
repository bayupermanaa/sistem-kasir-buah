<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TransactionVoid extends Model
{
    use HasFactory;

    protected $fillable = [
        'transaction_id',
        'outlet_id',
        'user_id',
        'reason',
        'idempotency_key',
        'voided_at',
    ];

    protected $casts = ['voided_at' => 'datetime'];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function refund(): HasOne
    {
        return $this->hasOne(TransactionRefund::class);
    }
}
