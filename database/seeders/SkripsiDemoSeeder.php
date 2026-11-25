<?php

namespace Database\Seeders;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\Category;
use App\Models\InventoryValuationMovement;
use App\Models\JournalEntry;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\StockHistory;
use App\Models\StockPurchase;
use App\Models\Transaction;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryValuationService;
use App\Services\OpeningBalanceService;
use App\Services\ProductionService;
use App\Services\StockService;
use App\Services\TransactionService;
use App\Support\DecimalMath;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Synthetic dataset for thesis/report demonstrations.
 *
 * Run explicitly with --class on a demo or testing database only.
 */
class SkripsiDemoSeeder extends Seeder
{
    private const CUTOVER_DATE = '2026-08-01';
    private const DATABASE_BLOCKLIST = ['sistem_kasir_buah'];

    public function run(): void
    {
        $this->assertSafeEnvironment();
        $this->assertSchemaReady();
        $this->assertRequiredAccounts();
        $this->assertChronologicalDatasetState();

        app(\Illuminate\Database\DatabaseManager::class)->connection()->getPdo();

        DB::transaction(function (): void {
            $outlet = Outlet::firstOrCreate(
                ['name' => Outlet::DEFAULT_NAME],
                ['address' => 'Data sintetis untuk pengujian skripsi', 'phone' => null]
            );
            $owner = $this->existingUser($outlet, 'owner');
            $this->existingUser($outlet, 'cashier');

            $category = $this->ensureCategory('buah-segar', 'Buah Segar', 'Buah segar untuk penjualan dan bahan produksi.');
            $cutFruitCategory = $this->ensureCategory('buah-potong', 'Buah Potong', 'Produk buah potong siap jual.');
            $juiceCategory = $this->ensureCategory('jus-buah', 'Jus Buah', 'Produk jus buah siap jual.');
            $unit = Unit::firstOrCreate(
                ['symbol' => 'kg'],
                ['name' => 'Kilogram', 'type' => 'weight', 'is_active' => true]
            );
            $box = Unit::firstOrCreate(
                ['symbol' => 'kotak'],
                ['name' => 'Kotak', 'type' => 'count', 'is_active' => true]
            );
            $glass = Unit::firstOrCreate(
                ['symbol' => 'gelas'],
                ['name' => 'Gelas', 'type' => 'count', 'is_active' => true]
            );

            $products = $this->products($category, $cutFruitCategory, $juiceCategory, $unit, $box, $glass);
            $this->ensureOpeningStock($owner, $outlet, $products);
            $this->ensureOpeningBalance($owner, $outlet, $products);
            $recipes = $this->ensureRecipes($owner, $outlet, $products);
            $this->ensureTimeline($owner, $outlet, $products, $recipes);
        });

        Carbon::setTestNow();
    }

    private function assertSafeEnvironment(): void
    {
        $database = strtolower((string) config('database.connections.'.config('database.default').'.database'));
        $environment = (string) app()->environment();
        $confirmation = getenv('SKRIPSI_DEMO_SEEDER_CONFIRMED');
        $confirmation = $confirmation === false ? env('SKRIPSI_DEMO_SEEDER_CONFIRMED') : $confirmation;

        if (in_array($database, self::DATABASE_BLOCKLIST, true)) {
            if ($environment !== 'local' || strtolower((string) $confirmation) !== 'true') {
                throw new \RuntimeException('Database utama hanya boleh digunakan dengan APP_ENV=local dan SKRIPSI_DEMO_SEEDER_CONFIRMED=true.');
            }

            return;
        }

        if (! in_array($environment, ['testing', 'demo'], true) || $database === '') {
            throw new \RuntimeException('Seeder skripsi hanya boleh dijalankan pada database skripsi dengan environment testing/demo, atau database utama dengan konfirmasi eksplisit.');
        }
    }

    private function assertSchemaReady(): void
    {
        $requiredTables = [
            'accounting_accounts', 'accounting_settings', 'journal_entries', 'journal_lines',
            'stock_purchases', 'inventory_valuation_balances', 'inventory_valuation_movements',
        ];

        $missing = array_values(array_filter($requiredTables, fn (string $table): bool => ! Schema::hasTable($table)));
        if ($missing !== []) {
            throw new \RuntimeException('Skema belum lengkap untuk seeder skripsi. Tabel yang belum tersedia: '.implode(', ', $missing).'.');
        }
    }

