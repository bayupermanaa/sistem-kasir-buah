<?php

namespace App\Services;

use App\Models\AccountingSetting;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\Transaction;
use App\Models\Unit;
use App\Models\User;
use App\Support\DecimalMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Planner and safety gate for the December v6 incremental workbook.
 *
 * It deliberately does not use opening stock from the workbook. The current
 * application balances are the only starting point for an incremental import.
 */
class DecemberIncrementalImportAdapter
{
    public function __construct(private readonly ClientExcelDatasetImporter $workbookReader)
    {
    }

    public function plan(string $path, ?Outlet $outlet = null, ?string $asOf = null): array
    {
        $workbook = $this->workbookReader->readSourceWorkbook($path);
        $summary = $this->sheet($workbook, ['Ringkasan & Laba Rugi', 'Ringkasan & Saldo']);
        $outlet ??= Outlet::query()->first();
        $asOf ??= Carbon::today(config('app.timezone'))->toDateString();

        if (! $outlet) {
            throw ValidationException::withMessages(['fixture' => 'Outlet staging belum tersedia.']);
        }

        $masterRows = array_values(array_filter(array_slice($workbook['Master Produk & Stok'] ?? [], 3), fn (array $row): bool => str_starts_with(trim((string) ($row['A'] ?? '')), 'BRG-')));
        $salesRows = $this->datedRows($workbook['Transaksi Penjualan'] ?? [], 3, 'B');
        $detailRows = $this->datedRows($workbook['Detail Item Terjual'] ?? [], 3, 'B');
        $purchaseRows = $this->datedRows($workbook['Pembelian Buah (Restok)'] ?? [], 3, 'B');
        $expenseRows = $this->datedRows($workbook['Pengeluaran Operasional'] ?? [], 3, 'B');
        $recipeRows = array_values(array_filter(array_slice($workbook['Resep & Produksi'] ?? [], 4), fn (array $row): bool => str_starts_with(trim((string) ($row['A'] ?? '')), 'RSP-')));
        $batchRows = array_values(array_filter(array_slice($workbook['Resep & Produksi'] ?? [], 4), fn (array $row): bool => $this->date($row['H'] ?? null) !== null));

        $products = $this->normalizeProducts($masterRows);
        $productByCode = array_column($products, null, 'code');
        $productByName = [];
        foreach ($products as $product) {
            $productByName[$this->normalizeName($product['name'])] = $product['code'];
        }

        $existing = Product::query()->with(['unit', 'category'])->get()->keyBy('code');
        $newCodes = array_values(array_filter(array_keys($productByCode), fn (string $code): bool => ! isset($existing[$code])));
        $conflicts = [];
        $priceConflicts = [];
        foreach ($products as $source) {
            $current = $existing->get($source['code']);
            if ($current && (
                $this->normalizeName($current->name) !== $this->normalizeName($source['name'])
                || $this->normalizeName($current->category?->name) !== $this->normalizeName($source['category'])
                || $this->unitType($current->unit?->name, $current->unit?->type) !== $this->unitType($source['unit'])
            )) {
                $conflicts[] = $source['code'];
            }
            if ($current && (
                DecimalMath::parse((string) $current->purchase_price, 2) !== DecimalMath::parse($source['purchase_price'], 2)
                || DecimalMath::parse((string) $current->selling_price, 2) !== DecimalMath::parse($source['selling_price'], 2)
            )) {
                $priceConflicts[] = $source['code'];
            }
        }

        $recipes = $this->normalizeRecipes($recipeRows, $productByName);
        $recipeByCode = array_column($recipes, null, 'code');
        $missingRecipeInputs = [];
        foreach ($recipes as $recipe) {
            foreach ($recipe['items'] as $item) {
                if (! isset($productByCode[$item['product_code']])) {
                    $missingRecipeInputs[] = $recipe['code'].':'.$item['name'];
                }
            }
        }

        $saleByInvoice = array_column($salesRows, null, 'A');
        $detailsByInvoice = [];
        foreach ($detailRows as $detail) {
            $detailsByInvoice[(string) $detail['A']][] = $detail;
        }
        $orphanDetails = array_values(array_diff(array_keys($detailsByInvoice), array_keys($saleByInvoice)));
        $duplicateInvoices = $this->duplicates(array_map(fn (array $row): string => trim((string) ($row['A'] ?? '')), $salesRows));
        $existingInvoices = Transaction::query()->whereIn('invoice_number', array_keys($saleByInvoice))->pluck('invoice_number')->all();

        $events = [];
        foreach ($purchaseRows as $row) {
            $events[] = $this->event($row['B'], 'purchase', '00:01:00', [
                'source_reference' => (string) $row['A'],
                'invoice_number' => (string) $row['A'],
                'product_code' => (string) $row['D'],
                'quantity' => $this->number($row['F']),
                'unit_cost' => $this->number($row['G']),
                'payment_method' => $this->payment($row['I']),
            ]);
        }
        foreach ($batchRows as $row) {
            $recipeCode = trim((string) ($row['I'] ?? ''));
            $recipe = $recipeByCode[$recipeCode] ?? null;
            $events[] = $this->event($row['H'], 'production', '00:02:00', [
                'source_reference' => (string) ($row['G'] ?? ''),
                'recipe_code' => $recipeCode,
                'finished_product_code' => $recipe['finished_product_code'] ?? null,
                'output_quantity' => $this->number($row['K']),
                'items' => $recipe['items'] ?? [],
            ]);
        }
        foreach ($salesRows as $row) {
            $invoice = trim((string) $row['A']);
            $events[] = $this->event($row['B'], 'sale', (string) ($row['C'] ?? '23:59:59'), [
                'source_reference' => $invoice,
                'invoice_number' => $invoice,
                'payment_method' => $this->payment($row['I']),
                'total' => $this->number($row['F']),
                'source_total' => $this->number($row['F']),
                'cash_received' => $this->number($row['J']),
                'items' => array_map(fn (array $item): array => [
                    'product_code' => trim((string) ($item['D'] ?? '')),
                    'quantity' => $this->number($item['H']),
                    'unit_price' => $this->number($item['J']),
                    'subtotal' => $this->number($item['K']),
                ], $detailsByInvoice[$invoice] ?? []),
            ]);
        }

        $pendingExpenses = [];
        $skippedExpenses = [];
        foreach ($expenseRows as $row) {
            $classification = $this->classifyExpense($row);
            if ($classification === 'pending') {
                $pendingExpenses[] = $this->expenseData($row);
            } else {
                $skippedExpenses[] = $this->expenseData($row);
            }
        }

        $events = array_values(array_filter($events, fn (array $event): bool => $event['date'] <= $asOf));
        usort($events, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['rank']] <=> [$b['date'], $b['time'], $b['rank']]);
        $futureEvents = array_values(array_filter(array_merge(
            array_map(fn (array $row): array => ['type' => 'purchase', 'date' => $row['B'], 'reference' => $row['A']], $purchaseRows),
            array_map(fn (array $row): array => ['type' => 'production', 'date' => $row['H'], 'reference' => $row['G'] ?? null], $batchRows),
            array_map(fn (array $row): array => ['type' => 'sale', 'date' => $row['B'], 'reference' => $row['A']], $salesRows),
        ), fn (array $event): bool => $event['date'] > $asOf));

