<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\InventoryValuationBalance;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\ProductionBatch;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\StockHistory;
use App\Models\User;
use App\Support\DecimalMath;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductionService
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly StockService $stockService,
        private readonly InventoryValuationService $inventoryValuationService,
        private readonly AccountingLedgerService $accountingLedgerService,
        private readonly AccountingPeriodService $accountingPeriodService,
        private readonly SupplierPayableService $supplierPayableService,
    ) {
    }

    public function saveRecipe(User $user, array $data, ?Recipe $recipe = null): Recipe
    {
        $this->assertOwner($user);
        $outlet = $this->singleOutletService->getDefaultOutlet();
        $finished = Product::query()->active()->with('unit')->findOrFail((int) $data['finished_product_id']);
        $items = $this->normalizeRecipeItems($data['items'] ?? [], $finished);
        $output = $this->positiveQuantity($data['standard_output_quantity'] ?? null, 'standard_output_quantity');

        try {
            return DB::transaction(function () use ($outlet, $finished, $items, $output, $data, $recipe): Recipe {
                $model = $recipe?->exists ? Recipe::query()->whereKey($recipe->id)->lockForUpdate()->firstOrFail() : null;
                if ($model?->exists && (int) $model->outlet_id !== (int) $outlet->id) {
                    throw ValidationException::withMessages(['recipe' => 'Resep bukan milik outlet aktif.']);
                }

                // The database rule is intentionally retained: one recipe per finished product/outlet.
                // Reuse an unused soft-deleted recipe instead of inserting a duplicate key.
                $conflict = Recipe::withTrashed()
                    ->where('outlet_id', $outlet->id)
                    ->where('finished_product_id', $finished->id)
                    ->when($model?->exists, fn ($query) => $query->where('id', '<>', $model->id))
                    ->lockForUpdate()
                    ->first();
                if ($conflict) {
                    if ($conflict->trashed() && ! $conflict->productionBatches()->exists() && ! $model?->exists) {
                        $conflict->restore();
                        $model = $conflict;
                    } else {
                        throw ValidationException::withMessages([
                            'finished_product_id' => 'Produk jadi ini sudah memiliki resep. Silakan edit resep yang tersedia atau pilih produk jadi lainnya.',
                        ]);
                    }
                }
                $model ??= new Recipe();

                $model->fill([
                    'outlet_id' => $outlet->id,
                    'finished_product_id' => $finished->id,
                    'name' => trim((string) $data['name']),
                    'standard_output_quantity' => DecimalMath::format($output, 3),
                    'is_active' => (bool) ($data['is_active'] ?? true),
                ]);
                $model->save();
                $model->items()->delete();
                foreach ($items as $item) {
                    $model->items()->create([
                        'ingredient_product_id' => $item['product']->id,
                        'quantity_per_batch' => DecimalMath::format($item['quantity'], 3),
                    ]);
                }

                return $model->load(['finishedProduct.unit', 'items.ingredientProduct.unit']);
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                throw ValidationException::withMessages([
                    'finished_product_id' => 'Produk jadi ini sudah memiliki resep. Silakan edit resep yang tersedia atau pilih produk jadi lainnya.',
                ]);
            }
            throw $exception;
        }
    }

    public function deleteRecipe(User $user, Recipe $recipe): void
    {
        $this->assertOwner($user);
        $outlet = $this->singleOutletService->getDefaultOutlet();

        DB::transaction(function () use ($outlet, $recipe): void {
            $lockedRecipe = Recipe::query()->whereKey($recipe->id)->lockForUpdate()->firstOrFail();
            if ((int) $lockedRecipe->outlet_id !== (int) $outlet->id) {
                throw ValidationException::withMessages(['recipe' => 'Resep bukan milik outlet aktif.']);
            }
            if ($lockedRecipe->productionBatches()->exists()) {
                throw ValidationException::withMessages([
                    'recipe' => 'Resep sudah digunakan dalam produksi dan tidak dapat dihapus. Nonaktifkan atau buat resep pengganti agar histori produksi tetap utuh.',
                ]);
            }

            // Soft delete keeps the recipe record and its item relations available for audit.
            $lockedRecipe->delete();
        });
    }

    public function estimate(Recipe $recipe, mixed $outputQuantity): array
    {
        $output = $this->positiveQuantity($outputQuantity, 'output_quantity');
        $recipe->loadMissing(['items.ingredientProduct.unit']);
        $ratio = DecimalMath::multiply($output, 1000, $this->parseQuantity($recipe->standard_output_quantity));
        $items = [];
        $total = 0;

        foreach ($recipe->items as $recipeItem) {
            $quantity = DecimalMath::multiply($this->parseQuantity($recipeItem->quantity_per_batch), $ratio, 1000);
            $balance = $this->inventoryValuationService->balance($recipe->outlet_id, $recipeItem->ingredient_product_id);
            $unitCost = $balance?->average_cost === null ? null : $this->parseMoney($balance->average_cost);
            $cost = $unitCost === null ? null : DecimalMath::multiply($quantity, $unitCost, 1000);
            if ($cost !== null) {
                $total += $cost;
            }
            $items[] = compact('recipeItem', 'quantity', 'unitCost', 'cost');
        }

        return ['output' => $output, 'items' => $items, 'material_cost' => $total, 'cost_complete' => collect($items)->every(fn ($item) => $item['cost'] !== null)];
    }

    public function post(User $user, Recipe $recipe, array $data): ProductionBatch
    {
        $this->assertOwner($user);
        $idempotencyKey = (string) ($data['idempotency_key'] ?? '');
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages(['idempotency_key' => 'Idempotency key produksi wajib diisi.']);
        }

        return DB::transaction(function () use ($user, $recipe, $data, $idempotencyKey): ProductionBatch {
            $outlet = $this->singleOutletService->getDefaultOutlet();
            $lockedRecipe = Recipe::query()->with(['items.ingredientProduct.unit', 'finishedProduct.unit'])->whereKey($recipe->id)->lockForUpdate()->firstOrFail();
            if ((int) $lockedRecipe->outlet_id !== (int) $outlet->id || ! $lockedRecipe->is_active) {
                throw ValidationException::withMessages(['recipe' => 'Resep tidak aktif atau bukan milik outlet aktif.']);
            }
            if (ProductionBatch::query()->where('idempotency_key', $idempotencyKey)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['idempotency_key' => 'Batch produksi yang sama sudah diposting.']);
            }

            $date = Carbon::parse($data['production_date'])->toDateString();
            $this->assertAccountingReady($outlet, $date);
            $output = $this->positiveQuantity($data['output_quantity'], 'output_quantity');
            $standardOutput = $this->parseQuantity($lockedRecipe->standard_output_quantity);
            $ratio = DecimalMath::multiply($output, 1000, $standardOutput);
            $items = [];
            $productIds = [$lockedRecipe->finished_product_id];
            foreach ($lockedRecipe->items as $recipeItem) {
                if ((int) $recipeItem->ingredient_product_id === (int) $lockedRecipe->finished_product_id) {
                    throw ValidationException::withMessages(['items' => 'Produk jadi tidak boleh menjadi bahan resepnya sendiri.']);
                }
                if (! $recipeItem->ingredientProduct?->is_active) {
                    throw ValidationException::withMessages(['items' => 'Semua bahan resep harus aktif.']);
                }
                $quantity = DecimalMath::multiply($this->parseQuantity($recipeItem->quantity_per_batch), $ratio, 1000);
                $items[] = ['recipeItem' => $recipeItem, 'quantity' => $quantity];
                $productIds[] = $recipeItem->ingredient_product_id;
            }

            $productIds = collect($productIds)->unique()->sort()->values()->all();
            $balances = [];
            $stocks = [];
            foreach ($productIds as $productId) {
                $balances[$productId] = $this->inventoryValuationService->lockBalance($outlet, $productId);
            }
            foreach ($productIds as $productId) {
                $stocks[$productId] = $this->stockService->lockStock($outlet->id, $productId);
            }

            $materialCost = 0;
            foreach ($items as &$item) {
                $productId = $item['recipeItem']->ingredient_product_id;
                $balance = $balances[$productId];
                $stock = $stocks[$productId];
                if (! $balance || $this->parseQuantity($balance->quantity) !== $this->parseQuantity($stock->quantity)) {
                    throw ValidationException::withMessages(['stock' => 'Stok fisik dan valuasi bahan tidak konsisten.']);
                }
                $averageCost = $balance->average_cost === null ? null : $this->parseMoney($balance->average_cost);
                if ($averageCost === null || $averageCost <= 0) {
                    throw ValidationException::withMessages(['valuation' => 'HPP bahan belum tersedia; produksi ditolak.']);
                }
                $available = $this->parseQuantity($stock->quantity);
                if ($available < $item['quantity']) {
                    throw ValidationException::withMessages(['stock' => 'Stok bahan '.$item['recipeItem']->ingredientProduct->name.' tidak mencukupi.']);
                }
                $item['unitCost'] = $averageCost;
                $item['totalCost'] = DecimalMath::multiply($item['quantity'], $averageCost, 1000);
                $materialCost += $item['totalCost'];
            }
            unset($item);

            $costs = $this->normalizeAdditionalCosts($data['additional_costs'] ?? []);
            $additionalCost = array_sum(array_column($costs, 'amount'));
            $totalCost = $materialCost + $additionalCost;
            $outputUnitCost = DecimalMath::multiply($totalCost, 1000, $output);
            $batch = ProductionBatch::create([
                'outlet_id' => $outlet->id,
                'recipe_id' => $lockedRecipe->id,
                'created_by' => $user->id,
                'batch_number' => $this->nextBatchNumber($date),
                'idempotency_key' => $idempotencyKey,
                'production_date' => $date,
                'output_quantity' => DecimalMath::format($output, 3),
                'total_material_cost' => DecimalMath::format($materialCost, 2),
                'total_additional_cost' => DecimalMath::format($additionalCost, 2),
                'total_cost' => DecimalMath::format($totalCost, 2),
                'output_unit_cost' => DecimalMath::format($outputUnitCost, 2),
                'status' => 'posted',
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($costs as $cost) {
                $batch->costs()->create([
                    'description' => $cost['description'],
                    'amount' => DecimalMath::format($cost['amount'], 2),
                    'payment_method' => $cost['payment_method'],
                ]);
            }

            $journalLines = [['account_id' => $this->accountId('inventory'), 'debit' => DecimalMath::format($totalCost, 2), 'credit' => '0.00', 'description' => 'Persediaan produk jadi']];
            foreach ($items as $item) {
                $productId = $item['recipeItem']->ingredient_product_id;
                $before = $this->parseQuantity($stocks[$productId]->quantity);
                $after = $before - $item['quantity'];
                $movement = $this->inventoryValuationService->issue($outlet, $productId, DecimalMath::format($item['quantity'], 3), 'production_consume', ProductionBatch::class, $batch->id, $idempotencyKey.':ingredient:'.$productId, 'Konsumsi bahan produksi');
                $stocks[$productId]->quantity = DecimalMath::format($after, 3);
                $stocks[$productId]->save();
                StockHistory::create([
                    'outlet_id' => $outlet->id, 'product_id' => $productId, 'user_id' => $user->id,
                    'reference_type' => ProductionBatch::class, 'reference_id' => $batch->id, 'type' => 'processed',
                    'idempotency_key' => $idempotencyKey.':ingredient:'.$productId,
                    'quantity_before' => DecimalMath::format($before, 3), 'quantity_change' => DecimalMath::format(-$item['quantity'], 3),
                    'quantity_after' => DecimalMath::format($after, 3), 'reason' => 'Bahan digunakan untuk produksi '.$batch->batch_number,
                ]);
                $batch->items()->create(['product_id' => $productId, 'item_type' => 'ingredient', 'quantity' => DecimalMath::format($item['quantity'], 3), 'unit_cost' => DecimalMath::format($item['unitCost'], 2), 'total_cost' => DecimalMath::format($item['totalCost'], 2)]);
                $journalLines[] = ['account_id' => $this->accountId('inventory'), 'debit' => '0.00', 'credit' => DecimalMath::format(abs($item['totalCost']), 2), 'description' => 'Konsumsi bahan produksi'];
            }

            $finishedId = $lockedRecipe->finished_product_id;
            $finishedBefore = $this->parseQuantity($stocks[$finishedId]->quantity);
            $finishedAfter = $finishedBefore + $output;
            $this->inventoryValuationService->receiveAtTotalValue(
                $outlet,
                $finishedId,
                DecimalMath::format($output, 3),
                DecimalMath::format($totalCost, 2),
                DecimalMath::format($outputUnitCost, 2),
                'production_output',
                ProductionBatch::class,
                $batch->id,
                $idempotencyKey.':output',
                'Produk jadi hasil produksi',
            );
            $stocks[$finishedId]->quantity = DecimalMath::format($finishedAfter, 3);
            $stocks[$finishedId]->save();
            StockHistory::create([
                'outlet_id' => $outlet->id, 'product_id' => $finishedId, 'user_id' => $user->id,
                'reference_type' => ProductionBatch::class, 'reference_id' => $batch->id, 'type' => 'production_output',
                'idempotency_key' => $idempotencyKey.':output', 'quantity_before' => DecimalMath::format($finishedBefore, 3),
                'quantity_change' => DecimalMath::format($output, 3), 'quantity_after' => DecimalMath::format($finishedAfter, 3),
                'reason' => 'Produk jadi hasil produksi '.$batch->batch_number,
            ]);
            $batch->items()->create(['product_id' => $finishedId, 'item_type' => 'output', 'quantity' => DecimalMath::format($output, 3), 'unit_cost' => DecimalMath::format($outputUnitCost, 2), 'total_cost' => DecimalMath::format($totalCost, 2)]);

            foreach ($costs as $cost) {
                $journalLines[] = ['account_id' => $this->accountId($cost['payment_method'] === 'cash' ? 'cash' : 'bank'), 'debit' => '0.00', 'credit' => DecimalMath::format($cost['amount'], 2), 'description' => $cost['description']];
            }
            $this->accountingLedgerService->createJournal($outlet, $date, 'production', 'Produksi '.$batch->batch_number, $journalLines, $user, ProductionBatch::class, $batch->id);

            return $batch->load(['recipe.finishedProduct.unit', 'items.product.unit', 'costs']);
        });
    }

    private function normalizeRecipeItems(array $items, Product $finished): array
    {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Minimal satu bahan harus dipilih.']);
        }
        $normalized = [];
        $seen = [];
        foreach ($items as $index => $item) {
            $product = Product::query()->active()->with('unit')->find((int) ($item['ingredient_product_id'] ?? 0));
            if (! $product || $product->id === $finished->id) {
                throw ValidationException::withMessages(["items.$index.ingredient_product_id" => 'Bahan tidak valid atau sama dengan produk jadi.']);
            }
            if (isset($seen[$product->id])) {
                throw ValidationException::withMessages(["items.$index.ingredient_product_id" => 'Bahan tidak boleh dipilih dua kali.']);
            }
            $seen[$product->id] = true;
            $normalized[] = ['product' => $product, 'quantity' => $this->positiveQuantity($item['quantity_per_batch'] ?? null, "items.$index.quantity_per_batch")];
        }
        return $normalized;
    }

    private function normalizeAdditionalCosts(array $costs): array
    {
        $result = [];
        foreach ($costs as $index => $cost) {
            $amount = $this->positiveMoney($cost['amount'] ?? null, "additional_costs.$index.amount");
            $method = $cost['payment_method'] ?? null;
            if (! in_array($method, ['cash', 'bank'], true)) {
                throw ValidationException::withMessages(["additional_costs.$index.payment_method" => 'Sumber pembayaran biaya tambahan wajib Tunai atau Bank/QRIS.']);
            }
            $result[] = ['description' => trim((string) ($cost['description'] ?? 'Biaya tambahan')), 'amount' => $amount, 'payment_method' => $method];
        }
        return $result;
    }

    private function assertAccountingReady(Outlet $outlet, string $date): void
    {
        if (! $this->supplierPayableService->hasActiveAccounting($outlet->id)) {
            throw ValidationException::withMessages(['accounting' => 'Pembukuan belum aktif; produksi belum dapat diposting.']);
        }
        $this->accountingPeriodService->assertPostingAllowed($outlet, $date, 'production_date');
        $this->accountId('inventory');
    }

    private function nextBatchNumber(string $date): string
    {
        $prefix = 'PRD-'.str_replace('-', '', $date).'-';
        $latest = ProductionBatch::query()->where('batch_number', 'like', $prefix.'%')->lockForUpdate()->orderByDesc('batch_number')->value('batch_number');
        $sequence = $latest && preg_match('/-(\d+)$/', $latest, $matches) ? ((int) $matches[1]) + 1 : 1;
        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    private function accountId(string $subtype): int
    {
        $account = AccountingAccount::query()->where('subtype', $subtype)->where('is_active', true)->first();
        if (! $account) {
            throw ValidationException::withMessages(['accounting' => "Akun {$subtype} belum tersedia atau tidak aktif."]);
        }
        return (int) $account->id;
    }

    private function positiveQuantity(mixed $value, string $key): int
    {
        $parsed = $this->parseQuantity($value);
        if ($parsed <= 0) throw ValidationException::withMessages([$key => 'Jumlah harus lebih besar dari nol.']);
        return $parsed;
    }

    private function parseQuantity(mixed $value): int
    {
        try { return DecimalMath::parse($value, 3); } catch (\InvalidArgumentException) { throw ValidationException::withMessages(['quantity' => 'Quantity harus berupa angka dengan maksimal 3 desimal.']); }
    }

    private function positiveMoney(mixed $value, string $key): int
    {
        try { $parsed = DecimalMath::parse($value, 2); } catch (\InvalidArgumentException) { throw ValidationException::withMessages([$key => 'Nominal biaya tidak valid.']); }
        if ($parsed <= 0) throw ValidationException::withMessages([$key => 'Nominal biaya harus lebih besar dari nol.']);
        return $parsed;
    }

    private function parseMoney(mixed $value): int
    {
        try { return DecimalMath::parse($value, 2); } catch (\InvalidArgumentException) { throw ValidationException::withMessages(['valuation' => 'Biaya valuasi tidak valid.']); }
    }

    private function assertOwner(User $user): void
    {
        abort_unless($user->role === 'owner', 403);
    }
}