    private function assertRequiredAccounts(): void
    {
        $requiredCodes = ['1000', '1010', '1100', '1200', '2000', '2010', '3000', '4000', '5000', '6000', '6100', '6110', '4100'];
        $available = AccountingAccount::query()
            ->whereIn('code', $requiredCodes)
            ->where('is_active', true)
            ->pluck('code')
            ->all();
        $missing = array_values(array_diff($requiredCodes, $available));

        if ($missing !== []) {
            throw new \RuntimeException('Chart of Accounts belum lengkap. Akun aktif yang belum tersedia: '.implode(', ', $missing).'. Seeder tidak membuat atau menimpa akun.');
        }
    }

    private function assertChronologicalDatasetState(): void
    {
        // Existing sales/purchases without production history cannot safely be
        // retrofitted with backdated production: balances would be current-state
        // balances, while reports are date-based. Require an explicit trial-data
        // rebuild instead of silently creating a non-chronological ledger.
        if (\App\Models\ProductionBatch::query()->exists()) {
            return;
        }

        $hasSimulationActivity = Transaction::query()->where('idempotency_key', 'like', 'skripsi-sale-%')->exists()
            || StockPurchase::query()->where('idempotency_key', 'like', 'skripsi-purchase-%')->exists();

        if ($hasSimulationActivity) {
            throw new \RuntimeException('Dataset simulasi lama terdeteksi tanpa batch produksi. Jalankan ResetTrialData dengan konfirmasi eksplisit sebelum membangun dataset kronologis.');
        }
    }

    private function existingUser(Outlet $outlet, string $role): User
    {
        $user = User::query()
            ->where('outlet_id', $outlet->id)
            ->where('role', $role)
            ->where('is_active', true)
            ->first();

        if (! $user) {
            throw new \RuntimeException('Akun '.$role.' aktif pada outlet demo wajib tersedia sebelum menjalankan seeder skripsi.');
        }

        return $user;
    }

    private function ensureCategory(string $slug, string $name, string $description): Category
    {
        $category = Category::withTrashed()
            ->whereIn('slug', [$slug, 'buah-skripsi-demo'])
            ->orderByRaw("CASE WHEN slug = ? THEN 0 ELSE 1 END", [$slug])
            ->first();

        if (! $category) {
            return Category::create(compact('name', 'slug', 'description') + ['is_active' => true]);
        }

        if ($category->trashed()) {
            $category->restore();
        }
        $category->fill(compact('name', 'slug', 'description') + ['is_active' => true])->save();

        return $category->refresh();
    }

    private function products(Category $category, Category $cutFruitCategory, Category $juiceCategory, Unit $unit, Unit $box, Unit $glass): array
    {
        $definitions = [
            ['code' => 'APEL-FUJI', 'legacy' => 'SKR-APEL', 'name' => 'Apel Fuji', 'category' => $category, 'unit' => $unit, 'cost' => '20000.00', 'selling' => '35000.00'],
            ['code' => 'MANGGA-HARUM', 'legacy' => 'SKR-MANGGA', 'name' => 'Mangga Harum Manis', 'category' => $category, 'unit' => $unit, 'cost' => '18000.00', 'selling' => '32000.00'],
            ['code' => 'JERUK-PONTI', 'legacy' => 'SKR-JERUK', 'name' => 'Jeruk Pontianak', 'category' => $category, 'unit' => $unit, 'cost' => '12000.00', 'selling' => '24000.00'],
            ['code' => 'PISANG-CAV', 'legacy' => 'SKR-PISANG', 'name' => 'Pisang Cavendish', 'category' => $category, 'unit' => $unit, 'cost' => '15000.00', 'selling' => '26000.00'],
            ['code' => 'APEL-POTONG', 'name' => 'Apel Potong', 'category' => $cutFruitCategory, 'unit' => $box, 'cost' => null, 'selling' => '12000.00'],
            ['code' => 'MANGGA-POTONG', 'name' => 'Mangga Potong', 'category' => $cutFruitCategory, 'unit' => $box, 'cost' => null, 'selling' => '15000.00'],
            ['code' => 'BUAH-CAMPUR', 'name' => 'Buah Potong Campur', 'category' => $cutFruitCategory, 'unit' => $box, 'cost' => null, 'selling' => '15000.00'],
            ['code' => 'JUS-MANGGA', 'name' => 'Jus Mangga', 'category' => $juiceCategory, 'unit' => $glass, 'cost' => null, 'selling' => '12000.00'],
            ['code' => 'JUS-JERUK', 'name' => 'Jus Jeruk', 'category' => $juiceCategory, 'unit' => $glass, 'cost' => null, 'selling' => '10000.00'],
            ['code' => 'JUS-APEL', 'name' => 'Jus Apel', 'category' => $juiceCategory, 'unit' => $glass, 'cost' => null, 'selling' => '12000.00'],
            ['code' => 'JUS-PISANG', 'name' => 'Jus Pisang', 'category' => $juiceCategory, 'unit' => $glass, 'cost' => null, 'selling' => '10000.00'],
        ];

        $products = [];
        foreach ($definitions as $definition) {
            $product = Product::withTrashed()->where('code', $definition['code'])->first();
            if (! $product && isset($definition['legacy'])) {
                $product = Product::withTrashed()->where('code', $definition['legacy'])->first();
            }
            $product ??= new Product();
            $purchasePrice = $product->exists ? $product->purchase_price : $definition['cost'];
            if ($product->trashed()) {
                $product->restore();
            }
            $product->fill([
                'category_id' => $definition['category']->id,
                'unit_id' => $definition['unit']->id,
                'code' => $definition['code'],
                'name' => $definition['name'],
                'description' => 'Produk dan bahan dataset simulasi.',
                'purchase_price' => $purchasePrice,
                'selling_price' => $definition['selling'],
                'is_active' => true,
            ])->save();
            $products[$definition['code']] = $product->refresh();
        }

        return $products;
    }

