<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class AccountingPeriodClosure extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'outlet_id',
        'previous_closed_through_date',
        'closed_through_date',
        'closed_by',
        'closed_at',
        'metadata',
    ];

    protected $casts = [
        'previous_closed_through_date' => 'date',
        'closed_through_date' => 'date',
        'closed_at' => 'datetime',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Accounting period closures are append-only.'));
        static::deleting(fn (): never => throw new LogicException('Accounting period closures are append-only.'));
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
