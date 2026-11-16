<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Struk {{ $transaction->invoice_number }}</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        @page {
            /* Default thermal profile. The printer dialog may override this
             * to 58 mm when a 58 mm roll is selected. */
            size: 80mm auto;
            margin: 0;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        html,
        body {
            min-width: 0;
        }

        body {
            background: #f8f9fa;
            color: #000;
            font-size: 12px;
        }

        .receipt-shell {
            max-width: 80mm;
            width: min(100%, 80mm);
            margin: 1rem auto;
            background: #fff;
            padding: 6px;
            border: 1px solid #dee2e6;
        }

        .receipt-title {
            font-size: 16px;
            font-weight: 700;
            text-align: center;
        }

        .receipt-subtitle,
        .receipt-meta,
        .receipt-footer {
            text-align: center;
            font-size: 11px;
        }

        .receipt-divider {
            border-top: 1px dashed #000;
            margin: 5px 0;
        }

        .receipt-table {
            width: 100%;
            font-size: 11px;
        }

        .receipt-table td,
        .receipt-table th {
            padding: 1px 0;
            vertical-align: top;
        }

        .receipt-actions {
            width: min(100%, 80mm);
            margin: 0 auto 1rem;
            display: flex;
            gap: .5rem;
        }

        @media print {
            html {
                width: 80mm;
            }

            body {
                background: #fff;
                margin: 0;
                width: 80mm;
                max-width: 80mm;
                min-width: 0;
                font-family: Arial, sans-serif;
                font-size: 11px;
            }

            .receipt-actions {
                display: none !important;
            }

            .receipt-shell {
                border: 0;
                margin: 0;
                width: 80mm;
                max-width: 80mm;
                padding: 3mm;
                overflow-wrap: anywhere;
            }

            .receipt-title {
                font-size: 15px;
            }

            .receipt-subtitle,
            .receipt-meta,
            .receipt-footer,
            .receipt-table {
                font-size: 10px;
            }

            .receipt-table {
                table-layout: fixed;
            }

            .receipt-table td {
                word-break: break-word;
            }

            .receipt-divider {
                margin: 3px 0;
            }
        }

        /* When the print engine exposes the selected 58 mm page as its
         * viewport, keep the same compact layout without clipping content. */
        @media print and (max-width: 58mm) {
            @page {
                size: 58mm auto;
            }

            html,
            body,
            .receipt-shell {
                width: 58mm;
                max-width: 58mm;
            }

            .receipt-shell {
                padding: 2mm;
            }

            .receipt-title {
                font-size: 13px;
            }

            .receipt-subtitle,
            .receipt-meta,
            .receipt-footer,
            .receipt-table {
                font-size: 9px;
            }
        }
    </style>
</head>
<body>
    @php
        $formatRupiah = fn ($value) => 'Rp '.number_format((float) $value, 0, ',', '.');
    @endphp

    <div class="receipt-actions pt-3">
        <button type="button" class="btn btn-dark btn-sm flex-grow-1" id="print-receipt-button">
            <i class="bi bi-printer me-1"></i>Cetak
        </button>
        <a href="{{ route('kasir.show', $transaction) }}" class="btn btn-outline-secondary btn-sm flex-grow-1">
            <i class="bi bi-arrow-left me-1"></i>Kembali
        </a>
    </div>

    <div class="receipt-shell">
        <div class="receipt-title">Sistem Kasir</div>
        <div class="receipt-subtitle">Toko Buah Teras Fatimah</div>
        <div class="receipt-meta mt-1">
            Toko: {{ $transaction->outlet?->name }}<br>
            Invoice: {{ $transaction->invoice_number }}<br>
            {{ $transaction->created_at->format('d/m/Y H:i') }}<br>
            Kasir: {{ $transaction->user?->name }}
        </div>

        <div class="receipt-divider"></div>

        <table class="receipt-table">
            <tbody>
                @foreach ($transaction->items as $item)
                    <tr>
                        <td colspan="2">
                            <div class="fw-semibold">{{ $item->product?->name }}</div>
                            <div>
                                @if (($item->unit_type_snapshot ?? $item->product?->unit?->type ?? 'weight') === 'weight')
                                    {{ number_format((float) $item->quantity, 3, ',', '.') }} {{ $item->unit_symbol_snapshot ?? $item->product?->unit?->symbol ?? 'unit' }} ({{ number_format((float) ($item->weight_grams ?? ((float) $item->quantity * 1000)), 0, ',', '.') }} g)
                                @else
                                    {{ number_format((float) $item->quantity, 0, ',', '.') }} {{ $item->unit_symbol_snapshot ?? $item->product?->unit?->symbol ?? 'unit' }}
                                @endif
                            </div>
                            <div>{{ $formatRupiah($item->price_per_unit) }}/{{ $item->unit_symbol_snapshot ?? $item->product?->unit?->symbol ?? 'unit' }}</div>
                        </td>
                    </tr>
                    <tr>
                        <td>Subtotal</td>
                        <td class="text-end">{{ $formatRupiah($item->subtotal) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="receipt-divider"></div>

        <table class="receipt-table">
            <tr>
                <td>Subtotal</td>
                <td class="text-end">{{ $formatRupiah($transaction->subtotal) }}</td>
            </tr>
            <tr>
                <td>Diskon</td>
                <td class="text-end">{{ $formatRupiah($transaction->discount) }}</td>
            </tr>
            <tr>
                <td class="fw-semibold">Total</td>
                <td class="text-end fw-semibold">{{ $formatRupiah($transaction->total) }}</td>
            </tr>
            <tr>
                <td>{{ $transaction->payment_method === 'qris' ? 'Dibayar QRIS' : 'Uang diterima' }}</td>
                <td class="text-end">{{ $formatRupiah($transaction->payment_method === 'qris' ? $transaction->total : ($transaction->cash_received ?? 0)) }}</td>
            </tr>
            <tr>
                <td>Kembalian</td>
                <td class="text-end">{{ $formatRupiah($transaction->change_amount ?? 0) }}</td>
            </tr>
        </table>

        <div class="receipt-divider"></div>
        <div class="receipt-footer">
            Terima kasih atas kunjungan Anda
        </div>
    </div>

    <script>
        (() => {
            const printButton = document.getElementById('print-receipt-button');
            const printReceipt = () => window.print();

            printButton?.addEventListener('click', printReceipt);

            // Only links explicitly opened from a "Cetak" action request the
            // browser preview. Direct visits remain preview-only until clicked.
            if (new URLSearchParams(window.location.search).get('autoprint') === '1') {
                window.addEventListener('load', () => window.setTimeout(printReceipt, 100));
            }
        })();
    </script>
</body>
</html>