    private function ensureOpeningStock(User $owner, Outlet $outlet, array $products): void
    {
        $stocks = [
            'APEL-FUJI' => ['quantity' => '10.000', 'minimum' => '2.000', 'cost' => '20000.00'],
            'MANGGA-HARUM' => ['quantity' => '8.000', 'minimum' => '2.000', 'cost' => '18000.00'],
            'JERUK-PONTI' => ['quantity' => '12.000', 'minimum' => '3.000', 'cost' => '12000.00'],
            'PISANG-CAV' => ['quantity' => '10.000', 'minimum' => '2.000', 'cost' => '15000.00'],
        ];

        Carbon::setTestNow(Carbon::parse(self::CUTOVER_DATE.' 08:00:00'));
        foreach ($stocks as $code => $seed) {
            $product = $products[$code];
            $initialHistoryExists = StockHistory::query()
                ->where('outlet_id', $outlet->id)
                ->where('product_id', $product->id)
                ->where('type', 'initial_stock')
                ->exists();

            if (! $initialHistoryExists) {
                app(StockService::class)->initializeStock(
                    $owner, $outlet, $product, $seed['quantity'], $seed['minimum'], 'Saldo awal dataset simulasi', null, true
                );
            }

            $setting = AccountingSetting::firstOrCreate(['outlet_id' => $outlet->id], ['cutover_date' => self::CUTOVER_DATE]);
            if (! InventoryValuationMovement::query()
                ->where('outlet_id', $outlet->id)
                ->where('product_id', $product->id)
                ->where('movement_type', 'opening_balance')
                ->exists()) {
                app(InventoryValuationService::class)->recordOpeningBalance(
                    $outlet,
                    $product,
                    $seed['quantity'],
                    $this->multiply($seed['quantity'], $seed['cost']),
                    AccountingSetting::class,
                    $setting->id,
                    'Saldo valuasi dataset simulasi',
                );
            }
        }
    }

    private function ensureOpeningBalance(User $owner, Outlet $outlet, array $products): void
    {
        if (JournalEntry::query()->where('outlet_id', $outlet->id)->where('journal_type', 'opening_balance')->exists()) {
            return;
        }

        app(OpeningBalanceService::class)->post($owner, $outlet, self::CUTOVER_DATE, [
            'cash_balance' => '1000000.00',
            'bank_balance' => '500000.00',
            'inventory_balance' => '638000.00',
            'fixed_asset_balance' => '0.00',
            'liabilities_balance' => '0.00',
            'capital_balance' => '2138000.00',
        ]);
    }

