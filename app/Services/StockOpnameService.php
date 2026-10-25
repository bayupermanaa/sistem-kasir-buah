<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\InventoryValuationMovement;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\StockHistory;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Support\DecimalMath;
use Illuminate\Support\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockOpnameService
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly InventoryValuationService $inventoryValuationService,
        private readonly AccountingLedgerService $accountingLedgerService,
        private readonly SupplierPayableService $supplierPayableService,
        private readonly AccountingPeriodService $accountingPeriodService,
    ) {
    }

    public function snapshotForStock(OutletProductStock $stock): string
    {
        $valuation = $this->inventoryValuationService->balance($stock->outlet_id, $stock->product_id);

        return $this->snapshotToken($stock, $valuation);
    }

    public function store(User $user, array $data): StockOpname
    {
        abort_unless($user->role === 'owner', 403);
        $idempotencyKey = (string) ($data['idempotency_key'] ?? '');
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Idempotency key Stock Opname wajib diisi.',
            ]);
        }

        try {
            return DB::transaction(function () use ($user, $data, $idempotencyKey): StockOpname {
            $outlet = $this->singleOutletService->getDefaultOutlet();
            $opnameDate = Carbon::parse($data['opname_date'])->toDateString();
            $this->accountingPeriodService->assertPostingAllowed($outlet, $opnameDate, 'opname_date');
            $this->assertPostingAllowed($outlet->id, $opnameDate);
            $this->assertAccountsAvailable();

            if (StockOpname::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['idempotency_key' => 'Stock Opname dengan request yang sama sudah diproses.']);
            }

            $items = collect($data['items'] ?? [])->filter(fn (array $item): bool => isset($item['product_id']))
                ->sortBy(fn (array $item): int => (int) $item['product_id'])->values();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Minimal satu produk harus diisi.']);
            }
            $prepared = $this->prepareItems($outlet->id, $items);
            $opname = StockOpname::create([
                'outlet_id' => $outlet->id, 'opname_date' => $opnameDate, 'created_by' => $user->id,
                'notes' => $data['notes'] ?? null, 'status' => 'completed', 'idempotency_key' => $idempotencyKey,
            ]);
            $journalLines = [];

            foreach ($prepared as $item) {
                $product = $item['product'];
                $difference = $item['difference'];
                $opnameItem = StockOpnameItem::create([
                    'stock_opname_id' => $opname->id, 'product_id' => $product->id,
                    'system_quantity' => DecimalMath::format($item['system_quantity'], 3),
                    'physical_quantity' => DecimalMath::format($item['physical_quantity'], 3),
                    'difference' => DecimalMath::format($difference, 3), 'notes' => $item['notes'],
                ]);
                $movement = null;
                $history = null;
                if ($difference === 0) {
                    $afterValuation = $item['valuation'];
                } else {
                    $movementKey = $idempotencyKey.':'.$product->id;
                    $movement = $difference > 0
                        ? $this->inventoryValuationService->receive($outlet, $product, DecimalMath::format($difference, 3), DecimalMath::format($item['average_cost'], 2), 'stock_opname', StockOpname::class, $opname->id, $movementKey, 'Selisih lebih stock opname')
                        : $this->inventoryValuationService->issue($outlet, $product, DecimalMath::format(abs($difference), 3), 'stock_opname', StockOpname::class, $opname->id, $movementKey, 'Selisih kurang stock opname');
                    $item['stock']->quantity = DecimalMath::format($item['physical_quantity'], 3);
                    $item['stock']->save();
                    $history = StockHistory::create([
                        'outlet_id' => $outlet->id, 'product_id' => $product->id, 'user_id' => $user->id,
                        'reference_type' => StockOpname::class, 'reference_id' => $opname->id, 'type' => 'stock_opname',
                        'idempotency_key' => $movementKey, 'quantity_before' => DecimalMath::format($item['system_quantity'], 3),
                        'quantity_change' => DecimalMath::format($difference, 3), 'quantity_after' => DecimalMath::format($item['physical_quantity'], 3),
                        'reason' => 'Selisih hasil pemeriksaan stok', 'notes' => $item['notes'],
                    ]);
                    $afterValuation = $this->inventoryValuationService->lockBalance($outlet, $product);
                    $amount = DecimalMath::format(abs(DecimalMath::parse($movement->value_change, 2)), 2);
                    $journalLines[] = $difference > 0
                        ? [['account_id' => $this->accountId('inventory'), 'debit' => $amount, 'credit' => '0.00'], ['account_id' => $this->accountId('inventory_adjustment_gain'), 'debit' => '0.00', 'credit' => $amount]]
                        : [['account_id' => $this->accountId('stock_adjustment_expense'), 'debit' => $amount, 'credit' => '0.00'], ['account_id' => $this->accountId('inventory'), 'debit' => '0.00', 'credit' => $amount]];
                }

                $eventIds = $this->latestEventIds($outlet->id, $product->id);
                $opnameItem->update([
                    'stock_history_id' => $history?->id,
                    'inventory_valuation_movement_id' => $movement?->id,
                    'snapshot_stock_history_id' => $eventIds['stock_history_id'],
                    'snapshot_inventory_valuation_movement_id' => $eventIds['valuation_movement_id'],
                    'quantity_after_snapshot' => DecimalMath::format(DecimalMath::parse($afterValuation->quantity, 3), 3),
                    'inventory_value_after_snapshot' => $afterValuation->inventory_value,
                    'average_cost_before_snapshot' => $item['average_cost'] > 0 ? DecimalMath::format($item['average_cost'], 2) : null,
                    'average_cost_after_snapshot' => $afterValuation->average_cost,
                ]);
            }

            if ($journalLines !== []) {
                $this->accountingLedgerService->createJournal($outlet, $opnameDate, 'stock_opname', 'Penyesuaian nilai persediaan berdasarkan Stock Opname', array_merge(...$journalLines), $user, StockOpname::class, $opname->id);
            }
            return $opname->load(['outlet', 'creator:id,name', 'items.product.unit', 'items.product.category']);
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'Stock Opname dengan request yang sama sudah diproses.',
                ]);
            }

            throw $exception;
        }
    }

    private function prepareItems(int $outletId, $items): array
    {
        $prepared = [];
        foreach ($items as $index => $item) {
            $product = Product::query()->active()->whereKey($item['product_id'])->first();
            if (! $product) {
                throw ValidationException::withMessages(["items.$index.product_id" => 'Produk tidak aktif atau tidak ditemukan.']);
            }
            try {
                $physical = DecimalMath::parse($item['physical_quantity'] ?? 0, 3);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(["items.$index.physical_quantity" => 'Stok fisik harus berupa angka dengan maksimal 3 desimal.']);
            }
            if ($physical < 0) {
                throw ValidationException::withMessages(["items.$index.physical_quantity" => 'Stok fisik tidak boleh negatif.']);
            }
            $valuation = $this->inventoryValuationService->lockBalance($outletId, $product);
            $stock = OutletProductStock::query()->where('outlet_id', $outletId)->where('product_id', $product->id)->lockForUpdate()->first();
            if (! $stock || ! $valuation) {
                throw ValidationException::withMessages(['valuation' => 'Stok fisik dan saldo valuasi belum tersedia atau tidak konsisten.']);
            }
            $system = DecimalMath::parse($stock->quantity, 3);
            if ($system !== DecimalMath::parse($valuation->quantity, 3)) {
                throw ValidationException::withMessages(['valuation' => 'Stok fisik dan saldo valuasi tidak konsisten.']);
            }
            $averageCost = $valuation->average_cost === null ? null : DecimalMath::parse($valuation->average_cost, 2);
            $providedSnapshot = (string) ($item['snapshot_token'] ?? '');
            if ($providedSnapshot === '' || ! hash_equals($this->snapshotToken($stock, $valuation), $providedSnapshot)) {
                throw ValidationException::withMessages([
                    'stale_stock' => 'Data stok berubah sejak halaman Stock Opname dibuka. Muat ulang halaman sebelum memposting.',
                ]);
            }
            if ($system > 0 && ($averageCost === null || $averageCost <= 0)) {
                throw ValidationException::withMessages(['valuation' => 'Biaya rata-rata persediaan belum tersedia.']);
            }
            $prepared[] = [
                'product' => $product, 'stock' => $stock, 'system_quantity' => $system,
                'physical_quantity' => $physical, 'difference' => $physical - $system,
                'average_cost' => $averageCost ?? 0,
                'valuation' => $valuation,
                'notes' => filled($item['notes'] ?? null) ? trim((string) $item['notes']) : null,
            ];
        }
        return $prepared;
    }

    private function latestEventIds(int $outletId, int $productId): array
    {
        return [
            'stock_history_id' => StockHistory::query()->where('outlet_id', $outletId)->where('product_id', $productId)->latest('id')->value('id'),
            'valuation_movement_id' => InventoryValuationMovement::query()->where('outlet_id', $outletId)->where('product_id', $productId)->latest('id')->value('id'),
        ];
    }

    private function snapshotToken(OutletProductStock $stock, $valuation): string
    {
        $latestHistoryId = StockHistory::query()
            ->where('outlet_id', $stock->outlet_id)
            ->where('product_id', $stock->product_id)
            ->latest('id')
            ->value('id');
        $latestMovementId = \App\Models\InventoryValuationMovement::query()
            ->where('outlet_id', $stock->outlet_id)
            ->where('product_id', $stock->product_id)
            ->latest('id')
            ->value('id');
        $payload = implode('|', [
            $stock->outlet_id,
            $stock->product_id,
            (string) $stock->quantity,
            (string) $stock->updated_at,
            $valuation?->id,
            (string) ($valuation?->quantity ?? ''),
            (string) ($valuation?->inventory_value ?? ''),
            (string) ($valuation?->average_cost ?? ''),
            (string) ($valuation?->updated_at ?? ''),
            (string) ($latestHistoryId ?? ''),
            (string) ($latestMovementId ?? ''),
        ]);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    private function assertPostingAllowed(int $outletId, string $date): void
    {
        if (! $this->supplierPayableService->hasActiveAccounting($outletId)) {
            throw ValidationException::withMessages(['accounting' => 'Pembukuan belum aktif. Stock Opname belum dapat diposting.']);
        }
        $cutover = $this->supplierPayableService->cutoverDate($outletId);
        if ($cutover && $date < $cutover->toDateString()) {
            throw ValidationException::withMessages(['opname_date' => 'Tanggal Stock Opname tidak boleh sebelum cutover.']);
        }
        $closed = AccountingSetting::query()->where('outlet_id', $outletId)->value('closed_through_date');
        if ($closed && $date <= Carbon::parse($closed)->toDateString()) {
            throw ValidationException::withMessages(['opname_date' => 'Periode akuntansi Stock Opname sudah ditutup.']);
        }
    }

    private function assertAccountsAvailable(): void
    {
        foreach (['inventory', 'inventory_adjustment_gain', 'stock_adjustment_expense'] as $subtype) {
            $this->accountId($subtype);
        }
    }

    private function accountId(string $subtype): int
    {
        $account = AccountingAccount::query()->where('subtype', $subtype)->where('is_active', true)->first();
        if (! $account) {
            throw ValidationException::withMessages(['accounting' => "Akun {$subtype} belum tersedia atau tidak aktif."]);
        }
        return (int) $account->id;
    }
}
