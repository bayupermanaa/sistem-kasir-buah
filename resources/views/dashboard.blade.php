@php
    $formatRupiah = fn ($value): string => 'Rp '.number_format((float) $value, 0, ',', '.');
    $maxTrendSales = (float) ($salesTrend->max('total_sales') ?? 0);
    $trendScale = $maxTrendSales > 0 ? $maxTrendSales : 1;
    $topProductsMaxSales = (float) ($topProducts->max('total_sales') ?? 0);
    $topProductsScale = $topProductsMaxSales > 0 ? $topProductsMaxSales : 1;
    $cashFlowValue = fn ($key): string => $cashFlow && data_get($cashFlow, $key) !== null
        ? $formatRupiah(data_get($cashFlow, $key))
        : 'Belum tersedia';
@endphp

<x-app-layout>
    <x-slot name="header">
        @include('layouts.partials.page-header', [
            'title' => 'Dashboard Pemilik',
            'subtitle' => 'Ringkasan operasional '.($outlet->name ?? 'toko').'.',
            'icon' => 'bi-speedometer2',
        ])
    </x-slot>

    <div class="ui-surface ui-filter-card p-3 mb-4">
        <div class="d-flex flex-column flex-lg-row justify-content-between gap-3 align-items-lg-end">
            <div>
                <div class="fw-semibold">Periode Dashboard</div>
                <div class="text-muted small">{{ $reportPeriod }}</div>
            </div>
            <form method="GET" action="{{ route('dashboard') }}" class="row g-2 align-items-end" data-submit-loading>
                <div class="col-auto"><label class="form-label small mb-1" for="dashboard_preset">Preset</label><select id="dashboard_preset" name="preset" class="form-select form-select-sm"><option value="today" @selected(($filters['preset'] ?? null) === 'today')>Hari ini</option><option value="week" @selected(($filters['preset'] ?? null) === 'week')>Minggu ini</option><option value="month" @selected(($filters['preset'] ?? null) === 'month')>Bulan ini</option><option value="custom" @selected(($filters['preset'] ?? null) === 'custom')>Rentang tanggal</option></select></div>
                <div class="col-auto"><label class="form-label small mb-1" for="dashboard_date_from">Dari</label><input type="date" id="dashboard_date_from" name="date_from" class="form-control form-control-sm" value="{{ $filters['date_from'] }}"></div>
                <div class="col-auto"><label class="form-label small mb-1" for="dashboard_date_to">Sampai</label><input type="date" id="dashboard_date_to" name="date_to" class="form-control form-control-sm" value="{{ $filters['date_to'] }}"></div>
                <div class="col-auto d-flex gap-2"><button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-funnel me-1"></i>Terapkan</button><a class="btn btn-sm btn-outline-secondary" href="{{ route('dashboard') }}">Reset</a></div>
            </form>
        </div>
    </div>

    <script>
        (function () {
            const preset = document.getElementById('dashboard_preset');
            const dateInputs = [document.getElementById('dashboard_date_from'), document.getElementById('dashboard_date_to')];

            dateInputs.forEach(function (input) {
                input?.addEventListener('change', function () {
                    if (preset) preset.value = 'custom';
                });
            });

            preset?.addEventListener('change', function () {
                if (preset.value !== 'custom') {
                    dateInputs.forEach(function (input) { if (input) input.value = ''; });
                }
            });
        }());
    </script>

    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3">
            <div class="card ui-stat-card h-100 border-0">
                <div class="card-body">
                    <div class="ui-kpi-icon mb-3"><i class="bi bi-cash-stack"></i></div>
                    <div class="ui-summary-label">Penjualan Periode</div>
                    <div class="ui-summary-value">{{ $formatRupiah($todaySales) }}</div>
                    <div class="ui-summary-note">Transaksi completed sesuai filter</div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="card ui-stat-card h-100 border-0">
                <div class="card-body">
                    <div class="ui-kpi-icon mb-3"><i class="bi bi-receipt"></i></div>
                    <div class="ui-summary-label">Transaksi Periode</div>
                    <div class="ui-summary-value">{{ number_format($todayTransactionCount, 0, ',', '.') }}</div>
                    <div class="ui-summary-note">Tidak menghitung item ganda</div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="card ui-stat-card h-100 border-0">
                <div class="card-body">
                    <div class="ui-kpi-icon mb-3"><i class="bi bi-exclamation-triangle"></i></div>
                    <div class="ui-summary-label">Stok Perlu Perhatian</div>
                    <div class="ui-summary-value">{{ number_format($lowStockCount, 0, ',', '.') }}</div>
                    <div class="ui-summary-note">Menipis atau habis</div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3"><div class="card ui-stat-card h-100 border-0"><div class="card-body"><div class="ui-summary-label">Saldo Awal Kas &amp; Bank</div><div class="ui-summary-value fs-4">{{ $cashFlowValue('opening_total') }}</div><div class="ui-summary-note">Sebelum periode filter</div></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="card ui-stat-card h-100 border-0"><div class="card-body"><div class="ui-summary-label">Kas &amp; Bank Masuk</div><div class="ui-summary-value fs-4">{{ $cashFlowValue('cash_in_total') }}</div><div class="ui-summary-note">Penjualan tunai dan QRIS</div></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="card ui-stat-card h-100 border-0"><div class="card-body"><div class="ui-summary-label">Kas &amp; Bank Keluar</div><div class="ui-summary-value fs-4">{{ $cashFlowValue('cash_out_total') }}</div><div class="ui-summary-note">Pembelian, beban, aset, refund</div></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="card ui-stat-card h-100 border-0"><div class="card-body"><div class="ui-summary-label">Saldo Akhir Kas &amp; Bank</div><div class="ui-summary-value fs-4">{{ $cashFlowValue('ending_total') }}</div><div class="ui-summary-note">Saldo ledger sampai akhir filter</div></div></div></div>
    </div>

    <div class="row g-4 mb-4">
        <div class="col-xl-8">
            <div class="ui-section-card h-100">
                <div class="card-header p-3 p-lg-4">
                    <div class="ui-section-card-title">Tren Penjualan</div>
                    <p class="ui-section-card-subtitle">Transaksi completed pada {{ $reportPeriod }}.</p>
                </div>
                <div class="card-body p-3 p-lg-4">
                    <div class="row g-3 align-items-end" aria-label="Grafik tren penjualan tujuh hari">
                        @forelse ($salesTrend as $day)
                            <div class="col">
                                <div class="d-flex flex-column align-items-center gap-2 h-100">
                                    <small class="text-muted text-center">{{ number_format((int) $day->transaction_count, 0, ',', '.') }}</small>
                                    <div class="w-100 d-flex align-items-end justify-content-center" style="height: 9rem;">
                                        <div class="bg-primary rounded-top w-75" style="height: {{ $maxTrendSales > 0 ? max(4, ((float) $day->total_sales / $trendScale) * 100) : 0 }}%;" title="{{ $formatRupiah($day->total_sales) }}"></div>
                                    </div>
                                    <small class="text-muted text-center">{{ \Illuminate\Support\Carbon::parse($day->report_date)->translatedFormat('D d/m') }}</small>
                                </div>
                            </div>
                        @empty
                            <div class="col-12"><div class="ui-empty-state">Belum ada data tren pada periode ini.</div></div>
                        @endforelse
                    </div>
                    <div class="text-muted small mt-3">Nilai omzet tertinggi: {{ $formatRupiah($maxTrendSales) }}</div>
                </div>
            </div>
        </div>

        <div class="col-xl-4">
            <div class="ui-section-card h-100">
                <div class="card-header p-3 p-lg-4">
                    <div class="ui-section-card-title">Status Akuntansi</div>
                    <p class="ui-section-card-subtitle">Informasi kesiapan pembukuan.</p>
                </div>
                <div class="card-body p-3 p-lg-4">
                    @if ($accounting['active'])
                        <div class="alert {{ $accounting['hpp_complete'] ? 'alert-success' : 'alert-warning' }} d-flex gap-2" role="status">
                            <i class="bi {{ $accounting['hpp_complete'] ? 'bi-check-circle' : 'bi-exclamation-triangle' }}"></i>
                            <span>{{ $accounting['hpp_complete'] ? 'Accounting aktif dan HPP lengkap.' : 'Accounting aktif, tetapi HPP belum lengkap.' }}</span>
                        </div>
                    @else
                        <div class="alert alert-info d-flex gap-2" role="status">
                            <i class="bi bi-info-circle"></i>
                            <span>Accounting belum aktif.</span>
                        </div>
                    @endif
                    @if (count($accounting['messages']))
                        <ul class="small text-muted mb-0 ps-3">
                            @foreach ($accounting['messages'] as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="ui-section-card mb-4">
        <div class="card-header p-3 p-lg-4">
            <div class="ui-section-card-title">Buah Terlaris</div>
            <p class="ui-section-card-subtitle">Peringkat berdasarkan omzet. Kuantitas tidak dijumlahkan lintas satuan.</p>
        </div>
        <div class="card-body p-3 p-lg-4">
            @forelse ($topProducts as $product)
                @php
                    $barColors = ['#1d4ed8', '#0f766e', '#b45309', '#be123c', '#6d28d9', '#0369a1'];
                    $color = $barColors[$loop->index % count($barColors)];
                    $quantity = $product->unit_type === 'weight'
                        ? number_format((float) $product->total_weight, 3, ',', '.').' '.($product->unit_symbol ?? 'unit').' ('.number_format((float) $product->total_weight * 1000, 0, ',', '.').' g)'
                        : number_format((float) $product->total_weight, 0, ',', '.').' '.($product->unit_symbol ?? 'unit');
                @endphp
                <div class="mb-3">
                    <div class="d-flex justify-content-between gap-3 small mb-1"><span class="fw-semibold"><span class="d-inline-block rounded-circle me-2" style="width:.7rem;height:.7rem;background:{{ $color }}"></span>{{ $product->name }}</span><span class="text-muted text-nowrap">{{ $formatRupiah($product->total_sales) }}</span></div>
                    <div class="progress ui-progress-compact" aria-label="{{ $product->name }} {{ $formatRupiah($product->total_sales) }}"><div class="progress-bar" role="progressbar" style="width: {{ max(4, ((float) $product->total_sales / $topProductsScale) * 100) }}%;background-color:{{ $color }}"></div></div>
                    <div class="text-muted small mt-1">{{ $quantity }} | {{ number_format((int) $product->transaction_count, 0, ',', '.') }} transaksi</div>
                </div>
            @empty
                <div class="ui-empty-state"><i class="bi bi-basket"></i><div class="fw-semibold">Belum ada produk terjual pada periode ini.</div></div>
            @endforelse
        </div>
    </div>

    <div class="row g-4 mb-4">
        <div class="col-xl-7">
            <div class="ui-section-card h-100">
                <div class="card-header d-flex justify-content-between align-items-center gap-2 p-3 p-lg-4">
                    <div>
                        <div class="ui-section-card-title">Transaksi Terbaru</div>
                        <p class="ui-section-card-subtitle">Lima transaksi selesai terakhir.</p>
                    </div>
                    <a href="{{ route('transactions.index') }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-right me-1"></i>Lihat Semua</a>
                </div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr><th>Invoice</th><th>Waktu</th><th>Kasir</th><th>Metode</th><th class="text-end">Total</th></tr></thead>
                        <tbody>
                            @forelse ($recentTransactions as $transaction)
                                <tr>
                                    <td><a href="{{ route('kasir.show', $transaction) }}" class="fw-semibold text-decoration-none">{{ $transaction->invoice_number }}</a></td>
                                    <td class="text-muted small">{{ $transaction->created_at?->translatedFormat('d/m H:i') ?? '-' }}</td>
                                    <td>{{ $transaction->user?->name ?? '-' }}</td>
                                    <td><span class="badge {{ $transaction->payment_method_badge_class }}">{{ $transaction->payment_method_label }}</span></td>
                                    <td class="text-end fw-semibold">{{ $formatRupiah($transaction->total) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5"><div class="ui-empty-state">Belum ada transaksi selesai.</div></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-xl-5">
            <div class="ui-section-card h-100">
                <div class="card-header d-flex justify-content-between align-items-center gap-2 p-3 p-lg-4">
                    <div>
                        <div class="ui-section-card-title">Peringatan Stok</div>
                        <p class="ui-section-card-subtitle">Produk yang perlu diperiksa.</p>
                    </div>
                    <a href="{{ route('products.index') }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-box-seam me-1"></i>Stok</a>
                </div>
                <div class="card-body p-3 p-lg-4">
                    @forelse ($stockWarnings as $stock)
                        <div class="d-flex justify-content-between align-items-center gap-3 py-2 border-bottom">
                            <div><div class="fw-semibold">{{ $stock->product?->name ?? '-' }}</div><small class="text-muted">{{ $stock->product?->code ?? '-' }}</small></div>
                            <span class="badge {{ $stock->statusBadgeClass() }}">{{ $stock->statusLabel() }} · {{ number_format((float) $stock->quantity, 3, ',', '.') }}</span>
                        </div>
                    @empty
                        <div class="ui-empty-state">Semua stok berada dalam kondisi aman.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    <div class="ui-section-card">
        <div class="card-header p-3 p-lg-4"><div class="ui-section-card-title">Akses Cepat</div><p class="ui-section-card-subtitle">Shortcut operasional untuk Owner.</p></div>
        <div class="card-body p-3 p-lg-4">
            <div class="row g-3">
                @foreach ([
                    ['route' => 'kasir', 'label' => 'Kasir', 'icon' => 'bi-cash-coin'],
                    ['route' => 'products.index', 'label' => 'Barang & Stok', 'icon' => 'bi-box-seam'],
                    ['route' => 'stocks.purchase.create', 'label' => 'Pembelian Stok', 'icon' => 'bi-cart-plus'],
                    ['route' => 'stocks.purchases.index', 'label' => 'Riwayat Pembelian', 'icon' => 'bi-clock-history'],
                    ['route' => 'stock.opnames.index', 'label' => 'Stock Opname', 'icon' => 'bi-clipboard-check'],
                    ['route' => 'transactions.index', 'label' => 'Riwayat Transaksi', 'icon' => 'bi-receipt-cutoff'],
                    ['route' => 'reports.index', 'label' => 'Laporan', 'icon' => 'bi-bar-chart-line'],
                ] as $action)
                    @if ($action['route'] === 'stocks.purchase.create')
                        <div class="col-6 col-md-4"><a href="{{ route('products.index') }}" class="btn btn-outline-primary w-100"><i class="bi {{ $action['icon'] }} me-1"></i>{{ $action['label'] }}</a></div>
                    @else
                        <div class="col-6 col-md-4"><a href="{{ route($action['route']) }}" class="btn btn-outline-primary w-100"><i class="bi {{ $action['icon'] }} me-1"></i>{{ $action['label'] }}</a></div>
                    @endif
                @endforeach
            </div>
        </div>
    </div>
</x-app-layout>