    private function ensurePurchases(User $owner, Outlet $outlet, array $products): void
    {
        $purchases = [
            ['key' => 'skripsi-purchase-aug-01', 'date' => '2026-08-05', 'code' => 'APEL-FUJI', 'quantity' => '4.000', 'cost' => '21000.00', 'payment' => 'cash'],
            ['key' => 'skripsi-purchase-aug-02', 'date' => '2026-08-18', 'code' => 'JERUK-PONTI', 'quantity' => '5.000', 'cost' => '12500.00', 'payment' => 'transfer'],
            ['key' => 'skripsi-purchase-sep-01', 'date' => '2026-09-04', 'code' => 'MANGGA-HARUM', 'quantity' => '3.000', 'cost' => '19000.00', 'payment' => 'cash'],
            ['key' => 'skripsi-purchase-sep-02', 'date' => '2026-09-20', 'code' => 'PISANG-CAV', 'quantity' => '4.000', 'cost' => '15500.00', 'payment' => 'qris'],
            ['key' => 'skripsi-purchase-oct-01', 'date' => '2026-10-03', 'code' => 'APEL-FUJI', 'quantity' => '3.000', 'cost' => '22000.00', 'payment' => 'transfer'],
            ['key' => 'skripsi-purchase-oct-02', 'date' => '2026-10-17', 'code' => 'MANGGA-HARUM', 'quantity' => '4.000', 'cost' => '18500.00', 'payment' => 'cash'],
        ];

        foreach ($purchases as $purchase) {
            if (StockPurchase::query()->where('idempotency_key', $purchase['key'])->exists()) {
                continue;
            }

            Carbon::setTestNow(Carbon::parse($purchase['date'].' 09:00:00'));
            app(StockService::class)->purchaseStock(
                $owner,
                $outlet,
                $products[$purchase['code']],
                $purchase['quantity'],
                $purchase['cost'],
                $purchase['date'],
                $purchase['payment'],
                'Pembelian dataset simulasi',
                null,
                $purchase['key'],
                null,
                $purchase['key'],
            );
        }
    }

    private function ensureSales(User $owner, Outlet $outlet, array $products): void
    {
        $sales = [
            ['key' => 'skripsi-sale-aug-01', 'date' => '2026-08-07', 'payment' => 'cash', 'cash' => '100000', 'items' => [['code' => 'APEL-FUJI', 'grams' => 1000]]],
            ['key' => 'skripsi-sale-aug-02', 'date' => '2026-08-12', 'payment' => 'qris', 'items' => [['code' => 'MANGGA-HARUM', 'grams' => 750]]],
            ['key' => 'skripsi-sale-aug-03', 'date' => '2026-08-21', 'payment' => 'cash', 'cash' => '80000', 'items' => [['code' => 'JERUK-PONTI', 'grams' => 1000]]],
            ['key' => 'skripsi-sale-aug-04', 'date' => '2026-08-29', 'payment' => 'qris', 'items' => [['code' => 'PISANG-CAV', 'grams' => 500]]],
            ['key' => 'skripsi-sale-sep-01', 'date' => '2026-09-06', 'payment' => 'cash', 'cash' => '150000', 'items' => [['code' => 'APEL-FUJI', 'grams' => 1250], ['code' => 'JERUK-PONTI', 'grams' => 500]]],
            ['key' => 'skripsi-sale-sep-02', 'date' => '2026-09-14', 'payment' => 'qris', 'items' => [['code' => 'MANGGA-HARUM', 'grams' => 1000]]],
            ['key' => 'skripsi-sale-sep-03', 'date' => '2026-09-22', 'payment' => 'cash', 'cash' => '120000', 'items' => [['code' => 'PISANG-CAV', 'grams' => 750]]],
            ['key' => 'skripsi-sale-sep-04', 'date' => '2026-09-28', 'payment' => 'qris', 'items' => [['code' => 'JERUK-PONTI', 'grams' => 1250]]],
            ['key' => 'skripsi-sale-oct-01', 'date' => '2026-10-05', 'payment' => 'cash', 'cash' => '200000', 'items' => [['code' => 'APEL-FUJI', 'grams' => 1500], ['code' => 'MANGGA-HARUM', 'grams' => 500]]],
            ['key' => 'skripsi-sale-oct-02', 'date' => '2026-10-13', 'payment' => 'qris', 'items' => [['code' => 'PISANG-CAV', 'grams' => 1000]]],
            ['key' => 'skripsi-sale-oct-03', 'date' => '2026-10-21', 'payment' => 'cash', 'cash' => '100000', 'items' => [['code' => 'JERUK-PONTI', 'grams' => 750]]],
            ['key' => 'skripsi-sale-oct-04', 'date' => '2026-10-29', 'payment' => 'qris', 'items' => [['code' => 'MANGGA-HARUM', 'grams' => 1250], ['code' => 'PISANG-CAV', 'grams' => 500]]],
        ];

        foreach ($sales as $sale) {
            if (Transaction::query()->where('idempotency_key', $sale['key'])->exists()) {
                continue;
            }

            Carbon::setTestNow(Carbon::parse($sale['date'].' 12:00:00'));
            $items = array_map(fn (array $item): array => [
                'product_id' => $products[$item['code']]->id,
                'weight_grams' => $item['grams'],
            ], $sale['items']);

            app(TransactionService::class)->store($owner, [
                'idempotency_key' => $sale['key'],
                'payment_method' => $sale['payment'],
                'cash_received' => $sale['cash'] ?? null,
                'items' => $items,
            ]);
        }
    }

