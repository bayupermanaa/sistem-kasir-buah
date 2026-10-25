<x-app-layout>
    <x-slot name="header">
        @include('layouts.partials.page-header', [
            'title' => 'Koreksi Stock Opname',
            'subtitle' => 'Koreksi hanya dapat dibuat sekali untuk setiap item opname dan tidak mengubah histori lama.',
            'icon' => 'bi-pencil-square',
        ])
    </x-slot>

    @php($formatQuantity = fn ($value) => number_format((float) $value, 3, ',', '.'))

    <form method="POST" action="{{ route('stock.opnames.corrections.store', $stockOpname) }}" data-submit-loading>
        @csrf
        <input type="hidden" name="correction_date" value="{{ now()->toDateString() }}">
        <input type="hidden" name="idempotency_key" value="{{ (string) Str::uuid() }}">

        @if ($errors->any())
            <div class="alert alert-danger">Periksa kembali data koreksi yang diisi.</div>
        @endif

        <div class="card ui-surface border-0 shadow-sm mb-3">
            <div class="card-body">
                <div class="fw-semibold mb-3">Alasan koreksi wajib diisi</div>
                <textarea name="reason" class="form-control @error('reason') is-invalid @enderror" rows="3" required>{{ old('reason') }}</textarea>
                @error('reason') <div class="invalid-feedback">{{ $message }}</div> @enderror
                <textarea name="notes" class="form-control mt-3" rows="2" placeholder="Catatan tambahan (opsional)">{{ old('notes') }}</textarea>
            </div>
        </div>

        <div class="card ui-table-card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Produk</th><th>Fisik Awal</th><th>Stok Setelah Opname</th><th>Fisik Koreksi</th><th>Selisih</th><th>Estimasi Nilai</th><th>Catatan</th></tr></thead>
                    <tbody>
                    @php($availableItems = $stockOpname->items->filter(fn ($item) => $item->corrections->isEmpty()))
                    @forelse ($availableItems as $index => $item)
                            <tr>
                                <td>
                                    <input type="hidden" name="items[{{ $index }}][stock_opname_item_id]" value="{{ $item->id }}">
                                    <div class="fw-semibold">{{ $item->product?->name ?? '-' }}</div>
                                    <div class="text-muted small">{{ $item->product?->code ?? '-' }}</div>
                                </td>
                                <td>{{ $formatQuantity($item->physical_quantity) }}</td>
                                <td>{{ $formatQuantity($item->quantity_after_snapshot) }}</td>
                                <td><input type="number" step="0.001" min="0" name="items[{{ $index }}][corrected_physical_quantity]" value="{{ old("items.$index.corrected_physical_quantity", $item->physical_quantity) }}" class="form-control correction-quantity" data-original="{{ $item->physical_quantity }}" data-cost="{{ $item->average_cost_before_snapshot ?? $item->average_cost_after_snapshot ?? '' }}" required></td>
                                <td><span class="correction-difference text-muted">{{ $formatQuantity(0) }}</span></td>
                                <td><span class="correction-value text-muted">-</span></td>
                                <td><input type="text" name="items[{{ $index }}][notes]" value="{{ old("items.$index.notes") }}" class="form-control" maxlength="255"></td>
                            </tr>
                    @empty
                        <tr><td colspan="7"><div class="ui-empty-state ui-empty-state-panel my-2"><i class="bi bi-check2-circle"></i><div class="fw-semibold">Semua item sudah dikoreksi</div><div class="text-muted small">Tidak ada item lain yang dapat dikoreksi dari sesi ini.</div></div></td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card-body border-top d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle"></i> Simpan Koreksi</button>
                <a href="{{ route('stock.opnames.show', $stockOpname) }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Kembali</a>
            </div>
        </div>
    </form>

    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const quantityFormatter = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 3, maximumFractionDigits: 3 });
                const moneyFormatter = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 2, maximumFractionDigits: 2 });
                document.querySelectorAll('.correction-quantity').forEach(function (input) {
                    const update = function () {
                        const original = Number(input.dataset.original || 0);
                        const corrected = Number(input.value || 0);
                        const cost = Number(input.dataset.cost || 0);
                        const difference = corrected - original;
                        const row = input.closest('tr');
                        const differenceElement = row.querySelector('.correction-difference');
                        const valueElement = row.querySelector('.correction-value');
                        differenceElement.textContent = (difference > 0 ? '+' : '') + quantityFormatter.format(difference);
                        differenceElement.className = 'correction-difference ' + (difference > 0 ? 'text-success' : difference < 0 ? 'text-danger' : 'text-muted');
                        valueElement.textContent = cost > 0 ? moneyFormatter.format(difference * cost) : 'Biaya belum tersedia';
                        valueElement.className = 'correction-value ' + (cost > 0 ? (difference > 0 ? 'text-success' : difference < 0 ? 'text-danger' : 'text-muted') : 'text-warning');
                    };
                    input.addEventListener('input', update);
                    update();
                });
            });
        </script>
    @endpush
</x-app-layout>
