<x-app-layout>
    <div class="container-fluid py-4">
        <div class="ui-page-header d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
                <div class="text-uppercase small text-primary fw-semibold">Akuntansi</div>
                <h1 class="h3 mb-1">Tutup Periode Akuntansi</h1>
                <p class="text-body-secondary mb-0">Periksa kesiapan pembukuan sebelum periode dikunci.</p>
            </div>
            <a href="{{ route('pengaturan') }}" class="btn btn-outline-primary">
                <i class="bi bi-arrow-left me-1"></i>Kembali ke Pengaturan
            </a>
        </div>

        @if (session('success'))
            <div class="alert alert-success"><i class="bi bi-check-circle me-2"></i>{{ session('success') }}</div>
        @endif

        <div class="row g-4">
            <div class="col-12 col-xl-5">
                <div class="card ui-surface h-100">
                    <div class="card-body">
                        <h2 class="h5 mb-3">Status Periode</h2>
                        <dl class="row mb-4">
                            <dt class="col-sm-6">Outlet aktif</dt>
                            <dd class="col-sm-6">{{ $outlet->name }}</dd>
                            <dt class="col-sm-6">Cutover</dt>
                            <dd class="col-sm-6">{{ $setting?->cutover_date?->format('d-m-Y') ?? 'Belum ditetapkan' }}</dd>
                            <dt class="col-sm-6">Ditutup sampai</dt>
                            <dd class="col-sm-6">{{ $setting?->closed_through_date?->format('d-m-Y') ?? 'Belum ada' }}</dd>
                        </dl>

                        <form method="GET" action="{{ route('accounting.period-closing.index') }}" class="row g-3">
                            <div class="col-12">
                                <label for="closed_through_date" class="form-label">Tanggal yang diperiksa</label>
                                <input type="date" id="closed_through_date" name="closed_through_date" class="form-control" value="{{ $selectedDate }}" max="{{ now()->toDateString() }}">
                            </div>
                            <div class="col-12 d-flex justify-content-end">
                                <button class="btn btn-outline-primary"><i class="bi bi-search me-1"></i>Periksa Kesiapan</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-12 col-xl-7">
                <div class="card ui-surface h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                            <div>
                                <h2 class="h5 mb-1">Kesiapan Closing</h2>
                                <p class="text-body-secondary small mb-0">Tanggal pemeriksaan: {{ \Illuminate\Support\Carbon::parse($selectedDate)->format('d-m-Y') }}</p>
                            </div>
                            @if ($readiness['ready'])
                                <span class="badge text-bg-success">Siap</span>
                            @else
                                <span class="badge text-bg-warning">Belum siap</span>
                            @endif
                        </div>

                        @if (! empty($readiness['errors']))
                            <div class="alert alert-warning">
                                <div class="fw-semibold mb-1">Pemeriksaan belum terpenuhi:</div>
                                <ul class="mb-0 ps-3">
                                    @foreach ($readiness['errors'] as $messages)
                                        @foreach ((array) $messages as $message)
                                            <li>{{ $message }}</li>
                                        @endforeach
                                    @endforeach
                                </ul>
                            </div>
                        @else
                            <div class="alert alert-success">Seluruh pemeriksaan pembukuan untuk tanggal ini terpenuhi.</div>
                        @endif

                        @if ($readiness['metadata'])
                            <div class="row g-3 small mb-4">
                                <div class="col-6"><span class="text-body-secondary d-block">Jurnal diperiksa</span><strong>{{ $readiness['metadata']['journal_count'] }}</strong></div>
                                <div class="col-6"><span class="text-body-secondary d-block">Saldo stok diperiksa</span><strong>{{ $readiness['metadata']['stock_balance_count'] }}</strong></div>
                                <div class="col-6"><span class="text-body-secondary d-block">Transaksi pending</span><strong>{{ $readiness['metadata']['pending_transaction_count'] }}</strong></div>
                                <div class="col-6"><span class="text-body-secondary d-block">Snapshot HPP</span><strong>Lengkap</strong></div>
                            </div>
                        @endif

                        @if (! config('accounting.period_closing_enabled', false))
                            <div class="alert alert-info mb-0"><i class="bi bi-info-circle me-2"></i>Aksi Tutup Periode belum diaktifkan. Tidak ada perubahan tanggal periode atau audit trail yang dapat dibuat.</div>
                            <button type="button" class="btn btn-primary mt-3" disabled title="Aksi belum diaktifkan">
                                <i class="bi bi-lock me-1"></i>Tutup Periode (Belum Aktif)
                            </button>
                        @elseif ($readiness['ready'])
                            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#closePeriodModal"><i class="bi bi-lock me-1"></i>Tutup Periode</button>
                            <div class="modal fade" id="closePeriodModal" tabindex="-1" aria-hidden="true">
                                <div class="modal-dialog"><div class="modal-content">
                                    <div class="modal-header"><h2 class="modal-title fs-5">Konfirmasi Tutup Periode</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
                                    <div class="modal-body">Periode sampai {{ \Illuminate\Support\Carbon::parse($selectedDate)->format('d-m-Y') }} akan dikunci dan tidak dapat dibuka kembali melalui UI.</div>
                                    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button><form method="POST" action="{{ route('accounting.period-closing.close') }}">@csrf<input type="hidden" name="closed_through_date" value="{{ $selectedDate }}"><button class="btn btn-primary">Konfirmasi Tutup</button></form></div>
                                </div></div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-12">
                <div class="card ui-surface">
                    <div class="card-body">
                        <h2 class="h5 mb-3">Riwayat Penutupan</h2>
                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead><tr><th>Tanggal Ditutup</th><th>Sebelumnya</th><th>Oleh</th><th>Waktu</th><th>Ringkasan</th></tr></thead>
                                <tbody>
                                    @forelse ($closures as $closure)
                                        <tr><td>{{ $closure->closed_through_date->format('d-m-Y') }}</td><td>{{ $closure->previous_closed_through_date?->format('d-m-Y') ?? 'Belum ada' }}</td><td>{{ $closure->closer?->name ?? 'Tidak diketahui' }}</td><td>{{ $closure->closed_at?->format('d-m-Y H:i') }}</td><td>{{ data_get($closure->metadata, 'journal_count', 0) }} jurnal / {{ data_get($closure->metadata, 'stock_balance_count', 0) }} saldo stok</td></tr>
                                    @empty
                                        <tr><td colspan="5" class="text-center text-body-secondary py-4">Belum ada riwayat penutupan periode.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        @if ($closures->hasPages())<div class="mt-3">{{ $closures->links() }}</div>@endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
