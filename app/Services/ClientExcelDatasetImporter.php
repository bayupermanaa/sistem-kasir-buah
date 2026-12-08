<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use ZipArchive;
use DOMDocument;

/**
 * Read-only preflight and import-plan builder for the client's XLSX dataset.
 *
 * This class deliberately does not write application data. Posting is enabled
 * only after the plan has no blockers and a future posting adapter has been
 * explicitly approved. The source workbook is never modified.
 */
class ClientExcelDatasetImporter
{
    private const REQUIRED_SHEETS = [
        'Ringkasan & Saldo',
        'Master Produk & Stok',
        'Transaksi Penjualan',
        'Detail Item Terjual',
        'Pembelian Buah (Restok)',
        'Resep & Produksi',
        'Pengeluaran Operasional',
        'Arus Kas Harian',
    ];

    private const ALLOWED_OMITTED_RECIPE_INPUTS = [
        'Gula', 'Es', 'Susu', 'Cokelat', 'Kotak Mika', 'Gelas Cup',
    ];

    /**
     * Read an XLSX workbook without validating or posting it. Incremental
     * importers use the same parser so source handling stays consistent.
     */
    public function readSourceWorkbook(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak ditemukan atau tidak dapat dibaca.']);
        }

        return $this->readWorkbook($path);
    }

    public function inspect(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak ditemukan atau tidak dapat dibaca.']);
        }

        $hash = hash_file('sha256', $path);
        $workbook = $this->readWorkbook($path);
        $missingSheets = array_values(array_diff(self::REQUIRED_SHEETS, array_keys($workbook)));
        if ($missingSheets !== []) {
            throw ValidationException::withMessages(['file' => 'Sheet wajib tidak tersedia: '.implode(', ', $missingSheets)]);
        }

        $products = $this->dataRows($workbook['Master Produk & Stok'], 3);
        $sales = $this->rowsWithDate($workbook['Transaksi Penjualan'], 3, 'B');
        $details = $this->rowsWithDate($workbook['Detail Item Terjual'], 3, 'B');
        $purchases = $this->rowsWithDate($workbook['Pembelian Buah (Restok)'], 3, 'B');
        $recipeRows = $this->dataRows($workbook['Resep & Produksi'], 4);
        $batchRows = array_values(array_filter($recipeRows, fn (array $row) => $this->looksLikeDate($row['H'] ?? null)));
        $expenses = $this->rowsWithDate($workbook['Pengeluaran Operasional'], 3, 'B');

        $productCodes = array_values(array_filter(array_map(fn (array $row) => trim((string) ($row['A'] ?? '')), $products)));
        $invoiceNumbers = array_values(array_filter(array_map(fn (array $row) => trim((string) ($row['A'] ?? '')), $sales)));
        $detailInvoices = array_values(array_filter(array_map(fn (array $row) => trim((string) ($row['A'] ?? '')), $details)));
        $purchaseNumbers = array_values(array_filter(array_map(fn (array $row) => trim((string) ($row['A'] ?? '')), $purchases)));

        $duplicateInvoices = $this->duplicates($invoiceNumbers);
        $duplicatePurchases = $this->duplicates($purchaseNumbers);
        $invoiceSet = array_fill_keys($invoiceNumbers, true);
        $orphanDetails = array_values(array_filter($detailInvoices, fn (string $invoice) => ! isset($invoiceSet[$invoice])));

        $salesTotal = $this->sumColumn($sales, 'F');
        $salesCost = $this->sumColumn($sales, 'G');
        $purchasesTotal = $this->sumColumn($purchases, 'H');
        $expenseTotal = $this->sumColumn($expenses, 'E');
        $recipeCodes = array_values(array_filter(array_map(fn (array $row) => trim((string) ($row['A'] ?? '')), $recipeRows)));
        $batchRecipeCodes = array_values(array_filter(array_map(fn (array $row) => trim((string) ($row['I'] ?? '')), $batchRows)));
        $missingRecipeCodes = array_values(array_diff(array_unique($batchRecipeCodes), array_unique($recipeCodes)));

        $omittedKnownInputs = [];
        foreach ($recipeRows as $row) {
            $composition = strtolower((string) ($row['C'] ?? ''));
            foreach (self::ALLOWED_OMITTED_RECIPE_INPUTS as $input) {
                if (str_contains($composition, strtolower($input))) {
                    $omittedKnownInputs[$input] = true;
                }
            }
        }

        $blockingIssues = [];
        if (count($productCodes) !== 22) {
            $blockingIssues[] = 'Jumlah produk sumber bukan 22.';
        }
        if (count($sales) !== 2506 || count($details) !== 5208) {
            $blockingIssues[] = 'Jumlah transaksi/detail tidak sesuai target sumber.';
        }
        if (count($purchases) !== 87 || count($batchRows) !== 27 || count($expenses) !== 18) {
            $blockingIssues[] = 'Jumlah pembelian, batch produksi, atau pengeluaran tidak sesuai sumber.';
        }
        if ($duplicateInvoices !== []) {
            $blockingIssues[] = 'Nomor transaksi sumber duplikat: '.implode(', ', $duplicateInvoices);
        }
        if ($duplicatePurchases !== []) {
            $blockingIssues[] = 'Nomor pembelian sumber duplikat: '.implode(', ', $duplicatePurchases);
        }
        if ($orphanDetails !== []) {
            $blockingIssues[] = 'Detail penjualan memiliki nomor nota yang tidak ditemukan di transaksi.';
        }
        if ($missingRecipeCodes !== []) {
            $blockingIssues[] = 'Batch produksi memakai kode resep yang tidak ditemukan.';
        }

        return [
            'source' => [
                'path' => $path,
                'sha256' => $hash,
                'size' => filesize($path),
                'sheets' => array_keys($workbook),
            ],
            'counts' => [
                'products' => count($products),
                'sales' => count($sales),
                'details' => count($details),
                'purchases' => count($purchases),
                'recipes' => count(array_unique($recipeCodes)),
                'production_batches' => count($batchRows),
                'expenses' => count($expenses),
            ],
            'totals' => [
                'sales' => $salesTotal,
                'sales_hpp_source' => $salesCost,
                'purchases' => $purchasesTotal,
                'expenses' => $expenseTotal,
            ],
            'reconciliation' => [
                'duplicate_invoices' => $duplicateInvoices,
                'duplicate_purchases' => $duplicatePurchases,
                'orphan_detail_count' => count($orphanDetails),
                'missing_recipe_codes' => $missingRecipeCodes,
                'omitted_known_inputs' => array_keys($omittedKnownInputs),
            ],
            'blocking_issues' => $blockingIssues,
            'posting_allowed' => $blockingIssues === [],
            'posting_adapter_ready' => $this->postingAdapterReady(),
            'posting_adapter_note' => $this->postingAdapterReady()
                ? 'Adapter posting kronologis tersedia dan dapat diuji pada database terisolasi.'
                : 'Posting ditahan sampai adapter kronologis tersedia.',
            'source_reference_prefix' => 'client-xlsx-'.$hash,
        ];
    }

    public function assertPostable(string $path): array
    {
        $plan = $this->inspect($path);
        if (! $plan['posting_allowed']) {
            throw ValidationException::withMessages([
                'dataset' => 'Dataset belum aman diposting: '.implode(' ', $plan['blocking_issues']),
            ]);
        }

        return $plan;
    }

    /**
     * Build a deterministic, side-effect-free event plan from the workbook.
     * The planner is deliberately separate from posting so it can be audited
     * and tested before any database connection is selected.
     */
    public function planEvents(string $path): array
    {
        $plan = $this->assertPostable($path);
        $workbook = $this->readWorkbook($path);
        $products = $this->productRows($workbook['Master Produk & Stok']);
        $productByCode = array_column($products, null, 'code');
        $productByName = [];
        foreach ($products as $product) {
            $productByName[$this->normalizeName($product['name'])] = $product;
        }

        $recipes = $this->recipeDefinitions($workbook['Resep & Produksi'], $productByCode, $productByName);
        $events = [];
        $sequence = 0;

        foreach ($products as $product) {
            $events[] = $this->event('initial_stock', '2026-08-01', '00:00:00', 0, ++$sequence, [
                'product_code' => $product['code'],
                'quantity' => $product['opening_quantity'],
                'minimum_stock' => '0.000',
                'reason' => 'Saldo stok awal sumber Excel',
            ]);
        }

        foreach ($this->dataRows($workbook['Pembelian Buah (Restok)'], 3) as $row) {
            if (trim((string) ($row['D'] ?? '')) === '') continue;
            $events[] = $this->event('purchase', $this->dateValue($row['B'] ?? null), '00:10:00', 10, ++$sequence, [
                'source_reference' => trim((string) ($row['A'] ?? '')),
                'product_code' => trim((string) ($row['D'] ?? '')),
                'quantity' => $this->decimal($row['F'] ?? 0, 3),
                'unit_cost' => $this->decimal($row['G'] ?? 0, 2),
                'total_cost' => $this->decimal($row['H'] ?? 0, 2),
                'payment_method' => $this->paymentMethod($row['I'] ?? ''),
                'invoice_number' => trim((string) ($row['A'] ?? '')),
            ]);
        }

        foreach ($this->dataRows($workbook['Resep & Produksi'], 4) as $row) {
            if (! $this->looksLikeDate($row['H'] ?? null)) {
                continue;
            }
            $recipeCode = trim((string) ($row['I'] ?? ''));
            $recipe = $recipes[$recipeCode] ?? null;
            if (! $recipe) {
                continue;
            }
            $events[] = $this->event('production', $this->dateValue($row['H'] ?? null), '00:20:00', 20, ++$sequence, [
                'source_reference' => trim((string) ($row['G'] ?? '')),
                'batch_number' => trim((string) ($row['G'] ?? '')),
                'recipe_code' => $recipeCode,
                'finished_product_code' => $recipe['finished_product_code'],
                'output_quantity' => $this->decimal($row['K'] ?? 0, 3),
                'source_total_cost' => $this->decimal($row['M'] ?? 0, 2),
                'items' => $recipe['items'],
            ]);
        }

        $saleRows = $this->rowsWithDate($workbook['Transaksi Penjualan'], 3, 'B');
        $detailRows = $this->rowsWithDate($workbook['Detail Item Terjual'], 3, 'B');
        $detailsByInvoice = [];
        foreach ($detailRows as $row) {
            $invoice = trim((string) ($row['A'] ?? ''));
            $detailsByInvoice[$invoice][] = [
                'product_code' => trim((string) ($row['D'] ?? '')),
                'quantity' => $this->decimal($row['H'] ?? 0, 3),
                'unit_price' => $this->decimal($row['J'] ?? 0, 2),
            ];
        }
        foreach ($saleRows as $row) {
            $invoice = trim((string) ($row['A'] ?? ''));
            $events[] = $this->event('sale', $this->dateValue($row['B'] ?? null), trim((string) ($row['C'] ?? '00:00:00')), 50, ++$sequence, [
                'source_reference' => $invoice,
                'invoice_number' => $invoice,
                'payment_method' => $this->paymentMethod($row['I'] ?? ''),
                'cash_received' => $this->decimal($row['J'] ?? 0, 2),
                'source_total' => $this->decimal($row['F'] ?? 0, 2),
                'items' => $detailsByInvoice[$invoice] ?? [],
            ]);
        }

        foreach ($this->rowsWithDate($workbook['Pengeluaran Operasional'], 3, 'B') as $row) {
            $events[] = $this->event('expense', $this->dateValue($row['B'] ?? null), '23:00:00', 60, ++$sequence, [
                'source_reference' => trim((string) ($row['A'] ?? '')),
                'category' => trim((string) ($row['C'] ?? 'Lainnya')),
                'description' => trim((string) ($row['D'] ?? 'Pengeluaran operasional')),
                'amount' => $this->decimal($row['E'] ?? 0, 2),
                'payment_method' => $this->paymentMethod($row['F'] ?? ''),
            ]);
        }

        $events = $this->addJustInTimeReconciliation($events, $products, $recipes, $sequence, $plan['source_reference_prefix']);
        $events = $this->stabilizeEventBalances($events, $products, $recipes, $sequence, $plan['source_reference_prefix']);
        usort($events, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['priority'], $a['sequence']] <=> [$b['date'], $b['time'], $b['priority'], $b['sequence']]);

        return [
            'source' => $plan['source'],
            'master_products' => $products,
            'recipes' => array_values($recipes),
            'counts' => [
                'events' => count($events),
                'source_purchases' => count(array_filter($events, fn ($e) => $e['type'] === 'purchase' && str_starts_with($e['data']['source_reference'] ?? '', 'PO-'))),
                'additional_purchases' => count(array_filter($events, fn ($e) => $e['type'] === 'purchase' && str_starts_with($e['data']['source_reference'] ?? '', $plan['source_reference_prefix'].':purchase:'))),
                'source_production' => count(array_filter($events, fn ($e) => $e['type'] === 'production' && str_starts_with($e['data']['source_reference'] ?? '', 'PRD-'))),
                'additional_production' => count(array_filter($events, fn ($e) => $e['type'] === 'production' && str_starts_with($e['data']['source_reference'] ?? '', $plan['source_reference_prefix'].':production:'))),
                'sales' => count(array_filter($events, fn ($e) => $e['type'] === 'sale')),
            ],
            'events' => $events,
            'posting_adapter_ready' => $this->postingAdapterReady(),
            'posting_adapter_note' => $this->postingAdapterReady()
                ? 'Adapter posting tersedia; hasil posting wajib diverifikasi pada database testing terisolasi.'
                : 'Planner tersedia; adapter posting belum tersedia.',
        ];
    }

    private function postingAdapterReady(): bool
    {
        return class_exists(ClientExcelDatasetPostingAdapter::class)
            && method_exists(ClientExcelDatasetPostingAdapter::class, 'postMasterAndOpening')
            && method_exists(ClientExcelDatasetPostingAdapter::class, 'postOperationalPlan');
    }

    private function event(string $type, string $date, string $time, int $priority, int $sequence, array $data): array
    {
        return compact('type', 'date', 'time', 'priority', 'sequence', 'data');
    }

    private function productRows(array $rows): array
    {
        $result = [];
        foreach ($this->dataRows($rows, 3) as $row) {
            $code = trim((string) ($row['A'] ?? ''));
            if ($code === '') continue;
            $result[] = [
                'code' => $code,
                'name' => trim((string) ($row['B'] ?? '')),
                'category' => trim((string) ($row['C'] ?? 'Buah Segar')),
                'unit' => trim((string) ($row['D'] ?? 'Kg')),
                'purchase_price' => $this->decimal($row['E'] ?? 0, 2),
                'selling_price' => $this->decimal($row['F'] ?? 0, 2),
                'opening_quantity' => $this->decimal($row['G'] ?? 0, 3),
            ];
        }
        return $result;
    }

    private function recipeDefinitions(array $rows, array $productsByCode, array $productsByName): array
    {
        $result = [];
        foreach ($this->dataRows($rows, 4) as $row) {
            $code = trim((string) ($row['A'] ?? ''));
            if ($code === '' || isset($result[$code])) continue;
            $finished = $productsByName[$this->normalizeName($row['B'] ?? '')] ?? null;
            if (! $finished) continue;
            $items = [];
            preg_match_all('/([^+()]+?)\s*\((\d+(?:\.\d+)?)\s*Kg\)/i', (string) ($row['C'] ?? ''), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $ingredient = $productsByName[$this->normalizeName($match[1])] ?? null;
                if ($ingredient) $items[] = ['product_code' => $ingredient['code'], 'quantity_per_batch' => $this->decimal($match[2], 3)];
            }
            if ($items === []) continue;
            $result[$code] = [
                'code' => $code,
                'name' => trim((string) ($row['B'] ?? $code)),
                'finished_product_code' => $finished['code'],
                'standard_output_quantity' => '1.000',
                'items' => $items,
            ];
        }
        return $result;
    }

    private function addJustInTimeReconciliation(array $events, array $products, array $recipes, int &$sequence, string $sourcePrefix): array
    {
        // Reconcile against the actual chronological source events. A sale
        // that would go below zero creates the minimum finished-goods batch
        // immediately before that sale; missing fruit is purchased immediately
        // before the generated batch. No previously proposed batch count is
        // used as an input.
        $balances = [];
        $productByCode = [];
        foreach ($products as $product) {
            $balances[$product['code']] = (float) $product['opening_quantity'];
            $productByCode[$product['code']] = $product;
        }
        $recipeByFinished = [];
        foreach ($recipes as $recipe) $recipeByFinished[$recipe['finished_product_code']] = $recipe;
        $result = [];
        usort($events, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['priority'], $a['sequence']] <=> [$b['date'], $b['time'], $b['priority'], $b['sequence']]);

        foreach ($events as $event) {
            if ($event['type'] === 'sale') {
                foreach ($event['data']['items'] as $saleItem) {
                    $code = $saleItem['product_code'];
                    if (! isset($balances[$code])) continue;
                    $required = (float) $saleItem['quantity'];
                    $available = $balances[$code];
                    if ($available + 0.0005 < $required && ! isset($recipeByFinished[$code])) {
                        $missing = $required - $available;
                        $sourceProduct = $productByCode[$code] ?? null;
                        if ($sourceProduct) {
                            $result[] = $this->event('purchase', $event['date'], '00:10:00', 10, ++$sequence, [
                                'source_reference' => $sourcePrefix.':purchase:'.$sequence,
                                'product_code' => $code,
                                'quantity' => number_format($missing, 3, '.', ''),
                                'unit_cost' => $sourceProduct['purchase_price'],
                                'total_cost' => number_format($missing * (float) $sourceProduct['purchase_price'], 2, '.', ''),
                                'payment_method' => 'bank',
                                'invoice_number' => null,
                            ]);
                            $balances[$code] += $missing;
                        }
                    }
                    if ($available + 0.0005 < $required && isset($recipeByFinished[$code])) {
                        $recipe = $recipeByFinished[$code];
                        $output = ceil(($required - $available) * 1000) / 1000;
                        foreach ($recipe['items'] as $ingredient) {
                            $needed = (float) $ingredient['quantity_per_batch'] * $output;
                            $missing = $needed - ($balances[$ingredient['product_code']] ?? 0.0);
                            if ($missing > 0.0005) {
                                $sourceProduct = $productByCode[$ingredient['product_code']] ?? null;
                                if (! $sourceProduct) continue;
                                $result[] = $this->event('purchase', $event['date'], '00:15:00', 15, ++$sequence, [
                                    'source_reference' => $sourcePrefix.':purchase:'.$sequence,
                                    'product_code' => $ingredient['product_code'],
                                    'quantity' => number_format($missing, 3, '.', ''),
                                    'unit_cost' => $sourceProduct['purchase_price'],
                                    'total_cost' => number_format($missing * (float) $sourceProduct['purchase_price'], 2, '.', ''),
                                    'payment_method' => 'bank',
                                    'invoice_number' => null,
                                ]);
                                $balances[$ingredient['product_code']] = ($balances[$ingredient['product_code']] ?? 0.0) + $missing;
                            }
                        }
                        $result[] = $this->event('production', $event['date'], '00:18:00', 18, ++$sequence, [
                            'source_reference' => $sourcePrefix.':production:'.$sequence,
                            'batch_number' => null,
                            'recipe_code' => $recipe['code'],
                            'finished_product_code' => $code,
                            'output_quantity' => number_format($output, 3, '.', ''),
                            'source_total_cost' => null,
                            'items' => $recipe['items'],
                        ]);
                        foreach ($recipe['items'] as $ingredient) {
                            $balances[$ingredient['product_code']] -= (float) $ingredient['quantity_per_batch'] * $output;
                        }
                        $balances[$code] += $output;
                    }
                }
            }

            if ($event['type'] === 'production') {
                foreach ($event['data']['items'] as $ingredient) {
                    $needed = (float) $ingredient['quantity_per_batch'] * (float) $event['data']['output_quantity'];
                    $missing = $needed - ($balances[$ingredient['product_code']] ?? 0.0);
                    if ($missing <= 0.0005) continue;
                    $sourceProduct = $productByCode[$ingredient['product_code']] ?? null;
                    if (! $sourceProduct) continue;
                    $result[] = $this->event('purchase', $event['date'], '00:15:00', 15, ++$sequence, [
                        'source_reference' => $sourcePrefix.':purchase:'.$sequence,
                        'product_code' => $ingredient['product_code'],
                        'quantity' => number_format($missing, 3, '.', ''),
                        'unit_cost' => $sourceProduct['purchase_price'],
                        'total_cost' => number_format($missing * (float) $sourceProduct['purchase_price'], 2, '.', ''),
                        'payment_method' => 'bank',
                        'invoice_number' => null,
                    ]);
                    $balances[$ingredient['product_code']] = ($balances[$ingredient['product_code']] ?? 0.0) + $missing;
                }
            }

            $result[] = $event;
            if ($event['type'] === 'purchase' && isset($balances[$event['data']['product_code']])) {
                $balances[$event['data']['product_code']] += (float) $event['data']['quantity'];
            } elseif ($event['type'] === 'production') {
                foreach ($event['data']['items'] as $item) {
                    if (isset($balances[$item['product_code']])) $balances[$item['product_code']] -= (float) $item['quantity_per_batch'] * (float) $event['data']['output_quantity'];
                }
                if (isset($balances[$event['data']['finished_product_code']])) $balances[$event['data']['finished_product_code']] += (float) $event['data']['output_quantity'];
            } elseif ($event['type'] === 'sale') {
                foreach ($event['data']['items'] as $item) if (isset($balances[$item['product_code']])) $balances[$item['product_code']] -= (float) $item['quantity'];
            }
        }
        return $result;
    }

    private function stabilizeEventBalances(array $events, array $products, array $recipes, int &$sequence, string $sourcePrefix): array
    {
        $productByCode = [];
        $recipeByFinished = [];
        foreach ($products as $product) $productByCode[$product['code']] = $product;
        foreach ($recipes as $recipe) $recipeByFinished[$recipe['finished_product_code']] = $recipe;

        for ($pass = 0; $pass < 3; $pass++) {
            $balances = [];
            foreach ($products as $product) $balances[$product['code']] = (float) $product['opening_quantity'];
            $result = [];
            $changed = false;
            usort($events, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['priority'], $a['sequence']] <=> [$b['date'], $b['time'], $b['priority'], $b['sequence']]);

            $addPurchase = function (string $date, string $code, float $quantity, int $priority) use (&$result, &$balances, &$sequence, $productByCode, $sourcePrefix): void {
                if ($quantity <= 0.0005 || ! isset($productByCode[$code])) return;
                $product = $productByCode[$code];
                $result[] = $this->event('purchase', $date, $priority === 10 ? '00:10:00' : '00:15:00', $priority, ++$sequence, [
                    'source_reference' => $sourcePrefix.':purchase:'.$sequence,
                    'product_code' => $code,
                    'quantity' => number_format($quantity, 3, '.', ''),
                    'unit_cost' => $product['purchase_price'],
                    'total_cost' => number_format($quantity * (float) $product['purchase_price'], 2, '.', ''),
                    'payment_method' => 'bank',
                    'invoice_number' => null,
                ]);
                $balances[$code] = ($balances[$code] ?? 0.0) + $quantity;
            };

            foreach ($events as $event) {
                if ($event['type'] === 'purchase') {
                    if (isset($balances[$event['data']['product_code']])) $balances[$event['data']['product_code']] += (float) $event['data']['quantity'];
                } elseif ($event['type'] === 'production') {
                    foreach ($event['data']['items'] as $item) {
                        $needed = (float) $item['quantity_per_batch'] * (float) $event['data']['output_quantity'];
                        $addPurchase($event['date'], $item['product_code'], $needed - ($balances[$item['product_code']] ?? 0.0), 15);
                        $balances[$item['product_code']] = ($balances[$item['product_code']] ?? 0.0) - $needed;
                    }
                    $balances[$event['data']['finished_product_code']] = ($balances[$event['data']['finished_product_code']] ?? 0.0) + (float) $event['data']['output_quantity'];
                } elseif ($event['type'] === 'sale') {
                    foreach ($event['data']['items'] as $item) {
                        $code = $item['product_code'];
                        $required = (float) $item['quantity'];
                        $missing = $required - ($balances[$code] ?? 0.0);
                        if ($missing > 0.0005 && isset($recipeByFinished[$code])) {
                            $recipe = $recipeByFinished[$code];
                            $output = ceil($missing * 1000) / 1000;
                            foreach ($recipe['items'] as $ingredient) {
                                $needed = (float) $ingredient['quantity_per_batch'] * $output;
                                $addPurchase($event['date'], $ingredient['product_code'], $needed - ($balances[$ingredient['product_code']] ?? 0.0), 15);
                                $balances[$ingredient['product_code']] = ($balances[$ingredient['product_code']] ?? 0.0) - $needed;
                            }
                            $result[] = $this->event('production', $event['date'], '00:18:00', 18, ++$sequence, [
                                'source_reference' => $sourcePrefix.':production:'.$sequence,
                                'batch_number' => null,
                                'recipe_code' => $recipe['code'],
                                'finished_product_code' => $code,
                                'output_quantity' => number_format($output, 3, '.', ''),
                                'source_total_cost' => null,
                                'items' => $recipe['items'],
                            ]);
                            $balances[$code] = ($balances[$code] ?? 0.0) + $output;
                            $changed = true;
                        } elseif ($missing > 0.0005) {
                            $addPurchase($event['date'], $code, $missing, 10);
                            $changed = true;
                        }
                        $balances[$code] = ($balances[$code] ?? 0.0) - $required;
                    }
                }
                $result[] = $event;
            }
            $events = $result;
            if (! $changed) break;
        }
        return $events;
    }

    private function normalizeName(mixed $value): string
    {
        return strtoupper(trim(preg_replace('/\s+/', ' ', (string) $value) ?? ''));
    }

    private function dateValue(mixed $value): string
    {
        return trim((string) $value);
    }

    private function decimal(mixed $value, int $scale): string
    {
        $text = trim((string) $value);
        if ($text === '') return number_format(0, $scale, '.', '');
        return number_format((float) str_replace(',', '', $text), $scale, '.', '');
    }

    private function paymentMethod(mixed $value): string
    {
        return stripos((string) $value, 'tunai') !== false ? 'cash' : 'bank';
    }

    private function readWorkbook(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => 'PHP ZipArchive diperlukan untuk membaca XLSX.']);
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => 'Workbook XLSX tidak dapat dibuka.']);
        }

        $workbook = $this->xml($zip, 'xl/workbook.xml');
        $relationships = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
        $shared = $this->sharedStrings($zip);
        $targets = [];
        foreach ($relationships->getElementsByTagName('Relationship') as $relationship) {
            $targets[$relationship->getAttribute('Id')] = ltrim($relationship->getAttribute('Target'), '/');
        }

        $result = [];
        foreach ($workbook->getElementsByTagName('sheet') as $sheet) {
            $name = $sheet->getAttribute('name');
            $rid = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            $target = $targets[$rid] ?? null;
            if (! $target) {
                continue;
            }
            $target = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            $result[$name] = $this->sheetRows($this->xml($zip, $target), $shared);
        }
        $zip->close();

        return $result;
    }

    private function xml(ZipArchive $zip, string $path): DOMDocument
    {
        $document = new DOMDocument();
        $document->loadXML($zip->getFromName($path) ?: '');

        return $document;
    }

    private function sharedStrings(ZipArchive $zip): array
    {
        $content = $zip->getFromName('xl/sharedStrings.xml');
        if ($content === false) {
            return [];
        }
        $document = new DOMDocument();
        $document->loadXML($content);
        $values = [];
        foreach ($document->getElementsByTagName('si') as $item) {
            $text = '';
            foreach ($item->getElementsByTagName('t') as $node) {
                $text .= $node->nodeValue;
            }
            $values[] = $text;
        }

        return $values;
    }

    private function sheetRows(DOMDocument $document, array $shared): array
    {
        $rows = [];
        $xml = $document->saveXML();
        preg_match_all('/<row\b[^>]*>.*?<\/row>/s', $xml, $rowMatches);
        foreach ($rowMatches[0] as $rowXml) {
            $values = [];
            preg_match_all('/<c\b([^>]*)>(.*?)<\/c>|<c\b([^>]*)\/>/s', $rowXml, $cellMatches, PREG_SET_ORDER);
            foreach ($cellMatches as $cellMatch) {
                $attributes = ($cellMatch[1] ?? '').($cellMatch[3] ?? '');
                $content = $cellMatch[2] ?? '';
                preg_match('/\br="([A-Z]+\d+)"/', $attributes, $referenceMatch);
                preg_match('/^[A-Z]+/', $referenceMatch[1] ?? '', $matches);
                $column = $matches[0] ?? '';
                $value = '';
                preg_match('/<v>(.*?)<\/v>/s', $content, $valueMatch);
                if (isset($valueMatch[1])) {
                    $value = html_entity_decode($valueMatch[1], ENT_XML1);
                    if (preg_match('/\bt="s"/', $attributes)) {
                        $value = $shared[(int) $value] ?? '';
                    }
                } elseif (preg_match('/\bt="inlineStr"/', $attributes)) {
                    preg_match_all('/<t[^>]*>(.*?)<\/t>/s', $content, $textMatches);
                    $value = html_entity_decode(implode('', $textMatches[1] ?? []), ENT_XML1);
                }
                if ($column !== '') {
                    $values[$column] = $value;
                }
            }
            $rows[] = $values;
        }

        return $rows;
    }

    private function dataRows(array $rows, int $start): array
    {
        return array_values(array_filter(array_slice($rows, $start), fn (array $row) => array_filter($row, fn ($value) => $value !== '') !== []));
    }

    private function rowsWithDate(array $rows, int $start, string $dateColumn): array
    {
        return array_values(array_filter($this->dataRows($rows, $start), fn (array $row) => $this->looksLikeDate($row[$dateColumn] ?? null)));
    }

    private function looksLikeDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1;
    }

    private function duplicates(array $values): array
    {
        return array_keys(array_filter(array_count_values($values), fn (int $count) => $count > 1));
    }

    private function sumColumn(array $rows, string $column): string
    {
        $total = 0;
        foreach ($rows as $row) {
            $value = trim((string) ($row[$column] ?? ''));
            if ($value === '') {
                continue;
            }
            $total += (float) str_replace(',', '', $value);
        }

        return number_format($total, 2, '.', '');
    }
}
