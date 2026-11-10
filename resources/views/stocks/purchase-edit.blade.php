<x-app-layout>
    <x-slot name="header">@include('layouts.partials.page-header', ['title' => 'Edit Pembelian Stok', 'subtitle' => 'Hanya pembelian legacy tanpa keterkaitan valuasi atau pembukuan yang dapat diedit.', 'icon' => 'bi-pencil-square'])</x-slot>
    <div class="row justify-content-center"><div class="col-12 col-xl-8"><div class="ui-surface ui-section-card p-3 p-lg-4">
        <div class="alert alert-warning">Jika pembelian sudah memiliki valuasi, jurnal, utang, atau pembayaran, penyimpanan akan ditolak agar histori tidak berubah diam-diam. Riwayat stok koreksi akan tetap dicatat.</div>
        <form method="POST" action="{{ route('stocks.purchases.update', $purchase) }}" data-submit-loading>@csrf @method('PUT')
            <div class="row g-3">
                <div class="col-12"><label class="form-label">Produk</label><input class="form-control" value="{{ $purchase->product?->name }}" disabled></div>
                <div class="col-md-6"><label class="form-label" for="quantity">Jumlah ({{ $purchase->product?->unit?->name ?? 'unit' }})</label><input type="number" step="0.001" min="0.001" name="quantity" id="quantity" class="form-control @error('quantity') is-invalid @enderror" value="{{ old('quantity', $purchase->quantity) }}" required>@error('quantity')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                <div class="col-md-6"><label class="form-label" for="unit_cost">Harga beli per {{ $purchase->product?->unit?->symbol ?? 'unit' }}</label><input type="text" inputmode="numeric" name="unit_cost" id="unit_cost" class="form-control rupiah-input @error('unit_cost') is-invalid @enderror" value="{{ old('unit_cost', $purchase->unit_cost) }}" required>@error('unit_cost')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                <div class="col-md-6"><label class="form-label" for="selling_price">Harga jual baru (opsional)</label><input type="text" inputmode="numeric" name="selling_price" id="selling_price" class="form-control rupiah-input @error('selling_price') is-invalid @enderror" value="{{ old('selling_price') }}" placeholder="Kosongkan untuk mempertahankan harga saat ini">@error('selling_price')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                <div class="col-md-6"><label class="form-label" for="purchase_date">Tanggal pembelian</label><input type="date" name="purchase_date" id="purchase_date" class="form-control" value="{{ old('purchase_date', $purchase->purchase_date?->format('Y-m-d')) }}" required></div>
                <div class="col-md-6"><label class="form-label" for="payment_method">Metode pembayaran</label><select name="payment_method" id="payment_method" class="form-select"><option value="">Tidak dicatat</option><option value="cash" @selected(old('payment_method', $purchase->payment_method) === 'cash')>Tunai</option><option value="qris" @selected(old('payment_method', $purchase->payment_method) === 'qris')>QRIS</option><option value="transfer" @selected(old('payment_method', $purchase->payment_method) === 'transfer')>Transfer</option></select></div>
                <div class="col-12"><label class="form-label" for="notes">Catatan</label><textarea name="notes" id="notes" class="form-control" rows="3">{{ old('notes', $purchase->notes) }}</textarea></div>
            </div>
            @error('purchase')<div class="alert alert-danger mt-3 mb-0">{{ $message }}</div>@enderror
            <div class="d-flex justify-content-end gap-2 mt-4"><a href="{{ route('stocks.purchases.index') }}" class="btn btn-outline-secondary">Kembali</a><button class="btn btn-primary" type="submit">Simpan Perubahan</button></div>
        </form>
    </div></div></div>
</x-app-layout>
