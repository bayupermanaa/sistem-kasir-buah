<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\InventoryValuationBalance;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\Unit;
use App\Models\User;
use App\Support\DecimalMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Database adapter for the client workbook. It is intentionally explicit:
 * callers must pass a verified testing connection and an existing owner.
 */
class ClientExcelDatasetPostingAdapter
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly ProductionService $productionService,
        private readonly TransactionService $transactionService,
        private readonly ExpenseAccountingService $expenseAccountingService,
        private readonly OpeningBalanceService $openingBalanceService,
        private readonly InventoryValuationService $valuationService,
    ) {
    }

    public function postMasterAndOpening(User $owner, Outlet $outlet, array $plan): array
    {
        if ($owner->role !== 'owner' || (int) $owner->outlet_id !== (int) $outlet->id) {
            throw ValidationException::withMessages(['user' => 'Importer wajib menggunakan Owner outlet aktif.']);
        }

        return DB::transaction(function () use ($owner, $outlet, $plan): array {
            $categories = [];
            $units = [];
            $products = [];
            foreach ($plan['master_products'] as $source) {
                $categoryName = trim($source['category']) ?: 'Buah Segar';
                $category = $categories[$categoryName] ??= Category::query()->firstOrCreate(
                    ['slug' => str($categoryName)->slug()->toString()],
                    ['name' => $categoryName, 'is_active' => true]
                );
                $unitName = trim($source['unit']) ?: 'Kg';
                $unitKey = strtolower($unitName);
                $unit = $units[$unitKey] ??= Unit::query()->firstOrCreate(
                    ['name' => ucfirst($unitName)],
                    ['symbol' => ucfirst($unitName), 'type' => $unitKey === 'kg' ? 'weight' : 'count', 'is_active' => true]
                );
                if ((string) $unit->type !== ($unitKey === 'kg' ? 'weight' : 'count')) {
                    throw ValidationException::withMessages(['unit' => "Tipe satuan sumber {$unitName} tidak sesuai dengan master."]);
                }
                $product = Product::query()->withTrashed()->where('code', $source['code'])->first();
                if ($product && ($product->category_id !== $category->id || $product->unit_id !== $unit->id)) {
                    throw ValidationException::withMessages(['product' => "Kode produk {$source['code']} sudah dipakai dengan master berbeda."]);
                }
                $product ??= new Product(['code' => $source['code']]);
                $product->fill([
                    'category_id' => $category->id,
                    'unit_id' => $unit->id,
                    'name' => $source['name'],
                    'purchase_price' => $source['purchase_price'],
                    'selling_price' => $source['selling_price'],
                    'is_active' => true,
                ]);
                $product->deleted_at = null;
                $product->save();
                $this->stockService->initializeProductStocks($product);
                $products[$source['code']] = $product->fresh('unit');
            }

            $openingInventory = 0;
            foreach ($plan['master_products'] as $source) {
                $openingInventory += DecimalMath::multiply(
                    DecimalMath::parse($source['opening_quantity'], 3),
                    DecimalMath::parse($source['purchase_price'], 2),
                    1000
                );
            }
            if ($openingInventory !== 1822500000) {
                throw ValidationException::withMessages([
                    'opening_balance' => 'Nilai stok awal sumber tidak sama dengan saldo persediaan yang disetujui; import dihentikan tanpa posting.',
                ]);
            }

            foreach ($plan['master_products'] as $source) {
                $this->stockService->initializeStock($owner, $outlet, $products[$source['code']], $source['opening_quantity'], '0.000', 'Saldo stok awal dataset sumber', null, true);
            }
            $opening = $this->openingBalanceService->post($owner, $outlet, '2026-08-01', [
                'cash_balance' => '25000000.00',
                'bank_balance' => '35000000.00',
                'inventory_balance' => '18225000.00',
                'fixed_asset_balance' => '0.00',
                'liabilities_balance' => '0.00',
                'capital_balance' => '78225000.00',
            ]);
            foreach ($plan['master_products'] as $source) {
                $this->valuationService->recordOpeningBalance(
                    $outlet,
                    $products[$source['code']],
                    $source['opening_quantity'],
                    DecimalMath::format(DecimalMath::multiply(DecimalMath::parse($source['opening_quantity'], 3), DecimalMath::parse($source['purchase_price'], 2), 1000), 2),
                    JournalEntry::class,
                    $opening->id,
                    'Saldo valuasi awal dari workbook klien'
                );
            }
            $recipeMap = [];
            foreach ($plan['recipes'] as $source) {
                $finished = $products[$source['finished_product_code']] ?? null;
                if (! $finished) throw ValidationException::withMessages(['recipe' => 'Produk jadi resep tidak ditemukan.']);
                $items = [];
                foreach ($source['items'] as $item) {
                    $ingredient = $products[$item['product_code']] ?? null;
                    if (! $ingredient) throw ValidationException::withMessages(['recipe' => 'Bahan resep tidak ditemukan.']);
                    $items[] = ['ingredient_product_id' => $ingredient->id, 'quantity_per_batch' => $item['quantity_per_batch']];
                }
                $recipeMap[$source['code']] = $this->productionService->saveRecipe($owner, [
                    'finished_product_id' => $finished->id,
                    'name' => $source['name'],
                    'standard_output_quantity' => $source['standard_output_quantity'],
                    'is_active' => true,
                    'items' => $items,
                ]);
            }

            return ['products' => $products, 'recipes' => $recipeMap, 'opening_balance' => $opening];
        });
    }

    public function postOperationalPlan(User $owner, Outlet $outlet, array $plan, array $master): array
    {
        $products = Product::query()->get()->keyBy('code');
        $recipes = Recipe::query()->where('outlet_id', $outlet->id)->get()->keyBy('id');
        $posted = ['purchase' => 0, 'production' => 0, 'sale' => 0, 'expense' => 0];
        $previousNow = Carbon::getTestNow();

        try {
            foreach ($plan['events'] as $event) {
                if (! in_array($event['type'], ['purchase', 'production', 'sale', 'expense'], true)) continue;
                Carbon::setTestNow(Carbon::parse($event['date'].' '.$event['time']));
                try {
                    DB::transaction(function () use ($event, $owner, $outlet, &$posted, $products, $recipes): void {
                    $data = $event['data'];
                    if ($event['type'] === 'purchase') {
                        $product = $products->get($data['product_code']);
                        if (! $product) throw ValidationException::withMessages(['product' => 'Produk pembelian tidak ditemukan.']);
                        $purchasePayment = $data['payment_method'] === 'bank' ? 'transfer' : $data['payment_method'];
                        $this->stockService->purchaseStock($owner, $outlet, $product, $data['quantity'], $data['unit_cost'], $event['date'], $purchasePayment, 'Import workbook '.$data['source_reference'], null, $data['invoice_number'], null, $this->compactUuid($data['source_reference']), null);
                    } elseif ($event['type'] === 'production') {
                        $recipe = $recipes->first(fn (Recipe $item): bool => $item->finished_product_id === ($products->get($data['finished_product_code'])?->id));
                        if (! $recipe) throw ValidationException::withMessages(['recipe' => 'Resep produksi tidak ditemukan.']);
                        $this->productionService->post($owner, $recipe, ['output_quantity' => $data['output_quantity'], 'production_date' => $event['date'], 'idempotency_key' => $this->compactKey($data['source_reference']), 'additional_costs' => []]);
                    } elseif ($event['type'] === 'sale') {
                        $items = array_map(function (array $item) use ($products): array {
                            $product = $products->get($item['product_code']);
                            if (! $product) throw ValidationException::withMessages(['product' => 'Produk penjualan tidak ditemukan.']);
                            return ['product_id' => $product->id, 'quantity' => $item['quantity']];
                        }, $data['items']);
                        $gross = 0;
                        foreach ($data['items'] as $item) {
                            $gross += DecimalMath::multiply(DecimalMath::parse($item['quantity'], 3), DecimalMath::parse($item['unit_price'], 2), 1000);
                        }
                        $targetTotal = DecimalMath::parse($data['source_total'], 2);
                        $discount = $gross - $targetTotal;
                        $this->transactionService->store($owner, ['idempotency_key' => $this->compactKey($data['source_reference']), 'source_invoice_number' => $data['invoice_number'], 'source_import_token' => 'client-xlsx-import', 'payment_method' => $data['payment_method'], 'cash_received' => $data['cash_received'], 'discount' => DecimalMath::format(max(0, $discount), 2), 'items' => $items]);
                    } else {
                        $expensePayment = $data['payment_method'] === 'bank' ? 'transfer' : $data['payment_method'];
                        $expense = Expense::create(['outlet_id' => $outlet->id, 'expense_date' => $event['date'], 'category' => $data['category'], 'description' => $data['description'], 'amount' => $data['amount'], 'payment_method' => $expensePayment, 'notes' => 'Import workbook '.$data['source_reference'], 'created_by' => $owner->id]);
                        $this->expenseAccountingService->recordExpense($expense);
                    }
                    $posted[$event['type']]++;
                    });
                    $this->assertPhysicalValuationParity($event, $outlet, $products);
                } catch (\Throwable $exception) {
                    $diagnostic = '';
                    if ($event['type'] === 'sale') {
                        foreach ($event['data']['items'] as $item) {
                            $product = $products->get($item['product_code']);
                            if (! $product) continue;
                            $stock = OutletProductStock::query()->where('outlet_id', $outlet->id)->where('product_id', $product->id)->first();
                            $valuation = InventoryValuationBalance::query()->where('outlet_id', $outlet->id)->where('product_id', $product->id)->first();
                            $diagnostic .= sprintf(' [%s stock=%s valuation_qty=%s valuation_value=%s requested=%s]', $item['product_code'], $stock?->quantity ?? 'null', $valuation?->quantity ?? 'null', $valuation?->inventory_value ?? 'null', $item['quantity']);
                        }
                    }
                    throw new \RuntimeException('Event '.$event['type'].' '.($event['data']['source_reference'] ?? '-').' pada '.$event['date'].' gagal: '.$exception->getMessage().$diagnostic, 0, $exception);
                }
            }
        } finally {
            Carbon::setTestNow($previousNow);
        }

        return $posted;
    }

    private function compactKey(string $sourceReference): string
    {
        return 'client-xlsx-'.substr(hash('sha256', $sourceReference), 0, 40);
    }

    private function compactUuid(string $sourceReference): string
    {
        $hex = substr(hash('sha256', $sourceReference), 0, 32);
        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    private function assertPhysicalValuationParity(array $event, Outlet $outlet, $products): void
    {
        $codes = [];
        if ($event['type'] === 'purchase') $codes[] = $event['data']['product_code'];
        if ($event['type'] === 'sale') foreach ($event['data']['items'] as $item) $codes[] = $item['product_code'];
        if ($event['type'] === 'production') {
            $codes[] = $event['data']['finished_product_code'];
            foreach ($event['data']['items'] as $item) $codes[] = $item['product_code'];
        }
        foreach (array_unique($codes) as $code) {
            $product = $products->get($code);
            if (! $product) continue;
            $stock = OutletProductStock::query()->where('outlet_id', $outlet->id)->where('product_id', $product->id)->value('quantity');
            $valuation = InventoryValuationBalance::query()->where('outlet_id', $outlet->id)->where('product_id', $product->id)->value('quantity');
            if (abs((float) $stock - (float) $valuation) > 0.0005) {
                throw new \RuntimeException(sprintf('Parity stok/valuasi gagal setelah %s %s untuk %s: fisik=%s valuasi=%s', $event['type'], $event['data']['source_reference'] ?? '-', $code, $stock ?? 'null', $valuation ?? 'null'));
            }
        }
    }
}
