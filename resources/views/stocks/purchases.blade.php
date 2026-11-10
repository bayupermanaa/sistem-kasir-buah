<x-app-layout>
    <x-slot name="header">
        @include('layouts.partials.page-header', ['title' => 'Riwayat Pembelian Stok', 'subtitle' => 'Pembelian yang sudah terkait stok atau pembukuan tidak dapat diubah langsung.', 'icon' => 'bi-cart-check'])
    </x-slot>
    <div class="card ui-table-card">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Tanggal</th><th>Produk</th><th class="text-end">Jumlah</th><th class="text-end">Harga beli</th><th class="text-end">Total</th><th class="text-end">Aksi</th></tr></thead>
                <tbody>
                    @forelse ($purchases as $purchase)
                        <tr>
                            <td>{{ $purchase->purchase_date?->format('d/m/Y') }}</td>
                            <td><div class="fw-semibold">{{ $purchase->product?->name }}</div><div class="text-muted small">{{ $purchase->payment_method ?: 'Tidak dicatat' }}</div></td>
                            <td class="text-end">{{ number_format((float) $purchase->quantity, 3, ',', '.') }} {{ $purchase->product?->unit?->symbol ?? 'unit' }}</td>
                            <td class="text-end">Rp {{ number_format((float) $purchase->unit_cost, 0, ',', '.') }}</td>
                            <td class="text-end">Rp {{ number_format((float) $purchase->total_cost, 0, ',', '.') }}</td>
                            <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="{{ route('stocks.purchases.edit', $purchase) }}"><i class="bi bi-pencil-square me-1"></i>Edit</a><form method="POST" action="{{ route('stocks.purchases.destroy', $purchase) }}" class="d-inline delete-form">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash me-1"></i>Hapus</button></form></td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><div class="ui-empty-state py-5">Belum ada riwayat pembelian stok.</div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-body border-top">{{ $purchases->links() }}</div>
    </div>
</x-app-layout>
