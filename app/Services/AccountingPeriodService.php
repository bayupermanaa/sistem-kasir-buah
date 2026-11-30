<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingPeriodClosure;
use App\Models\AccountingSetting;
use App\Models\InventoryValuationBalance;
use App\Models\InventoryValuationMovement;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Outlet;
use App\Models\ProductionBatch;
use App\Models\StockHistory;
use App\Models\StockPurchase;
use App\Models\Transaction;
use App\Models\User;
use App\Support\DecimalMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingPeriodService
{
    public function lockForPosting(Outlet|int $outlet, string|Carbon $postingDate, string $errorField = 'journal_date'): ?AccountingSetting
    {
        $outletId = $outlet instanceof Outlet ? (int) $outlet->id : (int) $outlet;
        $date = $postingDate instanceof Carbon ? $postingDate->toDateString() : Carbon::parse($postingDate)->toDateString();

        Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();

        $setting = AccountingSetting::query()
            ->where('outlet_id', $outletId)
            ->lockForUpdate()
            ->first();

        if ($setting?->closed_through_date && $date <= $setting->closed_through_date->toDateString()) {
            throw ValidationException::withMessages([
                $errorField => 'Tanggal '.$date.' berada pada periode akuntansi yang sudah ditutup sampai '.$setting->closed_through_date->format('d-m-Y').'.',
            ]);
        }

        return $setting;
    }

    public function assertPostingAllowed(Outlet|int $outlet, string|Carbon $postingDate, string $errorField = 'journal_date'): ?AccountingSetting
    {
        return $this->lockForPosting($outlet, $postingDate, $errorField);
    }

    public function closePeriod(User $user, Outlet|int $outlet, string|Carbon $closedThroughDate): AccountingPeriodClosure
    {
        if ($user->role !== 'owner') {
            throw new \Illuminate\Auth\Access\AuthorizationException('Hanya owner yang dapat menutup periode akuntansi.');
        }

        $outletId = $outlet instanceof Outlet ? (int) $outlet->id : (int) $outlet;
        if ($user->outlet_id !== null && (int) $user->outlet_id !== $outletId) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Periode bukan milik outlet pengguna.');
        }

        $date = $closedThroughDate instanceof Carbon
            ? $closedThroughDate->toDateString()
            : Carbon::parse($closedThroughDate)->toDateString();

        return DB::transaction(function () use ($user, $outletId, $date): AccountingPeriodClosure {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();
            $setting = AccountingSetting::query()->where('outlet_id', $outletId)->lockForUpdate()->first();

            if (! $setting) {
                throw ValidationException::withMessages(['period' => 'Pengaturan akuntansi outlet belum tersedia.']);
            }
            if (! $setting->cutover_date) {
                throw ValidationException::withMessages(['period' => 'Tanggal cutover belum ditetapkan.']);
            }
            if ($date > Carbon::today()->toDateString()) {
                throw ValidationException::withMessages(['closed_through_date' => 'Tanggal penutupan tidak boleh berada di masa depan.']);
            }
            if ($date < $setting->cutover_date->toDateString()) {
                throw ValidationException::withMessages(['closed_through_date' => 'Tanggal penutupan tidak boleh sebelum tanggal cutover.']);
            }
            if ($setting->closed_through_date && $date <= $setting->closed_through_date->toDateString()) {
                throw ValidationException::withMessages(['closed_through_date' => 'Periode harus lebih baru dari periode yang sudah ditutup.']);
            }

            $metadata = $this->validateClosing($outletId, $date);
            $previousDate = $setting->closed_through_date?->toDateString();
            $setting->closed_through_date = $date;
            $setting->save();

            return AccountingPeriodClosure::create([
                'outlet_id' => $outletId,
                'previous_closed_through_date' => $previousDate,
                'closed_through_date' => $date,
                'closed_by' => $user->id,
                'closed_at' => now(),
                'metadata' => $metadata,
            ]);
        });
    }

    public function inspectClosing(Outlet|int $outlet, string|Carbon $closedThroughDate): array
    {
        $outletId = $outlet instanceof Outlet ? (int) $outlet->id : (int) $outlet;
        $date = $closedThroughDate instanceof Carbon
            ? $closedThroughDate->toDateString()
            : Carbon::parse($closedThroughDate)->toDateString();

        try {
            $metadata = DB::transaction(function () use ($outletId, $date): array {
                Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();
                $setting = AccountingSetting::query()->where('outlet_id', $outletId)->lockForUpdate()->first();

                if (! $setting) {
                    throw ValidationException::withMessages(['period' => 'Pengaturan akuntansi outlet belum tersedia.']);
                }
                if (! $setting->cutover_date) {
                    throw ValidationException::withMessages(['period' => 'Tanggal cutover belum ditetapkan.']);
                }
                if ($date > Carbon::today()->toDateString()) {
                    throw ValidationException::withMessages(['closed_through_date' => 'Tanggal penutupan tidak boleh berada di masa depan.']);
                }
                if ($date < $setting->cutover_date->toDateString()) {
                    throw ValidationException::withMessages(['closed_through_date' => 'Tanggal penutupan tidak boleh sebelum tanggal cutover.']);
                }
                if ($setting->closed_through_date && $date <= $setting->closed_through_date->toDateString()) {
                    throw ValidationException::withMessages(['closed_through_date' => 'Periode harus lebih baru dari periode yang sudah ditutup.']);
                }

                return $this->validateClosing($outletId, $date);
            });

            return [
                'ready' => true,
                'metadata' => $metadata,
                'errors' => [],
            ];
        } catch (ValidationException $exception) {
            return [
                'ready' => false,
                'metadata' => null,
                'errors' => $exception->errors(),
            ];
        }
    }

    private function validateClosing(int $outletId, string $date): array
    {
        $openingExists = JournalEntry::query()
            ->where('outlet_id', $outletId)
            ->where('journal_type', 'opening_balance')
            ->exists();
        if (! $openingExists) {
            throw ValidationException::withMessages(['period' => 'Saldo awal belum diposting. Periode belum dapat ditutup.']);
        }

        $journalCount = 0;
        foreach (JournalEntry::query()->where('outlet_id', $outletId)->whereDate('journal_date', '<=', $date)->with('lines')->lockForUpdate()->get() as $journal) {
            $debit = 0;
            $credit = 0;
            foreach ($journal->lines as $line) {
                $debit += DecimalMath::parse($line->debit, 2);
                $credit += DecimalMath::parse($line->credit, 2);
            }
            if ($journal->lines->count() < 2 || $debit !== $credit) {
                throw ValidationException::withMessages(['period' => 'Jurnal '.$journal->id.' belum seimbang.']);
            }
            $journalCount++;
        }

        $stockCount = 0;
        $historical = $this->replayInventoryAt($outletId, $date);
        $cutoverDate = AccountingSetting::query()->where('outlet_id', $outletId)->value('cutover_date');
        $inventoryAccount = AccountingAccount::query()
            ->where('subtype', 'inventory')
            ->where('is_active', true)
            ->first();
        if (! $cutoverDate) {
            throw ValidationException::withMessages(['period' => 'Akun persediaan atau tanggal cutover belum tersedia untuk rekonsiliasi historis.']);
        }
        if ($historical['products'] !== [] || $historical['physical'] !== []) {
            if (! $inventoryAccount) {
                throw ValidationException::withMessages(['period' => 'Akun persediaan belum tersedia untuk rekonsiliasi historis.']);
            }
            $ledgerInventory = JournalLine::query()
                ->join('journal_entries', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
                ->where('journal_entries.outlet_id', $outletId)
                ->where('journal_lines.accounting_account_id', $inventoryAccount->id)
                ->whereDate('journal_entries.journal_date', '>=', $cutoverDate)
                ->whereDate('journal_entries.journal_date', '<=', $date)
                ->selectRaw('COALESCE(SUM(journal_lines.debit), 0) - COALESCE(SUM(journal_lines.credit), 0) AS value')
                ->value('value');
            if (DecimalMath::parse((string) $ledgerInventory, 2) !== $historical['total_value']) {
                throw ValidationException::withMessages(['period' => 'Saldo persediaan ledger historis tidak cocok dengan replay valuasi pada '.$date.'.']);
            }
        }
        foreach ($historical['products'] as $productId => $snapshot) {
            $balance = InventoryValuationBalance::query()
                ->where('outlet_id', $outletId)
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->first();
            if ($snapshot['quantity'] < 0 || $snapshot['value'] < 0) {
                throw ValidationException::withMessages(['period' => 'Saldo historis persediaan negatif untuk produk '.$productId.'.']);
            }
            if ($snapshot['quantity'] !== ($historical['physical'][$productId] ?? 0)) {
                throw ValidationException::withMessages(['period' => 'Rekonsiliasi histori stok gagal untuk produk '.$productId.' pada '.$date.'.']);
            }
            if ($balance && DecimalMath::parse($balance->quantity, 3) < 0) {
                throw ValidationException::withMessages(['period' => 'Saldo valuasi persediaan negatif untuk produk '.$productId.'.']);
            }
            $stockCount++;
        }

        $pendingCount = Transaction::query()
            ->where('outlet_id', $outletId)
            ->whereDate('created_at', '<=', $date)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->count();
        if ($pendingCount > 0) {
            throw ValidationException::withMessages(['period' => 'Masih ada transaksi yang belum selesai pada periode ini.']);
        }

        $missingHpp = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->where('transactions.outlet_id', $outletId)
            ->where('transactions.status', 'completed')
            ->whereDate('transactions.created_at', '<=', $date)
            ->where(function ($query): void {
                $query->whereNull('transaction_items.cost_per_unit')
                    ->orWhereNull('transaction_items.hpp_amount');
            })
            ->exists();
        if ($missingHpp) {
            throw ValidationException::withMessages(['period' => 'Snapshot HPP belum lengkap untuk transaksi pada periode ini.']);
        }

        return [
            'validated_at' => now()->toIso8601String(),
            'journal_count' => $journalCount,
            'stock_balance_count' => $stockCount,
            'historical_inventory_value' => DecimalMath::format($historical['total_value'], 2),
            'historical_inventory_quantity' => count($historical['products']),
            'pending_transaction_count' => $pendingCount,
            'hpp_complete' => true,
        ];
    }

    /**
     * Replays dated stock and valuation events up to the closing date.
     * Source records are the system of record for dates because the movement
     * tables predate period closing and only carry created_at.
     */
    private function replayInventoryAt(int $outletId, string $date): array
    {
        $movements = InventoryValuationMovement::query()
            ->where('outlet_id', $outletId)
            ->get()
            ->map(function (InventoryValuationMovement $movement): array {
                return [
                    'movement' => $movement,
                    'date' => $this->movementDate($movement),
                ];
            })
            ->filter(fn (array $event): bool => $event['date'] !== null && $event['date'] <= $date)
            ->sortBy(fn (array $event): string => $event['date'].':'.str_pad((string) $event['movement']->id, 12, '0', STR_PAD_LEFT));

        $products = [];
        $physical = [];
        foreach ($movements as $event) {
            /** @var InventoryValuationMovement $movement */
            $movement = $event['movement'];
            $productId = (int) $movement->product_id;
            $products[$productId] ??= ['quantity' => 0, 'value' => 0];
            $products[$productId]['quantity'] += DecimalMath::parse($movement->quantity_change, 3);
            $products[$productId]['value'] += DecimalMath::parse($movement->value_change, 2);
        }

        $histories = StockHistory::query()->where('outlet_id', $outletId)->get();
        foreach ($histories as $history) {
            $historyDate = $this->historyDate($history);
            if ($historyDate === null || $historyDate > $date) {
                continue;
            }
            $productId = (int) $history->product_id;
            $physical[$productId] = ($physical[$productId] ?? 0) + DecimalMath::parse($history->quantity_change, 3);
        }

        $totalValue = 0;
        foreach ($products as $snapshot) {
            $totalValue += $snapshot['value'];
        }

        return ['products' => $products, 'physical' => $physical, 'total_value' => $totalValue];
    }

    private function movementDate(InventoryValuationMovement $movement): ?string
    {
        $source = $movement->source;
        if ($source instanceof JournalEntry) {
            return $source->journal_date?->toDateString();
        }
        if ($source instanceof StockPurchase) {
            return $source->purchase_date?->toDateString();
        }
        if ($source instanceof ProductionBatch) {
            return $source->production_date?->toDateString();
        }
        if ($source instanceof Transaction) {
            return $source->created_at?->toDateString();
        }

        throw ValidationException::withMessages(['period' => 'Movement valuasi '.$movement->id.' tidak memiliki sumber tanggal yang dapat direkonstruksi.']);
    }

    private function historyDate(StockHistory $history): ?string
    {
        if ($history->type === 'initial_stock') {
            return AccountingSetting::query()->where('outlet_id', $history->outlet_id)->value('cutover_date');
        }
        $source = $history->reference;
        if ($source instanceof StockPurchase) {
            return $source->purchase_date?->toDateString();
        }
        if ($source instanceof ProductionBatch) {
            return $source->production_date?->toDateString();
        }
        if ($source instanceof Transaction) {
            return $source->created_at?->toDateString();
        }

        throw ValidationException::withMessages(['period' => 'Histori stok '.$history->id.' tidak memiliki sumber tanggal yang dapat direkonstruksi.']);
    }
}