    private function ensureRecipes(User $owner, Outlet $outlet, array $products): array
    {
        $definitions = [
            ['key' => 'apel-potong', 'name' => 'Resep Apel Potong', 'finished' => 'APEL-POTONG', 'output' => '1.000', 'items' => [['code' => 'APEL-FUJI', 'qty' => '0.250']]],
            ['key' => 'mangga-potong', 'name' => 'Resep Mangga Potong', 'finished' => 'MANGGA-POTONG', 'output' => '1.000', 'items' => [['code' => 'MANGGA-HARUM', 'qty' => '0.250']]],
            ['key' => 'buah-campur', 'name' => 'Resep Buah Potong Campur', 'finished' => 'BUAH-CAMPUR', 'output' => '1.000', 'items' => [['code' => 'APEL-FUJI', 'qty' => '0.100'], ['code' => 'MANGGA-HARUM', 'qty' => '0.100'], ['code' => 'JERUK-PONTI', 'qty' => '0.100'], ['code' => 'PISANG-CAV', 'qty' => '0.100']]],
            ['key' => 'jus-mangga', 'name' => 'Resep Jus Mangga', 'finished' => 'JUS-MANGGA', 'output' => '1.000', 'items' => [['code' => 'MANGGA-HARUM', 'qty' => '0.150']]],
            ['key' => 'jus-jeruk', 'name' => 'Resep Jus Jeruk', 'finished' => 'JUS-JERUK', 'output' => '1.000', 'items' => [['code' => 'JERUK-PONTI', 'qty' => '0.200']]],
            ['key' => 'jus-apel', 'name' => 'Resep Jus Apel', 'finished' => 'JUS-APEL', 'output' => '1.000', 'items' => [['code' => 'APEL-FUJI', 'qty' => '0.150']]],
            ['key' => 'jus-pisang', 'name' => 'Resep Jus Pisang', 'finished' => 'JUS-PISANG', 'output' => '1.000', 'items' => [['code' => 'PISANG-CAV', 'qty' => '0.150']]],
        ];
        $recipes = [];
        foreach ($definitions as $definition) {
            $recipe = \App\Models\Recipe::withTrashed()->where('outlet_id', $outlet->id)->where('finished_product_id', $products[$definition['finished']]->id)->first();
            $recipes[$definition['key']] = app(ProductionService::class)->saveRecipe($owner, [
                'name' => $definition['name'], 'finished_product_id' => $products[$definition['finished']]->id,
                'standard_output_quantity' => $definition['output'], 'is_active' => true,
                'items' => array_map(fn (array $item): array => ['ingredient_product_id' => $products[$item['code']]->id, 'quantity_per_batch' => $item['qty']], $definition['items']),
            ], $recipe);
        }
        return $recipes;
    }

