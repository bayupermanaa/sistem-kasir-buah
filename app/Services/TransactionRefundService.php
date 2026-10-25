<?php

namespace App\Services;

use App\Models\AccountingSetting;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\TransactionRefund;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionRefundService
{
    public function __construct(
        private readonly AccountingLedgerService $ledger,
        private readonly AccountingPeriodService $accountingPeriodService,
    )
    {
    }

    public function complete(User $user, Transaction $transaction, string $method, ?string $externalReference, ?string $notes = null): TransactionRefund
    {
        if ($user->role !== 'owner') {
            throw new AuthorizationException('Hanya owner yang dapat mengonfirmasi refund.');
        }

        return DB::transaction(function () use ($user, $transaction, $method, $externalReference, $notes): TransactionRefund {
            $refund = TransactionRefund::query()
                ->where('transaction_id', $transaction->id)
                ->with(['transactionVoid', 'transaction'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($refund->outlet_id !== $user->outlet_id && $user->outlet_id !== null) {
                throw new AuthorizationException('Refund bukan milik toko utama.');
            }
            if ($refund->status !== TransactionRefund::STATUS_PENDING) {
                throw ValidationException::withMessages(['refund' => 'Refund transaksi ini sudah dikonfirmasi.']);
            }
            if ($refund->method !== $method) {
                throw ValidationException::withMessages(['method' => 'Metode refund harus sama dengan metode pembayaran transaksi.']);
            }
            if ($method === 'qris' && trim((string) $externalReference) === '') {
                throw ValidationException::withMessages(['external_reference' => 'Referensi konfirmasi QRIS wajib diisi.']);
            }
            $this->accountingPeriodService->assertPostingAllowed($refund->outlet_id, now()->toDateString(), 'refund');

            $reversal = JournalEntry::query()
                ->where('reference_type', \App\Models\TransactionVoid::class)
                ->where('reference_id', $refund->transaction_void_id)
                ->where('journal_type', 'sale_reversal')
                ->first();
            $setting = AccountingSetting::query()->where('outlet_id', $refund->outlet_id)->first();

            if ($reversal && $setting?->cutover_date) {
                $account = $method === 'cash'
                    ? \App\Models\AccountingAccount::query()->where('subtype', 'cash')->where('is_active', true)->first()
                    : \App\Models\AccountingAccount::query()->where('subtype', 'bank')->where('is_active', true)->first();
                $refundAccount = \App\Models\AccountingAccount::query()->where('subtype', 'refund_payable')->where('is_active', true)->first();

                if (! $account || ! $refundAccount) {
                    throw ValidationException::withMessages(['accounting' => 'Akun refund atau pembayaran belum tersedia.']);
                }

                $this->ledger->createJournal(
                    outlet: $refund->outlet_id,
                    journalDate: now()->toDateString(),
                    journalType: 'refund_settlement',
                    description: 'Pelunasan refund '.$refund->transaction->invoice_number,
                    lines: [
                        ['account_id' => $refundAccount->id, 'debit' => $refund->amount, 'credit' => '0.00', 'description' => 'Pelunasan kewajiban refund'],
                        ['account_id' => $account->id, 'debit' => '0.00', 'credit' => $refund->amount, 'description' => 'Pembayaran refund'],
                    ],
                    createdBy: $user,
                    referenceType: TransactionRefund::class,
                    referenceId: $refund->id,
                );
            }

            $refund->update([
                'status' => TransactionRefund::STATUS_COMPLETED,
                'external_reference' => $externalReference,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
                'notes' => $notes,
            ]);

            return $refund->refresh();
        });
    }
}
