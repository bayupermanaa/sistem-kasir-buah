<x-app-layout>
    <div class="container-fluid py-3">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div><h1 class="h4 mb-1">Resep Produksi</h1><p class="text-muted mb-0">Kelola resep buah potong, jus, dan produk jadi.</p></div>
            <a href="{{ route('production.recipes.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Tambah Resep</a>
        </div>
        @include('layouts.partials.alerts')
        <div class="card shadow-sm"><div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Resep</th><th>Produk Jadi</th><th>Output Standar</th><th>Bahan</th><th class="text-end">Aksi</th></tr></thead>
            <tbody>
            @forelse($recipes as $recipe)
                <tr>
                    <td><strong>{{ $recipe->name }}</strong><br><span class="badge {{ $recipe->is_active ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $recipe->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                    <td>{{ $recipe->finishedProduct->name }} ({{ $recipe->finishedProduct->unit->name ?? '-' }})</td>
                    <td>{{ number_format((float) $recipe->standard_output_quantity, 3, ',', '.') }}</td>
                    <td>@foreach($recipe->items as $item)<div>{{ $item->ingredientProduct->name }}: {{ number_format((float) $item->quantity_per_batch, 3, ',', '.') }} {{ $item->ingredientProduct->unit->symbol ?? '' }}</div>@endforeach</td>
                    <td class="text-end"><div class="d-inline-flex flex-wrap gap-2 justify-content-end">
                        <a class="btn btn-sm btn-outline-primary" href="{{ route('production.recipes.edit', $recipe) }}"><i class="bi bi-pencil-square me-1"></i>Edit</a>
                        <a class="btn btn-sm btn-primary" href="{{ route('production.batches.create', $recipe) }}"><i class="bi bi-box-seam me-1"></i>Produksi</a>
                        <form method="POST" action="{{ route('production.recipes.destroy', $recipe) }}" onsubmit="return confirm('Hapus resep ini? Resep yang sudah digunakan produksi tidak dapat dihapus.');" class="d-inline">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash me-1"></i>Hapus</button></form>
                    </div></td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-4">Belum ada resep produksi.</td></tr>
            @endforelse
            </tbody>
        </table></div><div class="card-footer">{{ $recipes->links() }}</div></div>
    </div>
</x-app-layout>
