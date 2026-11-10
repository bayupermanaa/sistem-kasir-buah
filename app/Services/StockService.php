<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\StockHistory;
use App\Models\StockPurchase;
use App\Models\Transaction;
use App\Models\User;
use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Support\DecimalMath;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockService
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly SupplierPayableService $supplierPayableService,
        private readonly InventoryValuationService $inventoryValuationService,
        private readonly AccountingLedgerService $accountingLedgerService,
        private readonly AccountingPeriodService $accountingPeriodService,
    )
    {
    }

    public const MANUAL_TYPES = [
        'adjustment_in',
        'adjustment_out',
        'damaged',
    ];

    public const ALL_TYPES = [
        'initial_stock',
        ...self::MANUAL_TYPES,
        'stock_opname',
        'transfer_in',
        'transfer_out',
        'sale',
        'sale_void',
    ];

    public function adjustStock(
        User $user,
        Outlet $outlet,
        Product $product,
        string $type,
        mixed $quantity,
        string $reason,
        ?string $notes = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $idempotencyKey = null,
    ): StockHistory {
        $this->assertOwner($user);

        if (! in_array($type, self::MANUAL_TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => 'Jenis perubahan stok tidak diizinkan.',
            ]);
        }

        if ($quantity <= 0) {
            throw ValidationException::withMessages([
                'quantity' => 'Jumlah harus lebih besar dari 0.',
            ]);
        }

        if (! $product->is_active) {
            throw ValidationException::withMessages([
                'product' => 'Produk nonaktif tidak dapat disesuaikan stoknya.',
            ]);
        }

        if (! $idempotencyKey) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Idempotency key wajib diisi.',
            ]);
        }

        $this->assertUserCanAccessOutlet($user, $outlet);

        return DB::transaction(function () use ($user, $outlet, $product, $type, $quantity, $reason, $notes, $referenceType, $referenceId, $idempotencyKey): StockHistory {
            $this->accountingPeriodService->assertPostingAllowed($outlet, now()->toDateString(), 'accounting');
            $journalDate = now()->toDateString();
            $this->assertAdjustmentAccountingAvailable($outlet->id, $journalDate);
            $accounts = $this->adjustmentAccounts($type);
            $valuation = $this->inventoryValuationService->lockBalance($outlet, $product);
            $averageCost = $valuation?->average_cost === null
                ? null
                : DecimalMath::parse($valuation->average_cost, 2);

            if ($valuation === null || $averageCost === null || $averageCost <= 0) {
                throw ValidationException::withMessages([
                    'valuation' => 'Biaya rata-rata persediaan belum tersedia. Gunakan alur pembelian stok terlebih dahulu.',
                ]);
            }

            if (StockHistory::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'Penyesuaian stok yang sama sudah diproses.',
                ]);
            }

            $stock = $this->lockStock($outlet->id, $product->id);
            $quantityValue = $this->positiveQuantity($quantity);
            $quantityBefore = DecimalMath::parse($stock->quantity, 3);
            $change = $this->changeValue($type, $quantityValue);
            $quantityAfter = $quantityBefore + $change;

            if ($quantityAfter < 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'Stok tidak boleh negatif.',
                ]);
            }

            $stock->quantity = DecimalMath::format($quantityAfter, 3);
            $stock->save();

            try {
                $history = StockHistory::create([
                    'outlet_id' => $outlet->id,
                    'product_id' => $product->id,
                    'user_id' => $user->id,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'type' => $type,
                    'idempotency_key' => $idempotencyKey,
                    'quantity_before' => DecimalMath::format($quantityBefore, 3),
                    'quantity_change' => DecimalMath::format($change, 3),
                    'quantity_after' => DecimalMath::format($quantityAfter, 3),
                    'reason' => $reason,
                    'notes' => $notes,
                ]);
            } catch (QueryException $exception) {
                if ($exception->getCode() === '23000') {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Penyesuaian stok yang sama sudah diproses.',
                    ]);
                }

                throw $exception;
            }

            $movement = in_array($type, ['adjustment_in'], true)
                ? $this->inventoryValuationService->receive(
                    $outlet,
                    $product,
                    DecimalMath::format($quantityValue, 3),
                    DecimalMath::format($averageCost, 2),
                    $type,
                    StockHistory::class,
                    $history->id,
                    $idempotencyKey,
                    $reason,
                )
                : $this->inventoryValuationService->issue(
                    $outlet,
                    $product,
                    DecimalMath::format($quantityValue, 3),
                    $type,
                    StockHistory::class,
                    $history->id,
                    $idempotencyKey,
                    $reason,
                );

            $amount = DecimalMath::format(abs(DecimalMath::parse($movement->value_change, 2)), 2);
            $this->accountingLedgerService->createJournal(
                $outlet,
                $journalDate,
                'stock_adjustment',
                'Penyesuaian stok: '.$reason,
                $type === 'adjustment_in'
                    ? [
                        ['account_id' => $accounts['inventory'], 'debit' => $amount, 'credit' => '0.00', 'description' => 'Penambahan persediaan'],
                        ['account_id' => $accounts['gain'], 'debit' => '0.00', 'credit' => $amount, 'description' => 'Keuntungan penyesuaian persediaan'],
                    ]
                    : [
                        ['account_id' => $accounts['expense'], 'debit' => $amount, 'credit' => '0.00', 'description' => $type === 'damaged' ? 'Beban barang rusak' : 'Beban selisih stok'],
                        ['account_id' => $accounts['inventory'], 'debit' => '0.00', 'credit' => $amount, 'description' => 'Pengurangan persediaan'],
                    ],
                $user,
                StockHistory::class,
                $history->id,
            );

            return $history;
        });
    }

    public function initializeStock(
        User $user,
        Outlet $outlet,
        Product $product,
        mixed $quantity,
        mixed $minimumStock,
        ?string $reason = 'Initial stock',
        ?string $notes = null,
        bool $allowUnvaluedBootstrap = false,
    ): StockHistory {
        if (! $allowUnvaluedBootstrap) {
            $this->assertValuationMutationFrozen();
        }

        return DB::transaction(function () use ($user, $outlet, $product, $quantity, $minimumStock, $reason, $notes): StockHistory {
            $this->assertUserCanAccessOutlet($user, $outlet);

            $stock = $this->lockStock($outlet->id, $product->id);
            $quantityValue = $this->nonNegativeQuantity($quantity);
            $minimumValue = $this->nonNegativeQuantity($minimumStock);
            $quantityBefore = DecimalMath::parse($stock->quantity, 3);
            $stock->minimum_stock = DecimalMath::format($minimumValue, 3);
            $stock->quantity = DecimalMath::format($quantityValue, 3);
            $stock->save();

            return StockHistory::create([
                'outlet_id' => $outlet->id,
                'product_id' => $product->id,
                'user_id' => $user->id,
                'reference_type' => null,
                'reference_id' => null,
                'type' => 'initial_stock',
                'quantity_before' => DecimalMath::format($quantityBefore, 3),
                'quantity_change' => DecimalMath::format($quantityValue - $quantityBefore, 3),
                'quantity_after' => DecimalMath::format($quantityValue, 3),
                'reason' => $reason,
                'notes' => $notes,
            ]);
        });
    }

    public function initializeProductStocks(Product $product): void
    {
        OutletProductStock::firstOrCreate(
            [
                'outlet_id' => $this->singleOutletService->getDefaultOutletId(),
                'product_id' => $product->id,
            ],
            [
                'quantity' => 0,
                'minimum_stock' => 0,
            ]
        );
    }

    public function purchaseStock(
        User $user,
        Outlet $outlet,
        Product $product,
        mixed $quantity,
        mixed $unitCost,
        string $purchaseDate,
        ?string $paymentMethod,
        ?string $notes = null,
        ?int $supplierId = null,
        ?string $invoiceNumber = null,
        ?string $dueDate = null,
        ?string $idempotencyKey = null,
        mixed $sellingPrice = null,
    ): StockPurchase
    {
        $this->assertUserCanAccessOutlet($user, $outlet);

        if (blank($idempotencyKey)) {
            throw ValidationException::withMessages(['idempotency_key' => 'Idempotency key pembelian wajib diisi.']);
        }

        if ($paymentMethod === 'credit') {
            throw ValidationException::withMessages([
                'payment_method' => 'Pembelian kredit/utang supplier tidak tersedia pada sistem saat ini.',
            ]);
        }

        return DB::transaction(function () use ($user, $outlet, $product, $quantity, $unitCost, $purchaseDate, $paymentMethod, $notes, $supplierId, $invoiceNumber, $dueDate, $idempotencyKey, $sellingPrice): StockPurchase {
            $this->accountingPeriodService->assertPostingAllowed($outlet, $purchaseDate, 'purchase_date');
            $accountingActive = $this->supplierPayableService->hasActiveAccounting($outlet->id);
            if ($accountingActive && ! in_array($paymentMethod, ['cash', 'qris', 'transfer', 'credit'], true)) {
                throw ValidationException::withMessages(['payment_method' => 'Metode pembayaran wajib dipilih saat pembukuan aktif.']);
            }
            if ($accountingActive && $purchaseDate < $this->supplierPayableService->cutoverDate($outlet->id)?->toDateString()) {
                throw ValidationException::withMessages(['purchase_date' => 'Pembelian tidak boleh dicatat sebelum tanggal cutover.']);
            }
            if ($paymentMethod === 'credit' && (! $supplierId || ! $dueDate)) {
                throw ValidationException::withMessages(['supplier_id' => 'Supplier dan tanggal jatuh tempo wajib untuk pembelian kredit.']);
            }
            if ($paymentMethod === 'credit' && ! $accountingActive) {
                throw ValidationException::withMessages(['accounting' => 'Pembukuan belum aktif. Pembelian kredit belum dapat digunakan.']);
            }

            $quantityValue = $this->positiveQuantity($quantity);
            $unitCostValue = $this->positiveMoney($unitCost);
            if (StockPurchase::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['idempotency_key' => 'Pembelian stok yang sama sudah pernah diproses.']);
            }

            try {
                $purchase = StockPurchase::create([
                    'outlet_id' => $outlet->id,
                    'product_id' => $product->id,
                    'user_id' => $user->id,
                    'supplier_id' => $supplierId,
                    'invoice_number' => $invoiceNumber,
                    'idempotency_key' => $idempotencyKey,
                    'quantity' => DecimalMath::format($quantityValue, 3),
                    'unit_cost' => DecimalMath::format($unitCostValue, 2),
                    'total_cost' => DecimalMath::format(DecimalMath::multiply($quantityValue, $unitCostValue, 1000), 2),
                    'purchase_date' => $purchaseDate,
                    'due_date' => $dueDate,
                    'payment_method' => $paymentMethod,
                    'notes' => $notes,
                ]);
            } catch (QueryException $exception) {
                if ($exception->getCode() === '23000') {
                    throw ValidationException::withMessages(['idempotency_key' => 'Pembelian stok yang sama sudah diproses.']);
                }

                throw $exception;
            }

            $this->inventoryValuationService->receive(
                $outlet,
                $product,
                DecimalMath::format($quantityValue, 3),
                DecimalMath::format($unitCostValue, 2),
                'stock_purchase',
                StockPurchase::class,
                $purchase->id,
                null,
                $notes,
            );

            $stock = $this->lockStock($outlet->id, $product->id);
            $before = DecimalMath::parse($stock->quantity, 3);
            $after = $before + $quantityValue;
            $stock->quantity = DecimalMath::format($after, 3);
            $stock->save();

            if ($accountingActive) {
                if ($paymentMethod === 'credit') {
                    $this->supplierPayableService->createFromStockPurchase($user, $purchase, $supplierId, $dueDate);
                    $this->supplierPayableService->recordStockPurchaseJournal($user, $purchase, 'payable');
                } else {
                    $this->supplierPayableService->recordStockPurchaseJournal(
                        $user,
                        $purchase,
                        $paymentMethod === 'cash' ? 'cash' : 'bank'
                    );
                }
            }

            StockHistory::create([
                'outlet_id' => $outlet->id,
                'product_id' => $product->id,
                'user_id' => $user->id,
                'reference_type' => StockPurchase::class,
                'reference_id' => $purchase->id,
                'type' => 'restock',
                'quantity_before' => DecimalMath::format($before, 3),
                'quantity_change' => DecimalMath::format($quantityValue, 3),
                'quantity_after' => DecimalMath::format($after, 3),
                'reason' => 'Pembelian stok',
                'notes' => $notes,
            ]);

            $this->refreshProductMasterPrices($product, $sellingPrice);

            return $purchase->load(['outlet', 'product', 'user']);
        });
    }

    public function updatePurchase(User $user, StockPurchase $purchase, array $data): StockPurchase
    {
        $this->assertOwner($user);
        $this->assertUserCanAccessOutlet($user, $purchase->outlet);

        return DB::transaction(function () use ($purchase, $data, $user): StockPurchase {
            $purchase = StockPurchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $this->assertPurchaseMutable($purchase);
            $oldQuantity = $this->positiveQuantity($purchase->quantity);
            $newQuantity = $this->positiveQuantity($data['quantity']);
            $stock = $this->lockStock($purchase->outlet_id, $purchase->product_id);
            $quantityBefore = DecimalMath::parse($stock->quantity, 3);
            $quantityChange = $newQuantity - $oldQuantity;
            $quantityAfter = $quantityBefore + $quantityChange;

            if ($quantityAfter < 0) {
                throw ValidationException::withMessages(['quantity' => 'Perubahan pembelian membuat stok menjadi negatif.']);
            }

            $stock->quantity = DecimalMath::format($quantityAfter, 3);
            $stock->save();
            $unitCost = $this->positiveMoney($data['unit_cost']);
            $purchase->update([
                'quantity' => DecimalMath::format($newQuantity, 3),
                'unit_cost' => DecimalMath::format($unitCost, 2),
                'total_cost' => DecimalMath::format(DecimalMath::multiply($newQuantity, $unitCost, 1000), 2),
                'purchase_date' => $data['purchase_date'],
                'payment_method' => $data['payment_method'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            StockHistory::create([
                'outlet_id' => $purchase->outlet_id,
                'product_id' => $purchase->product_id,
                'user_id' => $user->id,
                'reference_type' => StockPurchase::class,
                'reference_id' => $purchase->id,
                'type' => 'restock',
                'quantity_before' => DecimalMath::format($quantityBefore, 3),
                'quantity_change' => DecimalMath::format($quantityChange, 3),
                'quantity_after' => DecimalMath::format($quantityAfter, 3),
                'reason' => 'Koreksi pembelian stok',
                'notes' => 'Perubahan pembelian legacy yang belum terhubung ke pembukuan.',
            ]);
            $this->refreshProductMasterPrices($purchase->product, $data['selling_price'] ?? null);

            return $purchase->fresh(['outlet', 'product', 'user']);
        });
    }

    public function deletePurchase(User $user, StockPurchase $purchase): void
    {
        $this->assertOwner($user);
        $this->assertUserCanAccessOutlet($user, $purchase->outlet);

        DB::transaction(function () use ($purchase, $user): void {
            $purchase = StockPurchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $this->assertPurchaseMutable($purchase);
            $stock = $this->lockStock($purchase->outlet_id, $purchase->product_id);
            $quantityBefore = DecimalMath::parse($stock->quantity, 3);
            $quantityAfter = $quantityBefore - $this->positiveQuantity($purchase->quantity);
            if ($quantityAfter < 0) {
                throw ValidationException::withMessages(['purchase' => 'Pembelian tidak dapat dihapus karena stok saat ini tidak mencukupi untuk koreksi.']);
            }
            $stock->quantity = DecimalMath::format($quantityAfter, 3);
            $stock->save();
            $product = $purchase->product;
            $purchase->delete();
            StockHistory::create([
                'outlet_id' => $purchase->outlet_id,
                'product_id' => $purchase->product_id,
                'user_id' => $user->id,
                'reference_type' => StockPurchase::class,
                'reference_id' => $purchase->id,
                'type' => 'restock',
                'quantity_before' => DecimalMath::format($quantityBefore, 3),
                'quantity_change' => DecimalMath::format(-$this->positiveQuantity($purchase->quantity), 3),
                'quantity_after' => DecimalMath::format($quantityAfter, 3),
                'reason' => 'Penghapusan pembelian stok legacy',
                'notes' => 'Pembelian belum terhubung ke pembukuan dan dihapus dengan koreksi stok.',
            ]);
            $this->refreshProductMasterPrices($product);
        });
    }

    private function assertPurchaseMutable(StockPurchase $purchase): void
    {
        $hasMovement = \App\Models\InventoryValuationMovement::query()->where('source_type', StockPurchase::class)->where('source_id', $purchase->id)->exists();
        $hasJournal = \App\Models\JournalEntry::query()->where('reference_type', StockPurchase::class)->where('reference_id', $purchase->id)->exists();
        $hasPayable = DB::table('supplier_payables')->where('source_type', StockPurchase::class)->where('source_id', $purchase->id)->exists();
        $hasPayment = DB::table('payable_payments')->whereIn('supplier_payable_id', function ($query) use ($purchase): void {
            $query->select('id')->from('supplier_payables')->where('source_type', StockPurchase::class)->where('source_id', $purchase->id);
        })->exists();

        if ($hasMovement || $hasJournal || $hasPayable || $hasPayment) {
            throw ValidationException::withMessages([
                'purchase' => 'Pembelian ini sudah terhubung dengan stok atau pembukuan sehingga tidak aman diedit/dihapus. Gunakan koreksi akuntansi yang sesuai.',
            ]);
        }
    }

    private function refreshProductMasterPrices(Product $product, mixed $sellingPrice = null): void
    {
        $latest = StockPurchase::query()->where('product_id', $product->id)->orderByDesc('purchase_date')->orderByDesc('id')->first();
        $attributes = ['purchase_price' => $latest ? DecimalMath::format($this->positiveMoney($latest->unit_cost), 2) : null];
        if ($sellingPrice !== null && $sellingPrice !== '') {
            $parsed = $this->nonNegativeMoney($sellingPrice);
            $attributes['selling_price'] = DecimalMath::format($parsed, 2);
        }
        $product->update($attributes);
    }

    private function nonNegativeMoney(mixed $value): int
    {
        try { $parsed = DecimalMath::parse($value, 2); } catch (\InvalidArgumentException) { throw ValidationException::withMessages(['selling_price' => 'Harga jual harus berupa nominal yang valid.']); }
        if ($parsed < 0) throw ValidationException::withMessages(['selling_price' => 'Harga jual tidak boleh negatif.']);
        return $parsed;
    }
    public function updateMinimumStock(User $user, OutletProductStock $stock, mixed $minimumStock): OutletProductStock
    {
        $this->assertUserCanAccessOutlet($user, $stock->outlet);

        return DB::transaction(function () use ($stock, $minimumStock): OutletProductStock {
            $lockedStock = OutletProductStock::whereKey($stock->id)->lockForUpdate()->firstOrFail();
            $lockedStock->minimum_stock = DecimalMath::format($this->nonNegativeQuantity($minimumStock), 3);
            $lockedStock->save();

            return $lockedStock;
        });
    }

    public function restoreVoidedSale(User $user, Transaction $transaction): void
    {
        $this->assertUserCanAccessOutlet($user, $transaction->outlet);

        $transaction->loadMissing('items');
        $items = $transaction->items->sortBy('product_id')->values();

        foreach ($items as $item) {
            $existing = StockHistory::query()
                ->where('outlet_id', $transaction->outlet_id)
                ->where('product_id', $item->product_id)
                ->where('reference_type', Transaction::class)
                ->where('reference_id', $transaction->id)
                ->where('type', 'sale_void')
                ->lockForUpdate()
                ->exists();

            if ($existing) {
                throw ValidationException::withMessages(['transaction' => 'Stok transaksi ini sudah pernah dikembalikan.']);
            }

            $stock = $this->lockStock($transaction->outlet_id, $item->product_id);
            $before = DecimalMath::parse($stock->quantity, 3);
            $change = DecimalMath::parse($item->quantity, 3);
            $after = $before + $change;
            $stock->quantity = DecimalMath::format($after, 3);
            $stock->save();

            StockHistory::create([
                'outlet_id' => $transaction->outlet_id,
                'product_id' => $item->product_id,
                'user_id' => $user->id,
                'reference_type' => Transaction::class,
                'reference_id' => $transaction->id,
                'type' => 'sale_void',
                'quantity_before' => DecimalMath::format($before, 3),
                'quantity_change' => DecimalMath::format($change, 3),
                'quantity_after' => DecimalMath::format($after, 3),
                'reason' => 'Pembatalan transaksi '.$transaction->invoice_number,
                'notes' => 'Stok dikembalikan melalui void transaksi.',
            ]);
        }
    }

    public function lockStock(int $outletId, int $productId): OutletProductStock
    {
        $stock = OutletProductStock::where('outlet_id', $outletId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->first();

        if ($stock) {
            return $stock;
        }

        OutletProductStock::create([
            'outlet_id' => $outletId,
            'product_id' => $productId,
            'quantity' => 0,
            'minimum_stock' => 0,
        ]);

        return OutletProductStock::where('outlet_id', $outletId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function assertValuationMutationFrozen(): void
    {
        throw ValidationException::withMessages([
            'valuation' => 'Penyesuaian stok sementara dinonaktifkan sampai integrasi valuasi persediaan selesai.',
        ]);
    }

    private function assertAdjustmentAccountingAvailable(int $outletId, string $journalDate): void
    {
        if (! $this->supplierPayableService->hasActiveAccounting($outletId)) {
            throw ValidationException::withMessages([
                'accounting' => 'Pembukuan belum aktif. Saldo awal dan tanggal cutover harus diposting sebelum penyesuaian stok.',
            ]);
        }

        $setting = AccountingSetting::query()->where('outlet_id', $outletId)->first();
        if ($setting?->closed_through_date && $journalDate <= $setting->closed_through_date->toDateString()) {
            throw ValidationException::withMessages([
                'accounting' => 'Periode akuntansi sudah ditutup sampai '.$setting->closed_through_date->format('d-m-Y').'.',
            ]);
        }
    }

    private function adjustmentAccounts(string $type): array
    {
        $codes = ['inventory' => '1100'];
        if ($type === 'adjustment_in') {
            $codes['gain'] = '4100';
        } else {
            $codes['expense'] = $type === 'damaged' ? '6100' : '6110';
        }
        $accounts = [];

        foreach ($codes as $key => $code) {
            $account = AccountingAccount::query()
                ->where('code', $code)
                ->where('is_active', true)
                ->first();

            if (! $account) {
                throw ValidationException::withMessages([
                    'accounting' => "Akun {$code} belum tersedia atau tidak aktif. Jalankan seeder akun setelah meninjau perubahan.",
                ]);
            }

            $accounts[$key] = (int) $account->id;
        }

        return $accounts;
    }

    private function changeValue(string $type, int $quantity): int
    {
        return in_array($type, ['adjustment_out', 'damaged', 'processed', 'return_out'], true)
            ? -abs($quantity)
            : abs($quantity);
    }

    private function positiveQuantity(mixed $value): int
    {
        $parsed = $this->nonNegativeQuantity($value);
        if ($parsed <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah harus lebih besar dari 0.']);
        }

        return $parsed;
    }

    private function nonNegativeQuantity(mixed $value): int
    {
        try {
            $parsed = DecimalMath::parse($value, 3);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah harus berupa angka dengan maksimal 3 desimal.']);
        }

        if ($parsed < 0) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah tidak boleh negatif.']);
        }

        return $parsed;
    }

    private function positiveMoney(mixed $value): int
    {
        try {
            $parsed = DecimalMath::parse($value, 2);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['unit_cost' => 'Harga beli harus berupa nominal yang valid.']);
        }

        if ($parsed <= 0) {
            throw ValidationException::withMessages(['unit_cost' => 'Harga beli harus lebih besar dari nol.']);
        }

        return $parsed;
    }

    private function assertUserCanAccessOutlet(User $user, Outlet $outlet): void
    {
        if ((int) $outlet->id !== $this->singleOutletService->getDefaultOutletId()) {
            throw new AuthorizationException('Anda hanya dapat mengakses toko utama.');
        }

        if ($user->role === 'owner' || ($user->role === 'cashier' && (int) $user->outlet_id === (int) $outlet->id)) {
            return;
        }

        throw new AuthorizationException('Anda tidak memiliki akses ke toko ini.');
    }

    private function assertOwner(User $user): void
    {
        if ($user->role !== 'owner') {
            throw new AuthorizationException('Hanya owner yang dapat melakukan penyesuaian stok manual.');
        }
    }
}
