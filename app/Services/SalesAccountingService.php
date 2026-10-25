<?php

namespace App\Services;

use App\Models\AccountingSetting;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\TransactionVoid;
use App\Models\JournalEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SalesAccountingService
{
    public function __construct(private readonly AccountingLedgerService $ledger)
    {
    }

    public function recordSale(Transaction $transaction): ?\App\Models\JournalEntry
    {
        $setting = AccountingSetting::query()->where('outlet_id', $transaction->outlet_id)->first();
        if (! $setting?->cutover_date || ! $this->openingBalanceExists($transaction->outlet_id)) {
            return null;
        }

        $transactionDate = $transaction->created_at?->toDateString() ?? now()->toDateString();
        if (Carbon::parse($transactionDate)->lt(Carbon::parse($setting->cutover_date))) {
            return null;
        }

        $transaction->loadMissing('items');
        $total = $this->parseAmount($transaction->total);
        if ($total <= 0) {
            throw ValidationException::withMessages(['transaction' => 'Total transaksi tidak valid untuk jurnal.']);
        }

        $paymentAccount = $this->accountId($transaction->payment_method === 'cash' ? 'cash' : 'bank');
        $salesAccount = $this->accountId('sales');
        $lines = [
            ['account_id' => $paymentAccount, 'debit' => $this->formatCents($total), 'credit' => '0.00', 'description' => 'Penerimaan penjualan'],
            ['account_id' => $salesAccount, 'debit' => '0.00', 'credit' => $this->formatCents($total), 'description' => 'Penjualan bersih'],
        ];

        $hppCents = $this->calculateHpp($transaction);
        if ($hppCents > 0) {
            $lines[] = ['account_id' => $this->accountId('cost_of_goods_sold'), 'debit' => $this->formatCents($hppCents), 'credit' => '0.00', 'description' => 'HPP penjualan'];
            $lines[] = ['account_id' => $this->accountId('inventory'), 'debit' => '0.00', 'credit' => $this->formatCents($hppCents), 'description' => 'Pengurangan persediaan'];
        }

        return $this->ledger->createJournal(
            outlet: $transaction->outlet_id,
            journalDate: $transactionDate,
            journalType: 'sale',
            description: 'Penjualan '.$transaction->invoice_number,
            lines: $lines,
            createdBy: $transaction->user,
            referenceType: Transaction::class,
            referenceId: $transaction->id,
        );
    }

    public function recordVoidReversal(Transaction $transaction, TransactionVoid $void, \App\Models\User $user): ?JournalEntry
    {
        $original = JournalEntry::query()
            ->with('lines.account')
            ->where('outlet_id', $transaction->outlet_id)
            ->where('reference_type', Transaction::class)
            ->where('reference_id', $transaction->id)
            ->where('journal_type', 'sale')
            ->lockForUpdate()
            ->first();

        if (! $original) {
            return null;
        }

        if ($this->ledger->reversalExists($original->id)) {
            throw ValidationException::withMessages(['transaction' => 'Jurnal transaksi ini sudah memiliki reversal.']);
        }

        $refundAccount = $this->accountId('refund_payable');
        $lines = [];
        $salesReversed = false;

        foreach ($original->lines as $line) {
            $accountSubtype = $line->account?->subtype;
            if ($accountSubtype === 'sales' && (float) $line->credit > 0) {
                $amount = $line->credit;
                $lines[] = ['account_id' => $line->accounting_account_id, 'debit' => $amount, 'credit' => '0.00', 'description' => 'Pembalik penjualan'];
                $lines[] = ['account_id' => $refundAccount, 'debit' => '0.00', 'credit' => $amount, 'description' => 'Kewajiban refund transaksi void'];
                $salesReversed = true;
                continue;
            }

            if ($accountSubtype === 'cost_of_goods_sold' && (float) $line->debit > 0) {
                $lines[] = ['account_id' => $this->accountId('cost_of_goods_sold'), 'debit' => '0.00', 'credit' => $line->debit, 'description' => 'Pembalik HPP'];
                continue;
            }

            if ($accountSubtype === 'inventory' && (float) $line->credit > 0) {
                $lines[] = ['account_id' => $this->accountId('inventory'), 'debit' => $line->credit, 'credit' => '0.00', 'description' => 'Pemulihan persediaan'];
            }
        }

        if (! $salesReversed) {
            throw ValidationException::withMessages(['accounting' => 'Jurnal penjualan tidak memiliki baris penjualan yang valid.']);
        }

        return $this->ledger->createJournal(
            outlet: $transaction->outlet_id,
            journalDate: $void->voided_at->toDateString(),
            journalType: 'sale_reversal',
            description: 'Pembatalan penjualan '.$transaction->invoice_number,
            lines: $lines,
            createdBy: $user,
            referenceType: TransactionVoid::class,
            referenceId: $void->id,
            reversalOfId: $original->id,
        );
    }

    private function calculateHpp(Transaction $transaction): int
    {
        if ($transaction->items->isEmpty() || $transaction->items->contains(fn (TransactionItem $item): bool => $item->cost_per_unit === null || $item->hpp_amount === null)) {
            throw ValidationException::withMessages([
                'accounting' => 'Snapshot HPP transaksi belum tersedia; jurnal penjualan dibatalkan.',
            ]);
        }

        $total = 0;
        foreach ($transaction->items as $item) {
            $total += $this->parseAmount($item->hpp_amount);
        }

        return $total;
    }

    private function openingBalanceExists(int $outletId): bool
    {
        return \App\Models\JournalEntry::query()->where('outlet_id', $outletId)->where('journal_type', 'opening_balance')->exists();
    }

    private function accountId(string $subtype): int
    {
        $account = \App\Models\AccountingAccount::query()->where('subtype', $subtype)->where('is_active', true)->first();
        if (! $account) {
            throw ValidationException::withMessages(['accounting' => "Akun {$subtype} belum tersedia atau tidak aktif."]);
        }

        return (int) $account->id;
    }

    private function parseQuantity(mixed $value): int
    {
        $text = trim((string) $value);
        if (! preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,3})?$/', $text)) {
            throw ValidationException::withMessages(['quantity' => 'Quantity transaksi tidak valid.']);
        }
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '0');

        return ((int) $whole * 1000) + (int) str_pad($fraction, 3, '0');
    }

    private function parseAmount(mixed $value): int
    {
        $text = trim((string) $value);
        if (! preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/', $text)) {
            throw ValidationException::withMessages(['amount' => 'Nominal jurnal tidak valid.']);
        }
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function formatCents(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
