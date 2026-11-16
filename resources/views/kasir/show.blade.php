<x-app-layout>
    <x-slot name="header">
        @include('layouts.partials.page-header', [
            'title' => 'Transaksi Selesai',
            'subtitle' => 'Ringkasan transaksi tunai yang baru disimpan.',
            'icon' => 'bi-receipt-cutoff',
        ])
    </x-slot>

    @php
        $formatRupiah = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');
    @endphp

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card ui-table-card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between gap-3 mb-4">
                        <div>
                            <div class="text-muted small">Invoice</div>
                            <div class="fw-bold fs-4">{{ $transaction->invoice_number }}</div>
                        </div>
                        <div>
                            <div class="text-muted small">Tanggal</div>
                            <div class="fw-semibold">{{ $transaction->created_at->format('d/m/Y H:i') }}</div>
                        </div>
                        <div>
                            <div class="text-muted small">Kasir</div>
                            <div class="fw-semibold">{{ $transaction->user?->name }}</div>
                        </div>
                        <div>
                            <div class="text-muted small">Toko</div>
                            <div class="fw-semibold">{{ $transaction->outlet?->name }}</div>
                        </div>
                    </div>

                    @if ($transaction->status === 'cancelled' && $transaction->voidRecord)
                        <div class="alert alert-danger">
                            <div class="fw-semibold"><i class="bi bi-x-circle me-1"></i>Transaksi dibatalkan</div>
                            <div class="small">Alasan: {{ $transaction->voidRecord->reason }}</div>
                            <div class="small text-muted">Oleh {{ $transaction->voidRecord->user?->name ?? '-' }} pada {{ $transaction->voidRecord->voided_at?->format('d/m/Y H:i') ?? '-' }}</div>
                        </div>
                    @endif

                    @if ($transaction->status === 'cancelled' && $transaction->refund)
                        <div class="alert {{ $transaction->refund->status === \App\Models\TransactionRefund::STATUS_COMPLETED ? 'alert-success' : 'alert-warning' }} small">
                            <div class="fw-semibold">
                                <i class="bi {{ $transaction->refund->status === \App\Models\TransactionRefund::STATUS_COMPLETED ? 'bi-check-circle' : 'bi-hourglass-split' }} me-1"></i>
                                Refund {{ $transaction->refund->status === \App\Models\TransactionRefund::STATUS_COMPLETED ? 'selesai' : 'menunggu konfirmasi' }}
                            </div>
                            <div>Metode: {{ strtoupper($transaction->refund->method) }} · Nominal: {{ $formatRupiah($transaction->refund->amount) }}</div>
                            @if ($transaction->refund->status === \App\Models\TransactionRefund::STATUS_COMPLETED)
                                <div class="text-muted">Dikonfirmasi oleh {{ $transaction->refund->confirmer?->name ?? '-' }} pada {{ $transaction->refund->confirmed_at?->format('d/m/Y H:i') ?? '-' }}</div>
                            @endif
                        </div>
                    @endif

                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                                <tr>
                                    <th>Produk</th>
                                    <th class="text-end">Jumlah</th>
                                    <th class="text-end">Harga</th>
                                    <th class="text-end">Subtotal</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($transaction->items as $item)
                                    <tr>
                                        <td>
                                            <div class="fw-semibold">{{ $item->product?->name }}</div>
                                            <div class="text-muted small">{{ $item->product?->category?->name }} · {{ $item->product?->unit?->name }}</div>
                                        </td>
                                        <td class="text-end">
                                            @if (($item->unit_type_snapshot ?? $item->product?->unit?->type ?? 'weight') === 'weight')
                                                {{ number_format((float) $item->quantity, 3, ',', '.') }} {{ $item->unit_symbol_snapshot ?? $item->product?->unit?->symbol ?? 'unit' }} ({{ number_format((float) ($item->weight_grams ?? ((float) $item->quantity * 1000)), 0, ',', '.') }} g)
                                            @else
                                                {{ number_format((float) $item->quantity, 0, ',', '.') }} {{ $item->unit_symbol_snapshot ?? $item->product?->unit?->symbol ?? 'unit' }}
                                            @endif
                                        </td>
                                        <td class="text-end">{{ $formatRupiah($item->price_per_unit) }}/{{ $item->unit_symbol_snapshot ?? $item->product?->unit?->symbol ?? 'unit' }}</td>
                                        <td class="text-end fw-semibold">{{ $formatRupiah($item->subtotal) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card ui-stat-card border-0 shadow-sm">
                <div class="card-body">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Subtotal</span>
                        <span class="fw-semibold">{{ $formatRupiah($transaction->subtotal) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Diskon</span>
                        <span class="fw-semibold">{{ $formatRupiah($transaction->discount) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Total</span>
                        <span class="fw-bold fs-5">{{ $formatRupiah($transaction->total) }}</span>
                    </div>
                    <hr class="ui-soft-divider">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">{{ $transaction->payment_method === 'qris' ? 'Dibayar QRIS' : 'Uang diterima' }}</span>
                        <span class="fw-semibold">{{ $formatRupiah($transaction->payment_method === 'qris' ? $transaction->total : ($transaction->cash_received ?? 0)) }}</span>
                    </div>
                    <div class="d-flex justify-content-between">
                        <span class="text-muted">Kembalian</span>
                        <span class="fw-semibold text-success">{{ $formatRupiah($transaction->change_amount ?? 0) }}</span>
                    </div>
                </div>
                <div class="card-footer bg-white border-0 pt-0">
                    <div class="d-grid gap-2 d-sm-flex">
                        <a href="{{ route('kasir.print', [$transaction, 'autoprint' => 1]) }}" target="_blank" class="btn btn-dark flex-grow-1">
                            <i class="bi bi-printer me-1"></i>Cetak Struk
                        </a>
                        <a href="{{ route('kasir') }}" class="btn btn-primary flex-grow-1">
                            <i class="bi bi-arrow-left me-1"></i>Kembali ke Kasir
                        </a>
                    </div>
                    @if (auth()->user()?->role === 'owner' && $transaction->status === 'completed')
                        <button type="button" class="btn btn-outline-danger w-100 mt-2" data-bs-toggle="modal" data-bs-target="#voidTransactionModal">
                            <i class="bi bi-x-circle me-1"></i>Batalkan Transaksi
                        </button>
                    @endif
                    @if (auth()->user()?->role === 'owner' && $transaction->status === 'cancelled' && $transaction->refund?->status === 'pending')
                        <div class="alert alert-warning mt-3 mb-0 small">Void bukan bukti refund. Konfirmasi refund hanya setelah uang tunai benar-benar dikembalikan atau QRIS memiliki bukti dari penyedia.</div>
                        <form method="POST" action="{{ route('transactions.refunds.complete', $transaction) }}" class="mt-2" data-submit-loading>
                            @csrf
                            <div class="row g-2">
                                <div class="col-sm-4">
                                    <label class="form-label small fw-semibold" for="refund_method">Metode refund</label>
                                    <select class="form-select form-select-sm" id="refund_method" name="method" required>
                                        <option value="cash" @selected($transaction->refund->method === 'cash')>Tunai</option>
                                        <option value="qris" @selected($transaction->refund->method === 'qris')>QRIS</option>
                                    </select>
                                </div>
                                <div class="col-sm-8">
                                    <label class="form-label small fw-semibold" for="external_reference">Referensi bukti refund</label>
                                    <input class="form-control form-control-sm" id="external_reference" name="external_reference" placeholder="Wajib untuk QRIS">
                                </div>
                            </div>
                            <button class="btn btn-sm btn-outline-success w-100 mt-2" type="submit"><i class="bi bi-check-circle me-1"></i>Konfirmasi Refund Selesai</button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>

@if (auth()->user()?->role === 'owner' && $transaction->status === 'completed')
    <div class="modal fade" id="voidTransactionModal" tabindex="-1" aria-labelledby="voidTransactionModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="{{ route('transactions.void', $transaction) }}" data-submit-loading>
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="modal-header">
                        <h5 class="modal-title" id="voidTransactionModalLabel">Batalkan Transaksi?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-muted">Transaksi dan item asli tetap disimpan sebagai audit trail. Stok akan dikembalikan satu kali.</p>
                        <label class="form-label fw-semibold" for="void_reason">Alasan pembatalan</label>
                        <textarea class="form-control" id="void_reason" name="reason" rows="3" required maxlength="1000"></textarea>
                        @error('reason')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-danger"><i class="bi bi-x-circle me-1"></i>Ya, Batalkan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endif
