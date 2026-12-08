<?php

namespace App\Http\Controllers;

use App\Models\AccountingSetting;
use App\Models\JournalEntry;
use App\Models\OutletProductStock;
use App\Models\Transaction;
use App\Services\ProfitLossService;
use App\Services\SalesReportService;
use App\Services\SingleOutletService;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly SingleOutletService $singleOutletService,
        private readonly ProfitLossService $profitLossService,
        private readonly SalesReportService $salesReportService,
    ) {
    }

    public function index(Request $request)
    {
        $outlet = $this->singleOutletService->getDefaultOutlet();
        $today = Carbon::today();
        $outletId = (int) $outlet->id;

        if (! $request->query('preset') && ! $request->query('date_from') && ! $request->query('date_to')) {
            $request->query->set('preset', 'today');
        }
        $report = $this->salesReportService->build($request, $request->user());

        $stockWarnings = OutletProductStock::query()
            ->with('product:id,name,code')
            ->where('outlet_id', $outletId)
            ->whereHas('product', fn ($query) => $query->where('is_active', true))
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->where('minimum_stock', '>', 0)
                        ->whereColumn('quantity', '<=', 'minimum_stock');
                })->orWhere('quantity', '<=', 0);
            })
            ->orderBy('quantity')
            ->limit(5)
            ->get();

        $accounting = $this->accountingStatus($outletId, $report['filters']['date_to'] ? Carbon::parse($report['filters']['date_to']) : $today);
        $cashFlow = $report['financialReports']['cashFlow'] ?? null;

        return view('dashboard', [
            'outlet' => $outlet,
            'todaySales' => (float) $report['summary']['total_sales'],
            'todayTransactionCount' => (int) $report['summary']['total_transactions'],
            'lowStockCount' => OutletProductStock::query()
                ->where('outlet_id', $outletId)
                ->whereHas('product', fn ($query) => $query->where('is_active', true))
                ->where(function ($query): void {
                    $query->where(function ($query): void {
                        $query->where('minimum_stock', '>', 0)
                            ->whereColumn('quantity', '<=', 'minimum_stock');
                    })->orWhere('quantity', '<=', 0);
                })
                ->count(),
            'salesTrend' => $report['dailyTrends'],
            'topProducts' => $report['topProducts'],
            'filters' => $report['filters'],
            'reportPeriod' => $report['reportPeriod'],
            'cashFlow' => $cashFlow,
            'recentTransactions' => Transaction::query()
                ->with('user:id,name')
                ->where('outlet_id', $outletId)
                ->where('status', 'completed')
                ->latest('created_at')
                ->limit(5)
                ->get(['id', 'invoice_number', 'user_id', 'total', 'payment_method', 'created_at']),
            'stockWarnings' => $stockWarnings,
            'accounting' => $accounting,
        ]);
    }

    private function accountingStatus(int $outletId, Carbon $today): array
    {
        $cutoverDate = AccountingSetting::query()
            ->where('outlet_id', $outletId)
            ->value('cutover_date');
        $hasOpeningBalance = JournalEntry::query()
            ->where('outlet_id', $outletId)
            ->where('journal_type', 'opening_balance')
            ->exists();

        if (! $cutoverDate || ! $hasOpeningBalance) {
            return [
                'active' => false,
                'hpp_complete' => null,
                'messages' => [
                    'Saldo awal belum diposting atau tanggal cutover belum ditetapkan.',
                    'Laporan keuangan belum dianggap final.',
                ],
            ];
        }

        $profitLoss = $this->profitLossService->build(
            $outletId,
            Carbon::parse($cutoverDate)->toDateString(),
            $today->toDateString(),
        );

        return [
            'active' => true,
            'hpp_complete' => (bool) ($profitLoss['hpp_complete'] ?? false),
            'messages' => ($profitLoss['hpp_complete'] ?? false)
                ? []
                : ['HPP belum lengkap untuk seluruh transaksi setelah cutover.'],
        ];
    }
}
