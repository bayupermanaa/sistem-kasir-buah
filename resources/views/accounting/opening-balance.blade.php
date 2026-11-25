<x-app-layout>
    <x-slot name="header">
        @include('layouts.partials.page-header', [
            'title' => 'Saldo Awal Akuntansi',
            'subtitle' => 'Catat posisi pembukaan setelah tanggal cutover yang disetujui.',
            'icon' => 'bi-journal-check',
        ])
    </x-slot>

    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-4">
        <a href="{{ route('pengaturan') }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Kembali ke Pengaturan
        </a>
        <span class="badge text-bg-primary"><i class="bi bi-shop me-1"></i>{{ $outlet->name }}</span>
    </div>

    @if ($openingEntry)
        @php
            $formatOpeningRupiah = fn ($value) => 'Rp '.number_format((float) $value, 2, ',', '.');
            $openingBalances = $openingSummary['balances'];
        @endphp
        <div class="alert alert-success border-0 shadow-sm">
            <i class="bi bi-check-circle me-2"></i>
            Saldo awal sudah diposting pada {{ $openingEntry->journal_date?->translatedFormat('d/m/Y') }} dan tidak dapat diedit langsung.
            Koreksi harus menggunakan mekanisme jurnal koreksi yang aman.
        </div>

        <div class="card ui-table-card border-0 shadow-sm">
            <div class="card-header bg-white d-flex justify-content-between align-items-center gap-2 flex-wrap">
                <div>
                    <h2 class="h5 mb-1 text-primary"><i class="bi bi-journal-check me-2"></i>Ringkasan Saldo Awal</h2>
                    <div class="small text-muted">Sumber nominal: jurnal opening balance outlet aktif.</div>
                </div>
                <span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>Status Diposting</span>
            </div>
            <div class="card-body p-4">
                <div class="row g-3 mb-4">
                    <div class="col-12 col-md-6"><div class="ui-surface p-3 h-100"><div class="small text-muted">Tanggal cutover</div><div class="fs-5 fw-bold">{{ $openingSummary['cutover_date']?->translatedFormat('d/m/Y') }}</div></div></div>
                    <div class="col-12 col-md-6"><div class="ui-surface p-3 h-100"><div class="small text-muted">Status jurnal</div><div class="fs-5 fw-bold text-success">{{ $openingSummary['balanced'] ? 'Seimbang' : 'Perlu diperiksa' }}</div></div></div>
                </div>
                <div class="row g-3">
                    @foreach ([
                        'cash' => ['label' => 'Kas Tunai', 'icon' => 'bi-cash-stack'],
                        'bank' => ['label' => 'Bank/QRIS', 'icon' => 'bi-bank'],
                        'inventory' => ['label' => 'Persediaan', 'icon' => 'bi-box-seam'],
                        'fixed_asset' => ['label' => 'Aset Tetap', 'icon' => 'bi-building'],
                        'payable' => ['label' => 'Utang Supplier', 'icon' => 'bi-credit-card'],
                        'capital' => ['label' => 'Modal Pemilik', 'icon' => 'bi-person-badge'],
                    ] as $key => $item)
                        <div class="col-12 col-sm-6 col-xl-4">
                            <div class="ui-surface p-3 h-100 d-flex align-items-center gap-3">
                                <i class="bi {{ $item['icon'] }} fs-3 text-primary"></i>
                                <div><div class="small text-muted">{{ $item['label'] }}</div><div class="fs-5 fw-bold">{{ $formatOpeningRupiah($openingBalances[$key]) }}</div></div>
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="row g-3 mt-2">
                    <div class="col-12 col-md-4"><div class="border rounded p-3"><div class="small text-muted">Total Debit</div><div class="fw-bold">{{ $formatOpeningRupiah($openingSummary['debit_total']) }}</div></div></div>
                    <div class="col-12 col-md-4"><div class="border rounded p-3"><div class="small text-muted">Total Kredit</div><div class="fw-bold">{{ $formatOpeningRupiah($openingSummary['credit_total']) }}</div></div></div>
                    <div class="col-12 col-md-4"><div class="border rounded p-3"><div class="small text-muted">Status Keseimbangan Jurnal</div><div class="fw-bold text-success">{{ $openingSummary['balanced'] ? 'Seimbang' : 'Tidak seimbang' }}</div></div></div>
                </div>
            </div>
        </div>
    @else
        <div class="alert alert-info border-0 shadow-sm">
            <i class="bi bi-info-circle me-2"></i>
            Isi hanya saldo aktual pada tanggal mulai pembukuan. Sistem tidak membuat saldo historis atau angka dummy.
        </div>

        <form method="POST" action="{{ route('accounting.opening-balance.store') }}" data-submit-loading>
            @csrf
            <div class="card ui-table-card border-0 shadow-sm">
                <div class="card-body p-4">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="cutover_date" class="form-label fw-semibold">Tanggal mulai pembukuan</label>
                            <input type="date" id="cutover_date" name="cutover_date" value="{{ old('cutover_date', $cutoverDate?->toDateString()) }}" class="form-control @error('cutover_date') is-invalid @enderror" required>
                            @error('cutover_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <hr class="my-4">
                    <h2 class="h5 mb-3 text-primary">Aset Awal</h2>
                    <div class="row g-3">
                        @foreach ([
                            'cash_balance' => 'Kas tunai awal',
                            'bank_balance' => 'Bank/QRIS awal',
                            'inventory_balance' => 'Nilai persediaan awal',
                            'fixed_asset_balance' => 'Nilai aset tetap awal',
                        ] as $field => $label)
                            <div class="col-md-6">
                                <label for="{{ $field }}" class="form-label">{{ $label }}</label>
                                <div class="input-group">
                                    <span class="input-group-text">Rp</span>
                                    <input type="number" min="0" step="0.01" id="{{ $field }}" name="{{ $field }}" value="{{ old($field, '0.00') }}" class="form-control balance-input @error($field) is-invalid @enderror">
                                </div>
                                @error($field)<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                            </div>
                        @endforeach
                    </div>

                    <h2 class="h5 mb-3 mt-4 text-primary">Kewajiban dan Ekuitas</h2>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="liabilities_balance" class="form-label">Total utang awal</label>
                            <div class="input-group">
                                <span class="input-group-text">Rp</span>
                                <input type="number" min="0" step="0.01" id="liabilities_balance" name="liabilities_balance" value="{{ old('liabilities_balance', '0.00') }}" class="form-control balance-input @error('liabilities_balance') is-invalid @enderror">
                            </div>
                            @error('liabilities_balance')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="capital_balance" class="form-label">Modal pemilik awal</label>
                            <div class="input-group">
                                <span class="input-group-text">Rp</span>
                                <input type="number" min="0" step="0.01" id="capital_balance" name="capital_balance" value="{{ old('capital_balance', '0.00') }}" class="form-control balance-input @error('capital_balance') is-invalid @enderror">
                            </div>
                            @error('capital_balance')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    @error('balances')<div class="alert alert-danger mt-4 mb-0">{{ $message }}</div>@enderror

                    <div class="row g-3 mt-2">
                        <div class="col-md-4"><div class="ui-surface p-3"><div class="small text-muted">Total Debit</div><div class="fs-4 fw-bold text-primary" id="openingDebit">Rp 0</div></div></div>
                        <div class="col-md-4"><div class="ui-surface p-3"><div class="small text-muted">Total Kredit</div><div class="fs-4 fw-bold text-primary" id="openingCredit">Rp 0</div></div></div>
                        <div class="col-md-4"><div class="ui-surface p-3"><div class="small text-muted">Selisih</div><div class="fs-4 fw-bold" id="openingDifference">Rp 0</div></div></div>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-4">
                        <a href="{{ route('pengaturan') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Batal</a>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-journal-check me-1"></i>Posting Saldo Awal</button>
                    </div>
                </div>
            </div>
        </form>
    @endif

    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const inputs = Array.from(document.querySelectorAll('.balance-input'));
                const format = value => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 2 }).format(value);
                const update = () => {
                    const values = Object.fromEntries(inputs.map(input => [input.name, Number(input.value || 0)]));
                    const debit = (values.cash_balance || 0) + (values.bank_balance || 0) + (values.inventory_balance || 0) + (values.fixed_asset_balance || 0);
                    const credit = (values.liabilities_balance || 0) + (values.capital_balance || 0);
                    const difference = debit - credit;
                    document.getElementById('openingDebit').textContent = format(debit);
                    document.getElementById('openingCredit').textContent = format(credit);
                    document.getElementById('openingDifference').textContent = format(difference);
                    document.getElementById('openingDifference').className = `fs-4 fw-bold ${difference === 0 ? 'text-success' : 'text-danger'}`;
                };
                inputs.forEach(input => input.addEventListener('input', update));
                update();
            });
        </script>
    @endpush
</x-app-layout>