    private function ensureProduction(User $owner, Outlet $outlet, array $recipes): void
    {
        $batches = [
            ['key' => 'production-aug-apple-01', 'date' => '2026-08-10', 'recipe' => 'apel-potong', 'output' => '4.000'],
            ['key' => 'production-aug-mango-juice-01', 'date' => '2026-08-15', 'recipe' => 'jus-mangga', 'output' => '4.000'],
            ['key' => 'production-aug-mixed-01', 'date' => '2026-08-24', 'recipe' => 'buah-campur', 'output' => '4.000'],
            ['key' => 'production-sep-mango-01', 'date' => '2026-09-10', 'recipe' => 'mangga-potong', 'output' => '5.000'],
            ['key' => 'production-sep-orange-01', 'date' => '2026-09-18', 'recipe' => 'jus-jeruk', 'output' => '5.000'],
            ['key' => 'production-sep-banana-01', 'date' => '2026-09-25', 'recipe' => 'jus-pisang', 'output' => '4.000'],
            ['key' => 'production-oct-apple-juice-01', 'date' => '2026-10-08', 'recipe' => 'jus-apel', 'output' => '5.000'],
            ['key' => 'production-oct-mixed-01', 'date' => '2026-10-16', 'recipe' => 'buah-campur', 'output' => '4.000'],
            ['key' => 'production-oct-mango-01', 'date' => '2026-10-24', 'recipe' => 'mangga-potong', 'output' => '4.000'],
        ];
        foreach ($batches as $batch) {
            if (\App\Models\ProductionBatch::query()->where('idempotency_key', $batch['key'])->exists()) continue;
            Carbon::setTestNow(Carbon::parse($batch['date'].' 10:00:00'));
            app(ProductionService::class)->post($owner, $recipes[$batch['recipe']], [
                'production_date' => $batch['date'], 'output_quantity' => $batch['output'],
                'idempotency_key' => $batch['key'], 'additional_costs' => [],
            ]);
        }
    }

    private function ensureProcessedSales(User $owner, Outlet $outlet, array $products): void
    {
        $sales = [
            ['key' => 'processed-sale-aug-01', 'date' => '2026-08-29', 'payment' => 'cash', 'cash' => '100000', 'items' => [['code' => 'APEL-POTONG', 'quantity' => '3'] , ['code' => 'JUS-MANGGA', 'quantity' => '3'], ['code' => 'BUAH-CAMPUR', 'quantity' => '3']]],
            ['key' => 'processed-sale-sep-01', 'date' => '2026-09-28', 'payment' => 'qris', 'items' => [['code' => 'MANGGA-POTONG', 'quantity' => '4'], ['code' => 'JUS-JERUK', 'quantity' => '4'], ['code' => 'JUS-PISANG', 'quantity' => '3']]],
            ['key' => 'processed-sale-oct-01', 'date' => '2026-10-29', 'payment' => 'cash', 'cash' => '150000', 'items' => [['code' => 'JUS-APEL', 'quantity' => '4'], ['code' => 'BUAH-CAMPUR', 'quantity' => '3'], ['code' => 'MANGGA-POTONG', 'quantity' => '3']]],
        ];
        foreach ($sales as $sale) {
            if (Transaction::query()->where('idempotency_key', $sale['key'])->exists()) continue;
            Carbon::setTestNow(Carbon::parse($sale['date'].' 13:00:00'));
            app(TransactionService::class)->store($owner, [
                'idempotency_key' => $sale['key'], 'payment_method' => $sale['payment'],
                'cash_received' => $sale['cash'] ?? null,
                'items' => array_map(fn (array $item): array => ['product_id' => $products[$item['code']]->id, 'quantity' => $item['quantity']], $sale['items']),
            ]);
        }
    }