        $blocking = [];
        if ($conflicts !== []) $blocking[] = 'Bentrokan master produk: '.implode(', ', $conflicts);
        if ($priceConflicts !== []) $blocking[] = 'Harga master produk berbeda dari sumber; tidak ditimpa otomatis: '.implode(', ', $priceConflicts);
        if ($orphanDetails !== []) $blocking[] = 'Detail tanpa invoice: '.implode(', ', $orphanDetails);
        if ($duplicateInvoices !== []) $blocking[] = 'Invoice sumber duplikat: '.implode(', ', $duplicateInvoices);
        if ($missingRecipeInputs !== []) $blocking[] = 'Bahan resep tidak dikenal: '.implode(', ', $missingRecipeInputs);
        if ($existingInvoices !== []) $blocking[] = 'Invoice sudah ada di database: '.implode(', ', $existingInvoices);

        $setting = AccountingSetting::query()->where('outlet_id', $outlet->id)->first();
        if ($setting?->closed_through_date) {
            $closed = Carbon::parse($setting->closed_through_date)->toDateString();
            foreach ($events as $event) {
                if ($event['date'] <= $closed) {
                    $blocking[] = "Event {$event['type']} {$event['data']['source_reference']} berada pada periode tertutup {$closed}.";
                    break;
                }
            }
        }

