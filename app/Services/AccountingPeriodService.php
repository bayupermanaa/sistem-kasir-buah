<?php

namespace App\Services;

use App\Models\AccountingPeriodClosure;
use App\Models\AccountingSetting;
use App\Models\InventoryValuationBalance;
use App\Models\JournalEntry;
use App\Models\Outlet;
use App\Models\OutletProductStock;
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
        foreach (OutletProductStock::query()->where('outlet_id', $outletId)->lockForUpdate()->get() as $stock) {
            $balance = InventoryValuationBalance::query()
                ->where('outlet_id', $outletId)
                ->where('product_id', $stock->product_id)
                ->lockForUpdate()
                ->first();
            $physicalQuantity = DecimalMath::parse($stock->quantity, 3);
            if (! $balance || $physicalQuantity !== DecimalMath::parse($balance->quantity, 3)) {
                throw ValidationException::withMessages(['period' => 'Rekonsiliasi stok dan valuasi belum seimbang untuk produk '.$stock->product_id.'.']);
            }
            if ($physicalQuantity === 0 && DecimalMath::parse($balance->inventory_value, 2) !== 0) {
                throw ValidationException::withMessages(['period' => 'Nilai persediaan tidak nol saat quantity persediaan nol.']);
            }
            if (DecimalMath::parse($balance->inventory_value, 2) < 0) {
                throw ValidationException::withMessages(['period' => 'Nilai persediaan tidak boleh negatif.']);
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
            'pending_transaction_count' => $pendingCount,
            'hpp_complete' => true,
        ];
    }
}