    private function ensureTimeline(User $owner, Outlet $outlet, array $products, array $recipes): void
    {
        $events = [
            ['type' => 'purchase', 'date' => '2026-08-05', 'key' => 'skripsi-purchase-aug-01', 'code' => 'APEL-FUJI', 'quantity' => '4.000', 'cost' => '21000.00', 'payment' => 'cash'],
            ['type' => 'sale', 'date' => '2026-08-07', 'key' => 'skripsi-sale-aug-01', 'payment' => 'cash', 'cash' => '100000', 'items' => [['code' => 'APEL-FUJI', 'grams' => 1000]]],
            ['type' => 'production', 'date' => '2026-08-10', 'key' => 'production-aug-apple-01', 'recipe' => 'apel-potong', 'output' => '4.000'],
            ['type' => 'sale', 'date' => '2026-08-12', 'key' => 'skripsi-sale-aug-02', 'payment' => 'qris', 'items' => [['code' => 'MANGGA-HARUM', 'grams' => 750]]],
            ['type' => 'production', 'date' => '2026-08-15', 'key' => 'production-aug-mango-juice-01', 'recipe' => 'jus-mangga', 'output' => '4.000'],
            ['type' => 'purchase', 'date' => '2026-08-18', 'key' => 'skripsi-purchase-aug-02', 'code' => 'JERUK-PONTI', 'quantity' => '5.000', 'cost' => '12500.00', 'payment' => 'transfer'],
            ['type' => 'sale', 'date' => '2026-08-21', 'key' => 'skripsi-sale-aug-03', 'payment' => 'cash', 'cash' => '80000', 'items' => [['code' => 'JERUK-PONTI', 'grams' => 1000]]],
            ['type' => 'production', 'date' => '2026-08-24', 'key' => 'production-aug-mixed-01', 'recipe' => 'buah-campur', 'output' => '4.000'],
            ['type' => 'sale', 'date' => '2026-08-29', 'key' => 'skripsi-sale-aug-04', 'payment' => 'qris', 'items' => [['code' => 'PISANG-CAV', 'grams' => 500]]],
            ['type' => 'processed_sale', 'date' => '2026-08-29', 'key' => 'processed-sale-aug-01', 'payment' => 'cash', 'cash' => '50000', 'items' => [['code' => 'APEL-POTONG', 'quantity' => '3']]],
            ['type' => 'processed_sale', 'date' => '2026-08-29', 'key' => 'processed-sale-aug-02', 'payment' => 'qris', 'items' => [['code' => 'JUS-MANGGA', 'quantity' => '3']]],
            ['type' => 'processed_sale', 'date' => '2026-08-29', 'key' => 'processed-sale-aug-03', 'payment' => 'cash', 'cash' => '50000', 'items' => [['code' => 'BUAH-CAMPUR', 'quantity' => '3']]],
            ['type' => 'purchase', 'date' => '2026-09-04', 'key' => 'skripsi-purchase-sep-01', 'code' => 'MANGGA-HARUM', 'quantity' => '3.000', 'cost' => '19000.00', 'payment' => 'cash'],
            ['type' => 'sale', 'date' => '2026-09-06', 'key' => 'skripsi-sale-sep-01', 'payment' => 'cash', 'cash' => '150000', 'items' => [['code' => 'APEL-FUJI', 'grams' => 1250], ['code' => 'JERUK-PONTI', 'grams' => 500]]],
            ['type' => 'production', 'date' => '2026-09-10', 'key' => 'production-sep-mango-01', 'recipe' => 'mangga-potong', 'output' => '5.000'],
            ['type' => 'sale', 'date' => '2026-09-14', 'key' => 'skripsi-sale-sep-02', 'payment' => 'qris', 'items' => [['code' => 'MANGGA-HARUM', 'grams' => 1000]]],
            ['type' => 'production', 'date' => '2026-09-18', 'key' => 'production-sep-orange-01', 'recipe' => 'jus-jeruk', 'output' => '5.000'],
            ['type' => 'purchase', 'date' => '2026-09-20', 'key' => 'skripsi-purchase-sep-02', 'code' => 'PISANG-CAV', 'quantity' => '4.000', 'cost' => '15500.00', 'payment' => 'qris'],
            ['type' => 'sale', 'date' => '2026-09-22', 'key' => 'skripsi-sale-sep-03', 'payment' => 'cash', 'cash' => '120000', 'items' => [['code' => 'PISANG-CAV', 'grams' => 750]]],
            ['type' => 'production', 'date' => '2026-09-25', 'key' => 'production-sep-banana-01', 'recipe' => 'jus-pisang', 'output' => '4.000'],
            ['type' => 'sale', 'date' => '2026-09-28', 'key' => 'skripsi-sale-sep-04', 'payment' => 'qris', 'items' => [['code' => 'JERUK-PONTI', 'grams' => 1250]]],
            ['type' => 'processed_sale', 'date' => '2026-09-28', 'key' => 'processed-sale-sep-01', 'payment' => 'qris', 'items' => [['code' => 'MANGGA-POTONG', 'quantity' => '4']]],
            ['type' => 'processed_sale', 'date' => '2026-09-28', 'key' => 'processed-sale-sep-02', 'payment' => 'cash', 'cash' => '50000', 'items' => [['code' => 'JUS-JERUK', 'quantity' => '4']]],
            ['type' => 'processed_sale', 'date' => '2026-09-28', 'key' => 'processed-sale-sep-03', 'payment' => 'qris', 'items' => [['code' => 'JUS-PISANG', 'quantity' => '3']]],
            ['type' => 'purchase', 'date' => '2026-10-03', 'key' => 'skripsi-purchase-oct-01', 'code' => 'APEL-FUJI', 'quantity' => '3.000', 'cost' => '22000.00', 'payment' => 'transfer'],
            ['type' => 'sale', 'date' => '2026-10-05', 'key' => 'skripsi-sale-oct-01', 'payment' => 'cash', 'cash' => '200000', 'items' => [['code' => 'APEL-FUJI', 'grams' => 1500], ['code' => 'MANGGA-HARUM', 'grams' => 500]]],
            ['type' => 'production', 'date' => '2026-10-08', 'key' => 'production-oct-apple-juice-01', 'recipe' => 'jus-apel', 'output' => '5.000'],
            ['type' => 'sale', 'date' => '2026-10-13', 'key' => 'skripsi-sale-oct-02', 'payment' => 'qris', 'items' => [['code' => 'PISANG-CAV', 'grams' => 1000]]],
            ['type' => 'production', 'date' => '2026-10-16', 'key' => 'production-oct-mixed-01', 'recipe' => 'buah-campur', 'output' => '4.000'],
            ['type' => 'purchase', 'date' => '2026-10-17', 'key' => 'skripsi-purchase-oct-02', 'code' => 'MANGGA-HARUM', 'quantity' => '4.000', 'cost' => '18500.00', 'payment' => 'cash'],
            ['type' => 'sale', 'date' => '2026-10-21', 'key' => 'skripsi-sale-oct-03', 'payment' => 'cash', 'cash' => '100000', 'items' => [['code' => 'JERUK-PONTI', 'grams' => 750]]],
            ['type' => 'production', 'date' => '2026-10-24', 'key' => 'production-oct-mango-01', 'recipe' => 'mangga-potong', 'output' => '4.000'],
            ['type' => 'sale', 'date' => '2026-10-29', 'key' => 'skripsi-sale-oct-04', 'payment' => 'qris', 'items' => [['code' => 'MANGGA-HARUM', 'grams' => 1250], ['code' => 'PISANG-CAV', 'grams' => 500]]],
            ['type' => 'processed_sale', 'date' => '2026-10-29', 'key' => 'processed-sale-oct-01', 'payment' => 'cash', 'cash' => '60000', 'items' => [['code' => 'JUS-APEL', 'quantity' => '4']]],
            ['type' => 'processed_sale', 'date' => '2026-10-29', 'key' => 'processed-sale-oct-02', 'payment' => 'qris', 'items' => [['code' => 'BUAH-CAMPUR', 'quantity' => '3']]],
            ['type' => 'processed_sale', 'date' => '2026-10-29', 'key' => 'processed-sale-oct-03', 'payment' => 'cash', 'cash' => '50000', 'items' => [['code' => 'MANGGA-POTONG', 'quantity' => '3']]],
        ];

        foreach ($events as $event) {
            Carbon::setTestNow(Carbon::parse($event['date'].' '.($event['type'] === 'purchase' ? '09:00:00' : ($event['type'] === 'production' ? '10:00:00' : '12:00:00'))));
            if ($event['type'] === 'purchase') {
                if (! StockPurchase::query()->where('idempotency_key', $event['key'])->exists()) {
                    app(StockService::class)->purchaseStock($owner, $outlet, $products[$event['code']], $event['quantity'], $event['cost'], $event['date'], $event['payment'], 'Pembelian dataset simulasi', null, $event['key'], null, $event['key']);
                }
            } elseif ($event['type'] === 'production') {
                if (! \App\Models\ProductionBatch::query()->where('idempotency_key', $event['key'])->exists()) {
                    app(ProductionService::class)->post($owner, $recipes[$event['recipe']], ['production_date' => $event['date'], 'output_quantity' => $event['output'], 'idempotency_key' => $event['key'], 'additional_costs' => []]);
                }
            } else {
                if (! Transaction::query()->where('idempotency_key', $event['key'])->exists()) {
                    app(TransactionService::class)->store($owner, ['idempotency_key' => $event['key'], 'payment_method' => $event['payment'], 'cash_received' => $event['cash'] ?? null, 'items' => array_map(fn (array $item): array => ['product_id' => $products[$item['code']]->id] + (isset($item['grams']) ? ['weight_grams' => $item['grams']] : ['quantity' => $item['quantity']]), $event['items'])]);
                }
            }
        }
    }

    private function multiply(string $quantity, string $unitCost): string
    {
        $quantityScaled = DecimalMath::parse($quantity, 3);
        $costCents = DecimalMath::parse($unitCost, 2);

        return DecimalMath::format(DecimalMath::multiply($quantityScaled, $costCents, 1000), 2);
    }
}
