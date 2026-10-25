<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\InventoryValuationMovement;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\StockHistory;
use App\Models\StockOpname;
use App\Models\StockOpnameCorrection;
use App\Models\StockOpnameCorrectionItem;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Support\DecimalMath;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockOpnameCorrectionService
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly InventoryValuationService $inventoryValuationService,
        private readonly AccountingLedgerService $accountingLedgerService,
        private readonly SupplierPayableService $supplierPayableService,
        private readonly AccountingPeriodService $accountingPeriodService,
    ) {
    }

    public function store(User $user, StockOpname $stockOpname, array $data): StockOpnameCorrection
    {
        abort_unless($user->role === 'owner', 403);

        $idempotencyKey = (string) ($data['idempotency_key'] ?? '');
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages(['idempotency_key' => 'Idempotency key koreksi wajib diisi.']);
        }

        try {
            return DB::transaction(function () use ($user, $stockOpname, $data, $idempotencyKey): StockOpnameCorrection {
                $outlet = $this->singleOutletService->getDefaultOutlet();
                $opname = StockOpname::query()->whereKey($stockOpname->id)->lockForUpdate()->firstOrFail();

                if ((int) $opname->outlet_id !== (int) $outlet->id) {
                    abort(404);
                }
                if ($opname->status !== 'completed') {
                    throw ValidationException::withMessages(['stock_opname' => 'Hanya Stock Opname selesai yang dapat dikoreksi.']);
                }

                $correctionDate = Carbon::parse($data['correction_date'] ?? now())->toDateString();
                $this->accountingPeriodService->assertPostingAllowed($outlet, $correctionDate, 'correction_date');
                $this->assertPostingAllowed($outlet->id, $correctionDate);

                if (StockOpnameCorrection::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['idempotency_key' => 'Koreksi dengan request yang sama sudah diproses.']);
                }

                $items = collect($data['items'] ?? [])
                    ->filter(fn (array $item): bool => isset($item['stock_opname_item_id']))
                    ->sortBy(fn (array $item): int => (int) $item['stock_opname_item_id'])
                    ->values();
                if ($items->isEmpty()) {
                    throw ValidationException::withMessages(['items' => 'Minimal satu item koreksi harus diisi.']);
                }

                $correction = StockOpnameCorrection::create([
                    'outlet_id' => $outlet->id,
                    'stock_opname_id' => $opname->id,
                    'correction_date' => $correctionDate,
                    'reason' => trim((string) ($data['reason'] ?? '')),
                    'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                    'created_by' => $user->id,
                    'status' => 'completed',
                    'idempotency_key' => $idempotencyKey,
                ]);

                $journalLines = [];
                foreach ($items as $index => $input) {
                    $item = $opname->items()->whereKey((int) $input['stock_opname_item_id'])->lockForUpdate()->first();
                    if (! $item) {
                        throw ValidationException::withMessages(["items.$index.stock_opname_item_id" => 'Item tidak berasal dari Stock Opname ini.']);
                    }
                    if ($item->quantity_after_snapshot === null) {
                        throw ValidationException::withMessages(["items.$index.stock_opname_item_id" => 'Stock Opname lama tidak memiliki metadata snapshot dan tidak dapat dikoreksi otomatis.']);
                    }
                    if ($item->corrections()->lockForUpdate()->exists()) {
                        throw ValidationException::withMessages(["items.$index.stock_opname_item_id" => 'Item Stock Opname ini sudah pernah dikoreksi.']);
                    }

                    $product = Product::query()->whereKey($item->product_id)->withTrashed()->firstOrFail();
                    $physical = $this->quantity($input['corrected_physical_quantity'] ?? null, "items.$index.corrected_physical_quantity");
                    $originalPhysical = $this->quantity($item->physical_quantity, "items.$index.corrected_physical_quantity");
                    $change = $physical - $originalPhysical;

                    $valuation = $this->inventoryValuationService->lockBalance($outlet, $product);
                    $stock = OutletProductStock::query()->where('outlet_id', $outlet->id)->where('product_id', $product->id)->lockForUpdate()->first();
                    if (! $valuation || ! $stock) {
                        throw ValidationException::withMessages(['valuation' => 'Stok fisik dan saldo valuasi tidak tersedia.']);
                    }
                    $this->assertSnapshotCurrent($item, $stock, $valuation, $index);

                    $currentQuantity = $this->quantity($stock->quantity, "items.$index.corrected_physical_quantity");
                    if ($currentQuantity !== $this->quantity($valuation->quantity, "items.$index.corrected_physical_quantity")) {
                        throw ValidationException::withMessages(['valuation' => 'Stok fisik dan saldo valuasi tidak konsisten.']);
                    }

                    $averageCost = $valuation->average_cost === null
                        ? ($item->average_cost_before_snapshot === null ? null : $this->money($item->average_cost_before_snapshot, 'valuation'))
                        : $this->money($valuation->average_cost, 'valuation');
                    if ($change !== 0 && ($averageCost === null || $averageCost <= 0)) {
                        throw ValidationException::withMessages(['valuation' => 'Biaya rata-rata tidak tersedia untuk koreksi ini.']);
                    }

                    $movement = null;
                    $history = null;
                    $valueChange = 0;
                    if ($change > 0) {
                        $movementKey = $idempotencyKey.':'.$product->id;
                        $movement = $this->inventoryValuationService->receive($outlet, $product, DecimalMath::format($change, 3), DecimalMath::format($averageCost, 2), 'stock_opname_correction', StockOpnameCorrection::class, $correction->id, $movementKey, 'Koreksi Stock Opname');
                        $valueChange = abs($this->money(ltrim((string) $movement->value_change, '-'), 'valuation'));
                    } elseif ($change < 0) {
                        $movementKey = $idempotencyKey.':'.$product->id;
                        $movement = $this->inventoryValuationService->issue($outlet, $product, DecimalMath::format(abs($change), 3), 'stock_opname_correction', StockOpnameCorrection::class, $correction->id, $movementKey, 'Koreksi Stock Opname');
                        $valueChange = abs($this->money(ltrim((string) $movement->value_change, '-'), 'valuation'));
                    }

                    if ($change !== 0) {
                        $stock->quantity = DecimalMath::format($physical, 3);
                        $stock->save();
                        $history = StockHistory::create([
                            'outlet_id' => $outlet->id,
                            'product_id' => $product->id,
                            'user_id' => $user->id,
                            'reference_type' => StockOpnameCorrection::class,
                            'reference_id' => $correction->id,
                            'type' => 'stock_opname_correction',
                            'idempotency_key' => $idempotencyKey.':'.$product->id,
                            'quantity_before' => DecimalMath::format($currentQuantity, 3),
                            'quantity_change' => DecimalMath::format($change, 3),
                            'quantity_after' => DecimalMath::format($physical, 3),
                            'reason' => 'Koreksi Stock Opname',
                            'notes' => $input['notes'] ?? null,
                        ]);
                    }

                    $after = $this->inventoryValuationService->lockBalance($outlet, $product);
                    $correctionItem = StockOpnameCorrectionItem::create([
                        'stock_opname_correction_id' => $correction->id,
                        'stock_opname_item_id' => $item->id,
                        'product_id' => $product->id,
                        'original_physical_quantity' => DecimalMath::format($originalPhysical, 3),
                        'corrected_physical_quantity' => DecimalMath::format($physical, 3),
                        'quantity_change' => DecimalMath::format($change, 3),
                        'system_quantity_before' => DecimalMath::format($currentQuantity, 3),
                        'unit_cost' => $averageCost === null ? null : DecimalMath::format($averageCost, 2),
                        'value_change' => DecimalMath::format($valueChange, 2),
                        'original_stock_history_id' => $item->stock_history_id,
                        'original_inventory_valuation_movement_id' => $item->inventory_valuation_movement_id,
                        'notes' => $input['notes'] ?? null,
                    ]);

                    if ($change > 0) {
                        $journalLines[] = [['account_id' => $this->accountId('inventory'), 'debit' => DecimalMath::format($valueChange, 2), 'credit' => '0.00'], ['account_id' => $this->accountId('inventory_adjustment_gain'), 'debit' => '0.00', 'credit' => DecimalMath::format($valueChange, 2)]];
                    } elseif ($change < 0) {
                        $journalLines[] = [['account_id' => $this->accountId('stock_adjustment_expense'), 'debit' => DecimalMath::format($valueChange, 2), 'credit' => '0.00'], ['account_id' => $this->accountId('inventory'), 'debit' => '0.00', 'credit' => DecimalMath::format($valueChange, 2)]];
                    }
                }

                if ($journalLines !== []) {
                    $this->accountingLedgerService->createJournal($outlet, $correctionDate, 'stock_opname_correction', 'Koreksi Stock Opname', array_merge(...$journalLines), $user, StockOpnameCorrection::class, $correction->id);
                }

                return $correction->load(['outlet', 'creator:id,name', 'items.product']);
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                throw ValidationException::withMessages(['idempotency_key' => 'Koreksi dengan request yang sama atau item yang sama sudah diproses.']);
            }
            throw $exception;
        }
    }

    private function assertSnapshotCurrent(StockOpnameItem $item, OutletProductStock $stock, $valuation, int $index): void
    {
        $latestHistory = StockHistory::query()->where('outlet_id', $stock->outlet_id)->where('product_id', $stock->product_id)->latest('id')->value('id');
        $latestMovement = InventoryValuationMovement::query()->where('outlet_id', $stock->outlet_id)->where('product_id', $stock->product_id)->latest('id')->value('id');
        if ((int) ($latestHistory ?? 0) !== (int) ($item->snapshot_stock_history_id ?? 0) || (int) ($latestMovement ?? 0) !== (int) ($item->snapshot_inventory_valuation_movement_id ?? 0)) {
            throw ValidationException::withMessages(["items.$index.stock_opname_item_id" => 'Terdapat perubahan stok setelah Stock Opname; koreksi ditolak.']);
        }
        if ($this->quantity($stock->quantity, 'valuation') !== $this->quantity($item->quantity_after_snapshot, 'valuation') || $this->money($valuation->inventory_value, 'valuation') !== $this->money($item->inventory_value_after_snapshot, 'valuation')) {
            throw ValidationException::withMessages(["items.$index.stock_opname_item_id" => 'Snapshot Stock Opname sudah tidak sesuai dengan kondisi stok saat ini.']);
        }
    }

    private function assertPostingAllowed(int $outletId, string $date): void
    {
        if (! $this->supplierPayableService->hasActiveAccounting($outletId)) {
            throw ValidationException::withMessages(['accounting' => 'Pembukuan belum aktif. Koreksi belum dapat diposting.']);
        }
        $cutover = $this->supplierPayableService->cutoverDate($outletId);
        $closed = AccountingSetting::query()->where('outlet_id', $outletId)->value('closed_through_date');
        if (($cutover && $date < $cutover->toDateString()) || ($closed && $date <= Carbon::parse($closed)->toDateString())) {
            throw ValidationException::withMessages(['correction_date' => 'Periode akuntansi koreksi tidak dapat diposting.']);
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

    private function quantity(mixed $value, string $field): int
    {
        try { return DecimalMath::parse($value, 3); } catch (\InvalidArgumentException) { throw ValidationException::withMessages([$field => 'Quantity harus berupa angka dengan maksimal 3 desimal.']); }
    }

    private function money(mixed $value, string $field): int
    {
        try { return DecimalMath::parse($value, 2); } catch (\InvalidArgumentException) { throw ValidationException::withMessages([$field => 'Nominal valuasi tidak valid.']); }
    }
}
