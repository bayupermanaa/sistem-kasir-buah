<?php

namespace App\Services;

use App\Models\AccountingSetting;
use App\Models\Transaction;
use App\Models\TransactionRefund;
use App\Models\TransactionVoid;
use App\Models\InventoryValuationMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionVoidService
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly StockService $stockService,
        private readonly SalesAccountingService $salesAccountingService,
        private readonly InventoryValuationService $inventoryValuationService,
        private readonly AccountingPeriodService $accountingPeriodService,
    ) {
    }

    public function void(User $user, Transaction $transaction, string $reason, string $idempotencyKey): TransactionVoid
    {
        $this->assertOwner($user);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Alasan pembatalan wajib diisi.']);
        }

        return DB::transaction(function () use ($user, $transaction, $reason, $idempotencyKey): TransactionVoid {
            $lockedTransaction = Transaction::query()
                ->whereKey($transaction->id)
                ->with(['outlet', 'items'])
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertTransactionCanBeVoided($lockedTransaction);
            $this->accountingPeriodService->assertPostingAllowed($lockedTransaction->outlet_id, now()->toDateString(), 'transaction');

            if (TransactionVoid::query()->where('transaction_id', $lockedTransaction->id)->exists()) {
                throw ValidationException::withMessages(['transaction' => 'Transaksi ini sudah dibatalkan.']);
            }

            if (TransactionVoid::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                throw ValidationException::withMessages(['transaction' => 'Permintaan pembatalan ini sudah diproses.']);
            }

            $voidedAt = now();
            $void = TransactionVoid::create([
                'transaction_id' => $lockedTransaction->id,
                'outlet_id' => $lockedTransaction->outlet_id,
                'user_id' => $user->id,
                'reason' => $reason,
                'idempotency_key' => $idempotencyKey,
                'voided_at' => $voidedAt,
            ]);

            InventoryValuationMovement::query()
                ->where('outlet_id', $lockedTransaction->outlet_id)
                ->where('source_type', Transaction::class)
                ->where('source_id', $lockedTransaction->id)
                ->where('movement_type', 'sale')
                ->lockForUpdate()
                ->get()
                ->each(fn (InventoryValuationMovement $movement) => $this->inventoryValuationService->reverse(
                    $movement,
                    'sale_void',
                    TransactionVoid::class,
                    $void->id,
                    'Pemulihan valuasi transaksi '.$lockedTransaction->invoice_number,
                ));

            $this->stockService->restoreVoidedSale($user, $lockedTransaction);

            TransactionRefund::create([
                'transaction_void_id' => $void->id,
                'transaction_id' => $lockedTransaction->id,
                'outlet_id' => $lockedTransaction->outlet_id,
                'method' => $lockedTransaction->payment_method,
                'amount' => $lockedTransaction->total,
                'status' => TransactionRefund::STATUS_PENDING,
            ]);

            $this->salesAccountingService->recordVoidReversal($lockedTransaction, $void, $user);

            $lockedTransaction->status = 'cancelled';
            $lockedTransaction->save();

            return $void->load('refund');
        });
    }

    private function assertTransactionCanBeVoided(Transaction $transaction): void
    {
        if ((int) $transaction->outlet_id !== $this->singleOutletService->getDefaultOutletId()) {
            throw new AuthorizationException('Transaksi bukan milik toko utama.');
        }

        if ($transaction->status !== 'completed') {
            throw ValidationException::withMessages(['transaction' => 'Hanya transaksi selesai yang dapat dibatalkan.']);
        }

        $closedThroughDate = AccountingSetting::query()
            ->where('outlet_id', $transaction->outlet_id)
            ->value('closed_through_date');

        if ($closedThroughDate && Carbon::parse($transaction->created_at)->toDateString() <= Carbon::parse($closedThroughDate)->toDateString()) {
            throw ValidationException::withMessages(['transaction' => 'Transaksi berada pada periode akuntansi yang sudah ditutup.']);
        }
    }

    private function assertOwner(User $user): void
    {
        if ($user->role !== 'owner') {
            throw new AuthorizationException('Hanya owner yang dapat membatalkan transaksi.');
        }
    }
}
