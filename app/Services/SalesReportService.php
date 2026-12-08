<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Product;
use App\Models\Expense;
use App\Models\OutletProductStock;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\StockPurchase;
use App\Models\User;
use App\Support\DecimalMath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SalesReportService
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly BalanceSheetService $balanceSheetService,
        private readonly ProfitLossService $profitLossService,
        private readonly CashFlowService $cashFlowService,
    )
    {
    }

    public function build(Request $request, ?User $user): array
    {
        [$dateFrom, $dateTo, $preset] = $this->resolveDateRange($request);
        $outletId = $this->singleOutletService->getDefaultOutletId();
        $cashierId = $this->resolveCashierId($request, $user, $outletId);
        $financialAccessible = $user?->role === 'owner';

        $filters = [
            'preset' => $preset,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'cashier_id' => $cashierId,
        ];

        $transactionQuery = $this->baseTransactionQuery($outletId, $filters);
        $itemQuery = $this->baseItemQuery($outletId, $filters);
        $expenseQuery = $this->baseExpenseQuery($outletId, $filters);
        $stockPurchaseQuery = $this->baseStockPurchaseQuery($outletId, $filters);

        $summary = [
            'total_transactions' => (clone $transactionQuery)->count(),
            'total_sales' => $this->sumMoney($transactionQuery, 'total'),
            'total_discount' => $this->sumMoney($transactionQuery, 'discount'),
            'total_weight' => $this->sumQuantity($itemQuery, 'transaction_items.quantity'),
            'total_item_lines' => (int) (clone $itemQuery)->count(),
            'total_product_types' => (int) (clone $itemQuery)->distinct('transaction_items.product_id')->count('transaction_items.product_id'),
            'average_transaction' => $this->averageMoney($transactionQuery, 'total'),
        ];

        $financialReports = $financialAccessible
            ? $this->buildFinancialReports($outletId, $filters, $transactionQuery, $expenseQuery, $itemQuery, $stockPurchaseQuery)
            : $this->buildRestrictedFinancialReports();

        return [
            'summary' => $summary,
            'topProducts' => $this->topProductsQuery($outletId, $filters)->limit(10)->get(),
            'cashierPerformance' => $this->cashierPerformanceQuery($outletId, $filters)->get(),
            'dailyTrends' => $this->dailyTrendQuery($outletId, $filters)->get(),
            'financialReports' => $financialReports,
            'financialAccessible' => $financialAccessible,
            'filters' => $filters,
            'cashiers' => $user?->role === 'owner'
                ? User::query()
                    ->where('role', 'cashier')
                    ->where('outlet_id', $outletId)
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : collect(),
            'hasCompletedTransactions' => (clone $transactionQuery)->exists(),
            'reportPeriod' => $this->formatPeriodLabel($filters['date_from'], $filters['date_to']),
            'printedAt' => Carbon::now(),
            'storeName' => $this->singleOutletService->getDefaultOutletName(),
            'selectedCashierName' => $this->selectedCashierName($user, $filters),
        ];
    }

    public function buildFinancialPage(Request $request, User $user, string $section): array
    {
        abort_unless($user->role === 'owner', 403);

        $report = $this->build($request, $user);
        $outletId = $this->singleOutletService->getDefaultOutletId();
        $report['section'] = $section;
        $report['operatingExpenses'] = $this->baseExpenseQuery($outletId, $report['filters'])
            ->with(['creator:id,name'])
            ->latest('expense_date')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return $report;
    }
    public function exportFilename(array $filters, string $extension): string
    {
        $from = $filters['date_from'] ?? Carbon::today()->toDateString();
        $to = $filters['date_to'] ?? Carbon::today()->toDateString();

        return sprintf(
            'laporan-penjualan-%s-sampai-%s.%s',
            $from,
            $to,
            ltrim($extension, '.')
        );
    }

    public function exportCsv(array $report): string
    {
        $formatRupiah = fn ($value) => number_format((float) $value, 0, ',', '.');
        $formatWeight = fn ($value) => number_format((float) $value, 3, ',', '.');

        $lines = [];
        $lines[] = ['Ringkasan'];
        $lines[] = ['Periode', $report['reportPeriod']];
        $lines[] = ['Dicetak', $report['printedAt']->translatedFormat('d/m/Y H:i')];
        $lines[] = ['Toko', $report['storeName']];
        $lines[] = ['Kasir', $report['selectedCashierName'] ?? 'Semua kasir'];
        $lines[] = ['Total Transaksi', $report['summary']['total_transactions']];
        $lines[] = ['Total Omzet', $formatRupiah($report['summary']['total_sales'])];
        $lines[] = ['Total Diskon', $formatRupiah($report['summary']['total_discount'])];
        $lines[] = ['Jenis Produk Terjual', number_format((int) $report['summary']['total_product_types'], 0, ',', '.').' jenis'];
        $lines[] = ['Total Baris Item', number_format((int) $report['summary']['total_item_lines'], 0, ',', '.').' item'];
        $lines[] = ['Rata-rata Transaksi', $formatRupiah($report['summary']['average_transaction'])];
        if (($report['financialReports']['cashFlow'] ?? null) !== null) {
            $lines[] = ['Kas Keluar Operasional', $formatRupiah($report['financialReports']['cashFlow']['cash_out_expenses'] ?? 0)];
        $lines[] = ['Kas Keluar Pembelian Stok', $formatRupiah($report['financialReports']['cashFlow']['cash_out_stock_purchases'] ?? 0)];
            $lines[] = ['Kas Keluar Pembelian Aset', $formatRupiah($report['financialReports']['cashFlow']['cash_out_assets'] ?? 0)];
            $lines[] = ['Persediaan', $formatRupiah($report['financialReports']['balanceSheet']['assets']['inventory_value'] ?? 0)];
            $lines[] = ['Aset Tetap Aktif', $formatRupiah($report['financialReports']['balanceSheet']['assets']['fixed_asset_value'] ?? 0)];
            $lines[] = ['Total Aset', $formatRupiah($report['financialReports']['balanceSheet']['assets']['total_assets'] ?? 0)];
        }
        $lines[] = [];
        $lines[] = ['Produk Terlaris'];
        $lines[] = ['No', 'Produk', 'Kategori', 'Jumlah', 'Jumlah Transaksi', 'Omzet'];

        foreach ($report['topProducts'] as $index => $product) {
            $lines[] = [
                $index + 1,
                $product->name,
                $product->category_name,
                $this->formatProductQuantity($product->total_weight, $product->unit_symbol, $product->unit_type),
                $product->transaction_count,
                $formatRupiah($product->total_sales),
            ];
        }

        $lines[] = [];
        $lines[] = ['Performa Kasir'];
        $lines[] = ['No', 'Kasir', 'Toko', 'Jumlah Transaksi', 'Omzet', 'Rata-rata Transaksi'];

        foreach ($report['cashierPerformance'] as $index => $row) {
            $lines[] = [
                $index + 1,
                $row->cashier_name,
                $row->store_name,
                $row->transaction_count,
                $formatRupiah($row->total_sales),
                $formatRupiah($row->average_sales),
            ];
        }

        $lines[] = [];
        $lines[] = ['Tren Harian'];
        $lines[] = ['Tanggal', 'Jumlah Transaksi', 'Omzet'];

        foreach ($report['dailyTrends'] as $trend) {
            $lines[] = [
                Carbon::parse($trend->report_date)->translatedFormat('d/m/Y'),
                $trend->transaction_count,
                $formatRupiah($trend->total_sales),
            ];
        }

        $stream = fopen('php://temp', 'r+');
        foreach ($lines as $line) {
            fputcsv($stream, $line);
        }
        rewind($stream);

        return stream_get_contents($stream) ?: '';
    }

    private function resolveDateRange(Request $request): array
    {
        $validator = Validator::make($request->query(), [
            'preset' => ['nullable', 'string', Rule::in(['today', 'week', '7days', 'month', 'custom'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $validator->after(function ($validator) use ($request): void {
            $dateFrom = $request->query('date_from');
            $dateTo = $request->query('date_to');
            $preset = $request->query('preset');
            $hasDateFrom = is_string($dateFrom) && $dateFrom !== '';
            $hasDateTo = is_string($dateTo) && $dateTo !== '';

            if ($hasDateFrom xor $hasDateTo) {
                $validator->errors()->add('date_to', 'Tanggal mulai dan tanggal sampai harus diisi bersama.');
            }

            if ($preset === 'custom' && (! $hasDateFrom || ! $hasDateTo)) {
                $validator->errors()->add('date_to', 'Rentang tanggal wajib diisi untuk preset custom.');
            }

            if (is_string($dateFrom) && is_string($dateTo) && $dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
                $validator->errors()->add('date_to', 'Tanggal sampai harus sama atau setelah tanggal mulai.');
            }
        });
        $validator->validate();

        $preset = $request->string('preset')->toString();
        $dateFrom = $this->normalizeDate($request->query('date_from'));
        $dateTo = $this->normalizeDate($request->query('date_to'));

        if ($dateFrom !== null || $dateTo !== null) {
            return [$dateFrom, $dateTo, 'custom'];
        }

        if ($preset === 'today') {
            return [Carbon::today()->toDateString(), Carbon::today()->toDateString(), $preset];
        }

        if ($preset === 'week') {
            return [Carbon::today()->startOfWeek()->toDateString(), Carbon::today()->toDateString(), $preset];
        }

        if ($preset === '7days') {
            return [Carbon::today()->subDays(6)->toDateString(), Carbon::today()->toDateString(), $preset];
        }

        if ($preset === 'month') {
            return [Carbon::today()->startOfMonth()->toDateString(), Carbon::today()->endOfMonth()->toDateString(), $preset];
        }

        return [$dateFrom, $dateTo, $preset !== '' && $preset !== 'custom' ? $preset : null];
    }

    private function normalizeDate(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->toDateString();
        } catch (\Throwable $throwable) {
            return null;
        }
    }

    private function resolveCashierId(Request $request, ?User $user, int $outletId): ?int
    {
        if ($user?->role === 'cashier') {
            return $user->id;
        }

        $cashierId = $request->integer('cashier_id');

        if (! $cashierId) {
            return null;
        }

        return User::query()
            ->whereKey($cashierId)
            ->where('role', 'cashier')
            ->where('outlet_id', $outletId)
            ->value('id');
    }

    private function baseTransactionQuery(int $outletId, array $filters): Builder
    {
        return Transaction::query()
            ->where('status', 'completed')
            ->where('outlet_id', $outletId)
            ->when($filters['cashier_id'], fn (Builder $query) => $query->where('user_id', $filters['cashier_id']))
            ->when($filters['date_from'], fn (Builder $query) => $query->whereDate('created_at', '>=', Carbon::parse($filters['date_from'])))
            ->when($filters['date_to'], fn (Builder $query) => $query->whereDate('created_at', '<=', Carbon::parse($filters['date_to'])));
    }

    private function baseItemQuery(int $outletId, array $filters): Builder
    {
        return TransactionItem::query()
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->where('transactions.status', 'completed')
            ->where('transactions.outlet_id', $outletId)
            ->when($filters['cashier_id'], fn (Builder $query) => $query->where('transactions.user_id', $filters['cashier_id']))
            ->when($filters['date_from'], fn (Builder $query) => $query->whereDate('transactions.created_at', '>=', Carbon::parse($filters['date_from'])))
            ->when($filters['date_to'], fn (Builder $query) => $query->whereDate('transactions.created_at', '<=', Carbon::parse($filters['date_to'])));
    }

    private function baseStockPurchaseQuery(int $outletId, array $filters): Builder
    {
        return StockPurchase::query()
            ->where('outlet_id', $outletId)
            ->when($filters['date_from'], fn (Builder $query) => $query->whereDate('purchase_date', '>=', Carbon::parse($filters['date_from'])))
            ->when($filters['date_to'], fn (Builder $query) => $query->whereDate('purchase_date', '<=', Carbon::parse($filters['date_to'])));
    }

    private function baseExpenseQuery(int $outletId, array $filters): Builder
    {
        return Expense::query()
            ->where('outlet_id', $outletId)
            ->when($filters['date_from'], fn (Builder $query) => $query->whereDate('expense_date', '>=', Carbon::parse($filters['date_from'])))
            ->when($filters['date_to'], fn (Builder $query) => $query->whereDate('expense_date', '<=', Carbon::parse($filters['date_to'])));
    }

    private function buildFinancialReports(int $outletId, array $filters, Builder $transactionQuery, Builder $expenseQuery, Builder $itemQuery, Builder $stockPurchaseQuery): array
    {
        $revenueBeforeDiscount = $this->sumMoney($transactionQuery, 'subtotal');
        $discountTotal = $this->sumMoney($transactionQuery, 'discount');
        $netSales = $this->sumMoney($transactionQuery, 'total');
        $hppQuery = (clone $itemQuery)->leftJoin('products', 'transaction_items.product_id', '=', 'products.id');
        $hpp = $this->sumMoney(
            (clone $hppQuery)
                ->whereNotNull('transaction_items.cost_per_unit')
                ->whereNotNull('transaction_items.hpp_amount'),
            'transaction_items.hpp_amount'
        );
        $missingHppProducts = (clone $hppQuery)
            ->where(function ($query): void {
                $query->whereNull('transaction_items.cost_per_unit')
                    ->orWhereNull('transaction_items.hpp_amount');
            })
            ->distinct()
            ->pluck('products.name')
            ->filter()
            ->values();
        $hppComplete = $missingHppProducts->isEmpty();
        $grossProfit = $hppComplete ? $this->subtractMoney($netSales, $hpp) : null;
        $operatingExpenses = $this->sumMoney($expenseQuery, 'amount');
        $netProfit = $grossProfit === null ? null : $this->subtractMoney($grossProfit, $operatingExpenses);

        $cashInCash = $this->sumMoney((clone $transactionQuery)->where('payment_method', 'cash'), 'total');
        $cashInQris = $this->sumMoney((clone $transactionQuery)->where('payment_method', 'qris'), 'total');
        $assetCashOut = $this->sumMoney(
            (clone $this->assetPurchaseQuery($outletId, $filters))->whereIn('payment_method', ['cash', 'qris']),
            'total_cost'
        );
        $cashOutExpenses = $operatingExpenses;
        $stockPurchaseCashOut = $this->sumMoney(
            (clone $stockPurchaseQuery)->whereIn('payment_method', ['cash', 'qris', 'transfer', 'other']),
            'total_cost'
        );

        $balanceSheet = $this->balanceSheetService->build($outletId, $filters['date_to']);

        $profitLoss = $this->profitLossService->build(
            outletId: $outletId,
            dateFrom: $filters['date_from'],
            dateTo: $filters['date_to'],
            historicalFallback: [
                'revenue_before_discount' => $revenueBeforeDiscount,
                'discount_total' => $discountTotal,
                'net_sales' => $netSales,
                'hpp' => $hppComplete ? $hpp : null,
                'gross_profit' => $grossProfit,
                'operating_expenses' => $operatingExpenses,
                'net_profit' => $netProfit,
                'hpp_complete' => $hppComplete,
                'missing_hpp_products' => $missingHppProducts,
            ],
        );

        $expenseByCategory = (clone $expenseQuery)
            ->selectRaw('category, COUNT(*) as expense_count, SUM(amount) as total_amount')
            ->groupBy('category')
            ->orderByDesc('total_amount')
            ->get();

        $cashFlow = $this->cashFlowService->build($outletId, $filters['date_from'], $filters['date_to'], [
            'cash_in_cash' => $cashInCash,
            'cash_in_qris' => $cashInQris,
            'cash_out_expenses' => $cashOutExpenses,
            'cash_out_stock_purchases' => $stockPurchaseCashOut,
            'cash_out_assets' => $assetCashOut,
            'expense_by_category' => $expenseByCategory,
        ]);

        return [
            'profitLoss' => $profitLoss,
            'cashFlow' => $cashFlow,
            'balanceSheet' => $balanceSheet,
        ];
    }

    private function buildRestrictedFinancialReports(): array
    {
        return [
            'profitLoss' => null,
            'cashFlow' => null,
            'balanceSheet' => [
                'available' => false,
                'accounting_complete' => false,
                'assets' => [],
                'liabilities' => [],
                'equity' => [],
                'total_liabilities_equity' => null,
                'balanced' => false,
                'missing' => [],
                'note' => 'Laporan keuangan sensitif hanya tersedia untuk owner.',
            ],
        ];
    }

    private function assetPurchaseQuery(int $outletId, array $filters): Builder
    {
        return Asset::query()
            ->forOutlet($outletId)
            ->when($filters['date_from'], fn (Builder $query) => $query->whereDate('purchase_date', '>=', Carbon::parse($filters['date_from'])))
            ->when($filters['date_to'], fn (Builder $query) => $query->whereDate('purchase_date', '<=', Carbon::parse($filters['date_to'])));
    }

    private function topProductsQuery(int $outletId, array $filters): Builder
    {
        return Product::query()
            ->join('transaction_items', 'products.id', '=', 'transaction_items.product_id')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->join('units', 'products.unit_id', '=', 'units.id')
            ->select([
                'products.id',
                'products.name',
                'categories.name as category_name',
                'units.symbol as unit_symbol',
                'units.type as unit_type',
            ])
            ->selectRaw('SUM(transaction_items.quantity) as total_weight')
            ->selectRaw('COUNT(DISTINCT transaction_items.transaction_id) as transaction_count')
            ->selectRaw('SUM(transaction_items.subtotal) as total_sales')
            ->where('transactions.status', 'completed')
            ->where('transactions.outlet_id', $outletId)
            ->when($filters['cashier_id'], fn (Builder $query) => $query->where('transactions.user_id', $filters['cashier_id']))
            ->when($filters['date_from'], fn (Builder $query) => $query->whereDate('transactions.created_at', '>=', Carbon::parse($filters['date_from'])))
            ->when($filters['date_to'], fn (Builder $query) => $query->whereDate('transactions.created_at', '<=', Carbon::parse($filters['date_to'])))
            ->groupBy('products.id', 'products.name', 'categories.name', 'units.symbol', 'units.type')
            ->orderByDesc('total_sales')
            ->orderByDesc('total_weight');
    }

    private function formatProductQuantity(mixed $quantity, ?string $unitSymbol, ?string $unitType): string
    {
        $symbol = $unitSymbol ?: 'unit';

        if ($unitType === 'weight') {
            $kg = number_format((float) $quantity, 3, ',', '.');
            $grams = number_format((float) $quantity * 1000, 0, ',', '.');

            return $kg.' '.$symbol.' ('.$grams.' g)';
        }

        return number_format((float) $quantity, 0, ',', '.').' '.$symbol;
    }

    private function sumMoney(Builder $query, string $column): string
    {
        return $this->formatMoney($this->parseMoney((clone $query)->sum($column)));
    }

    private function sumQuantity(Builder $query, string $column): string
    {
        return DecimalMath::format($this->parseQuantity((clone $query)->sum($column)), 3);
    }

    private function averageMoney(Builder $query, string $column): string
    {
        $count = (int) (clone $query)->count();
        if ($count === 0) {
            return '0.00';
        }

        $total = $this->parseMoney((clone $query)->sum($column));

        return $this->formatMoney(intdiv($total + intdiv($count, 2), $count));
    }

    private function subtractMoney(string $left, string $right): string
    {
        return $this->formatMoney($this->parseMoney($left) - $this->parseMoney($right));
    }

    private function parseMoney(mixed $value): int
    {
        return DecimalMath::parse($value === null || $value === '' ? '0.00' : (string) $value, 2);
    }

    private function parseQuantity(mixed $value): int
    {
        return DecimalMath::parse($value === null || $value === '' ? '0.000' : (string) $value, 3);
    }

    private function formatMoney(int $value): string
    {
        return DecimalMath::format($value, 2);
    }

    private function cashierPerformanceQuery(int $outletId, array $filters): Builder
    {
        return Transaction::query()
            ->join('users', 'transactions.user_id', '=', 'users.id')
            ->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->select([
                'users.id as cashier_id',
                'users.name as cashier_name',
                'outlets.name as store_name',
            ])
            ->selectRaw('COUNT(*) as transaction_count')
            ->selectRaw('SUM(transactions.total) as total_sales')
            ->selectRaw('AVG(transactions.total) as average_sales')
            ->where('transactions.status', 'completed')
            ->where('transactions.outlet_id', $outletId)
            ->when($filters['cashier_id'], fn (Builder $query) => $query->where('transactions.user_id', $filters['cashier_id']))
            ->when($filters['date_from'], fn (Builder $query) => $query->whereDate('transactions.created_at', '>=', Carbon::parse($filters['date_from'])))
            ->when($filters['date_to'], fn (Builder $query) => $query->whereDate('transactions.created_at', '<=', Carbon::parse($filters['date_to'])))
            ->groupBy('users.id', 'users.name', 'outlets.name')
            ->orderByDesc('total_sales')
            ->orderBy('users.name');
    }

    private function dailyTrendQuery(int $outletId, array $filters): Builder
    {
        return Transaction::query()
            ->selectRaw('DATE(created_at) as report_date')
            ->selectRaw('COUNT(*) as transaction_count')
            ->selectRaw('SUM(total) as total_sales')
            ->where('status', 'completed')
            ->where('outlet_id', $outletId)
            ->when($filters['cashier_id'], fn (Builder $query) => $query->where('user_id', $filters['cashier_id']))
            ->when($filters['date_from'], fn (Builder $query) => $query->whereDate('created_at', '>=', Carbon::parse($filters['date_from'])))
            ->when($filters['date_to'], fn (Builder $query) => $query->whereDate('created_at', '<=', Carbon::parse($filters['date_to'])))
            ->groupByRaw('DATE(created_at)')
            ->orderBy('report_date');
    }

    private function formatPeriodLabel(?string $dateFrom, ?string $dateTo): string
    {
        if ($dateFrom && $dateTo) {
            return Carbon::parse($dateFrom)->translatedFormat('d/m/Y').' - '.Carbon::parse($dateTo)->translatedFormat('d/m/Y');
        }

        if ($dateFrom) {
            return 'Mulai '.Carbon::parse($dateFrom)->translatedFormat('d/m/Y');
        }

        if ($dateTo) {
            return 'Sampai '.Carbon::parse($dateTo)->translatedFormat('d/m/Y');
        }

        return 'Semua periode';
    }

    private function selectedCashierName(?User $user, array $filters): ?string
    {
        if ($user?->role === 'cashier') {
            return $user?->name;
        }

        if (! $filters['cashier_id']) {
            return null;
        }

        return User::query()->whereKey($filters['cashier_id'])->value('name');
    }
}