        $stockProjection = $this->projectStock($outlet, $products, $events, $recipes);
        foreach ($stockProjection['negative'] as $issue) $blocking[] = $issue;

        return [
            'source' => ['path' => $path, 'sha256' => hash_file('sha256', $path), 'as_of' => $asOf, 'summary' => $summary['A'] ?? null],
            'counts' => ['products' => count($products), 'new_products' => count($newCodes), 'recipes' => count($recipes), 'sales' => count($salesRows), 'details' => count($detailRows), 'purchases' => count($purchaseRows), 'batches' => count($batchRows), 'events_to_post' => count($events), 'future_events' => count($futureEvents)],
            'mapping' => ['new_product_codes' => $newCodes, 'conflicts' => $conflicts, 'price_conflicts' => $priceConflicts, 'existing_invoices' => $existingInvoices],
            'master_products' => $products,
            'recipes' => $recipes,
            'expenses' => ['accepted' => [], 'pending' => $pendingExpenses, 'skipped' => $skippedExpenses],
            'events' => $events,
            'future_events' => $futureEvents,
            'stock_projection' => $stockProjection,
            'blocking_issues' => array_values(array_unique($blocking)),
            'posting_allowed' => $blocking === [],
            'policy' => 'Saldo awal Excel tidak digunakan; pengeluaran pending tidak diposting; event setelah as_of dipisahkan.',
        ];
    }

    /**
     * Build a non-posting reconciliation scenario from the first shortages.
     * Every generated event is explicitly marked as simulation data.
     */
    public function simulationPlan(array $plan, Outlet $outlet): array
    {
        $products = $this->sourceProductsFromPlan($plan);
        $recipes = array_column($plan['recipes'], null, 'finished_product_code');
        $events = $plan['events'];
        $extras = [];
        $sequence = 100000;

        for ($iteration = 0; $iteration < 100; $iteration++) {
            $allEvents = array_merge($events, $extras);
            usort($allEvents, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['rank']] <=> [$b['date'], $b['time'], $b['rank']]);
            $projection = $this->projectStock($outlet, $products, $allEvents, $plan['recipes']);
            if ($projection['negative_details'] === []) break;

            foreach ($projection['negative_details'] as $issue) {
                $code = $issue['code'];
                $date = $issue['date'];
                $time = $issue['time'];
                $shortage = $issue['shortage'];
                $recipe = $recipes[$code] ?? null;

                if ($issue['event_type'] === 'sale' && $recipe) {
                    $extras[] = $this->event($date, 'production', $this->timeBefore($time), [
                        'source_reference' => 'SIM-DEC-20261208:production:'.$code.':'.$sequence,
                        'recipe_code' => $recipe['code'], 'finished_product_code' => $code,
                        'output_quantity' => $shortage, 'items' => $recipe['items'], 'simulation' => true,
                    ]);
                    foreach ($recipe['items'] as $item) {
                        $ingredient = $products[$item['product_code']] ?? null;
                        if (! $ingredient) continue;
                        $quantity = $this->number((string) ((float) $item['quantity'] * (float) $shortage));
                        $extras[] = $this->event($date, 'purchase', $this->timeBefore($time, 2), [
                            'source_reference' => 'SIM-DEC-20261208:purchase:'.$item['product_code'].':'.$sequence,
                            'invoice_number' => null, 'product_code' => $item['product_code'], 'quantity' => $quantity,
                            'unit_cost' => $ingredient['purchase_price'], 'payment_method' => 'transfer', 'simulation' => true,
                        ]);
                    }
                } else {
                    $product = $products[$code] ?? null;
                    if (! $product) continue;
                    $extras[] = $this->event($date, 'purchase', $this->timeBefore($time), [
                        'source_reference' => 'SIM-DEC-20261208:purchase:'.$code.':'.$sequence,
                        'invoice_number' => null, 'product_code' => $code, 'quantity' => $shortage,
                        'unit_cost' => $product['purchase_price'], 'payment_method' => 'transfer', 'simulation' => true,
                    ]);
                }
                $sequence++;
            }
        }

        $allEvents = array_merge($events, $extras);
        usort($allEvents, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['rank']] <=> [$b['date'], $b['time'], $b['rank']]);
        $projection = $this->projectStock($outlet, $products, $allEvents, $plan['recipes']);

        return [
            'events' => $allEvents,
            'simulation_events' => array_values(array_filter($extras, fn (array $event): bool => $event['data']['simulation'] ?? false)),
            'stock_projection' => $projection,
            'posting_allowed' => $projection['negative'] === [],
            'assumptions' => [
                'Semua event SIM-DEC-20261208 adalah hipotetis dan bukan transaksi aktual.',
                'Pembelian simulasi memakai harga beli produk pada workbook dan metode transfer hanya sebagai asumsi ketersediaan dana.',
                'Biaya susu dan plastik tetap pending dan tidak dimasukkan ke HPP atau pengeluaran simulasi.',
            ],
        ];
    }

    /**
     * Post a validated simulation plan only into a database explicitly named
     * as a simulation database. Main and demo databases are rejected here.
     */
    public function postSimulation(User $owner, Outlet $outlet, array $plan, string $expectedDatabase, string $confirmation): array
    {
        $database = strtolower((string) DB::connection()->getDatabaseName());
        if ($confirmation !== 'CONFIRM-DECEMBER-SIMULATION') {
            throw ValidationException::withMessages(['simulation' => 'Posting simulasi memerlukan konfirmasi eksplisit.']);
        }
        if ($database !== strtolower($expectedDatabase) || in_array($database, ['sistem_kasir_buah', 'sistem_kasir_buah_demo'], true) || ! str_contains($database, 'simulation')) {
            throw ValidationException::withMessages(['database' => 'Posting simulasi hanya diizinkan pada database simulation terisolasi.']);
        }
        if (! ($plan['posting_allowed'] ?? false)) {
            throw ValidationException::withMessages(['simulation' => 'Skenario simulasi masih memiliki stok negatif.']);
        }
        if ($owner->role !== 'owner' || (int) $owner->outlet_id !== (int) $outlet->id) {
            throw ValidationException::withMessages(['user' => 'Posting simulasi wajib menggunakan Owner outlet staging.']);
        }

        return DB::transaction(function () use ($owner, $outlet, $plan): array {
            $products = [];
            foreach ($plan['master_products'] as $source) {
                $product = Product::query()->withTrashed()->where('code', $source['code'])->first();
                if (! $product) {
                    $category = Category::query()->firstOrCreate(['slug' => str($source['category'])->slug()], ['name' => $source['category'], 'is_active' => true]);
                    $unit = Unit::query()->firstOrCreate(['name' => $source['unit']], ['symbol' => $source['unit'], 'type' => $this->unitType($source['unit']), 'is_active' => true]);
                    $product = Product::create(['category_id' => $category->id, 'unit_id' => $unit->id, 'code' => $source['code'], 'name' => $source['name'], 'purchase_price' => $source['purchase_price'], 'selling_price' => $source['selling_price'], 'is_active' => true]);
                    app(StockService::class)->initializeProductStocks($product);
                }
                $products[$source['code']] = $product->fresh('unit');
            }

            $production = app(ProductionService::class);
            foreach ($plan['recipes'] as $source) {
                $finished = $products[$source['finished_product_code']] ?? null;
                if (! $finished) throw ValidationException::withMessages(['recipe' => 'Produk jadi resep simulasi tidak ditemukan.']);
                if (Recipe::query()->where('outlet_id', $outlet->id)->where('finished_product_id', $finished->id)->exists()) continue;
                $items = [];
                foreach ($source['items'] as $item) {
                    $ingredient = $products[$item['product_code']] ?? null;
                    if (! $ingredient) throw ValidationException::withMessages(['recipe' => 'Bahan resep simulasi tidak ditemukan.']);
                    $items[] = ['ingredient_product_id' => $ingredient->id, 'quantity_per_batch' => $item['quantity']];
                }
                $production->saveRecipe($owner, ['finished_product_id' => $finished->id, 'name' => $source['name'], 'standard_output_quantity' => '1.000', 'is_active' => true, 'items' => $items]);
            }

            return app(ClientExcelDatasetPostingAdapter::class)->postOperationalPlan($owner, $outlet, ['events' => $plan['events']], []);
        });
    }

    private function sheet(array $workbook, array $names): array
    {
        foreach ($names as $name) if (isset($workbook[$name])) return $workbook[$name];
        throw ValidationException::withMessages(['file' => 'Sheet ringkasan workbook Desember tidak ditemukan.']);
    }

    private function datedRows(array $rows, int $start, string $column): array
    {
        return array_values(array_filter(array_slice($rows, $start), fn (array $row): bool => $this->date($row[$column] ?? null) !== null));
    }

    private function normalizeProducts(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'code' => trim((string) $row['A']), ' ',
            'name' => trim((string) $row['B']),
            'category' => trim((string) $row['C']),
            'unit' => trim((string) $row['D']),
            'purchase_price' => $this->number($row['E']),
            'selling_price' => $this->number($row['F']),
        ], $rows);
    }

    private function normalizeRecipes(array $rows, array $productByName): array
    {
        $recipes = [];
        foreach ($rows as $row) {
            $items = [];
            preg_match_all('/([^()+]+?)\s*\(\s*([0-9]+(?:\.[0-9]+)?)\s*Kg\s*\)/i', (string) ($row['C'] ?? ''), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $name = trim($match[1]);
                $items[] = ['name' => $name, 'product_code' => $productByName[$this->normalizeName($name)] ?? null, 'quantity' => $this->number($match[2])];
            }
            $recipes[] = ['code' => trim((string) $row['A']), 'name' => trim((string) $row['B']), 'finished_product_code' => $productByName[$this->normalizeName((string) $row['B'])] ?? null, 'standard_output_quantity' => '1.000', 'items' => $items];
        }
        return $recipes;
    }

    private function projectStock(Outlet $outlet, array $products, array $events, array $recipes): array
    {
        $sourceCodes = array_column($products, 'code');
        $existing = Product::query()->whereIn('code', $sourceCodes)->get()->keyBy('code');
        $sourceByCode = array_column($products, null, 'code');
        $stock = [];
        foreach ($products as $source) {
            $product = $existing->get($source['code']);
            $stock[$source['code']] = $product ? (float) (OutletProductStock::query()->where('outlet_id', $outlet->id)->where('product_id', $product->id)->value('quantity') ?? 0) : 0.0;
        }
        $negative = [];
        $negativeCodes = [];
        $negativeDetails = [];
        foreach ($events as $event) {
            $changes = $this->eventStockChanges($event);
            foreach ($changes as $change) {
                $code = $change['product_code'];
                if ($code === null || $code === '') continue;
                $before = (float) ($stock[$code] ?? 0);
                $after = $before + $change['delta'];
                if ($after < -0.0005 && ! isset($negativeCodes[$code])) {
                    $negativeCodes[$code] = true;
                    $required = max(0, -$change['delta']);
                    $available = max(0, $before);
                    $negative[] = "Stok proyeksi negatif {$code} pertama kali setelah {$event['type']} {$event['data']['source_reference']}.";
                    $negativeDetails[] = [
                        'code' => $code,
                        'name' => $sourceByCode[$code]['name'] ?? $code,
                        'date' => $event['date'],
                        'time' => $event['time'],
                        'event_type' => $event['type'],
                        'source_reference' => $event['data']['source_reference'],
                        'available_before' => $this->formatQuantity($available),
                        'required' => $this->formatQuantity($required),
                        'shortage' => $this->formatQuantity(abs($after)),
                        'unit' => $sourceByCode[$code]['unit'] ?? 'unknown',
                        'cause' => $event['type'] === 'production'
                            ? 'Konsumsi bahan produksi terjadi sebelum stok bahan mencukupi.'
                            : 'Penjualan sumber terjadi sebelum stok produk mencukupi.',
                    ];
                }
                $stock[$code] = $after;
            }
        }
        return ['negative' => array_values(array_unique($negative)), 'negative_details' => $negativeDetails, 'ending_quantity' => $stock];
    }

    private function eventStockChanges(array $event): array
    {
        if ($event['type'] === 'purchase') {
            return [['product_code' => $event['data']['product_code'], 'delta' => (float) $event['data']['quantity']]];
        }

        if ($event['type'] === 'production') {
            $changes = [];
            foreach ($event['data']['items'] as $item) {
                if ($item['product_code'] !== null) {
                    $changes[] = [
                        'product_code' => $item['product_code'],
                        'delta' => -((float) $item['quantity'] * (float) $event['data']['output_quantity']),
                    ];
                }
            }
            if ($event['data']['finished_product_code']) {
                $changes[] = ['product_code' => $event['data']['finished_product_code'], 'delta' => (float) $event['data']['output_quantity']];
            }
            return $changes;
        }

        return array_map(fn (array $item): array => [
            'product_code' => $item['product_code'],
            'delta' => -(float) $item['quantity'],
        ], $event['data']['items']);
    }

    private function formatQuantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    private function event(string $date, string $type, string $time, array $data): array
    {
        return ['date' => $date, 'time' => $time, 'type' => $type, 'rank' => ['purchase' => 1, 'production' => 2, 'sale' => 3][$type], 'data' => $data];
    }

    private function sourceProductsFromPlan(array $plan): array
    {
        return array_column($plan['master_products'] ?? [], null, 'code');
    }

    private function timeBefore(string $time, int $seconds = 1): string
    {
        return Carbon::parse('2000-01-01 '.$time)->subSeconds($seconds)->format('H:i:s');
    }

    private function expenseData(array $row): array
    {
        return ['source_reference' => trim((string) $row['A']), 'date' => $row['B'], 'amount' => $this->number($row['E']), 'category' => $row['C'] ?? '', 'description' => $row['D'] ?? '', 'payment_method' => $this->payment($row['F'])];
    }

    private function classifyExpense(array $row): string
    {
        $text = strtolower(($row['C'] ?? '').' '.($row['D'] ?? ''));
        $hasMilk = str_contains($text, 'susu');
        $hasProductPackaging = str_contains($text, 'cup') || str_contains($text, 'mika') || str_contains($text, 'kantong') || str_contains($text, 'wrapping') || str_contains($text, 'sendok plastik');
        return ($hasMilk || $hasProductPackaging) ? 'pending' : 'skipped';
    }

    private function payment(mixed $value): string
    {
        $value = strtolower((string) $value);
        return str_contains($value, 'tunai') || str_contains($value, 'cash') ? 'cash' : 'transfer';
    }

    private function number(mixed $value): string
    {
        $value = trim(str_replace(',', '', (string) $value));
        return $value === '' ? '0' : $value;
    }

    private function date(mixed $value): ?string
    {
        $value = trim((string) $value);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    private function normalizeName(?string $value): string
    {
        return preg_replace('/\s+/', ' ', strtolower(trim((string) $value)));
    }

    private function unitType(?string $name, ?string $type = null): string
    {
        if ($type !== null) {
            return $type;
        }

        return in_array($this->normalizeName($name), ['kg', 'kilogram'], true) ? 'weight' : 'count';
    }

    private function duplicates(array $values): array
    {
        return array_keys(array_filter(array_count_values(array_filter($values)), fn (int $count): bool => $count > 1));
    }
}
