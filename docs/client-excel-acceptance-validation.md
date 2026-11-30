# Client Excel Dataset Acceptance Validation

Tanggal validasi: 30 November 2026

## Sumber dan lingkungan

- Workbook: `Data_Dummy_Transaksi_Teras_Buah_Fatimah_3_Bulan-v3.xlsx`
- SHA-256 workbook: `a5c6eaaf4d7832077d1e21cf7f8bb0ee18e4416e91ab38026cc8366a6736b3dd`
- Database validasi: `sistem_kasir_buah_import_testing`
- Preview: `http://127.0.0.1:8003`
- Dataset adalah simulasi untuk pemeriksaan dan demonstrasi.

## Rekonsiliasi penjualan

Seluruh 2.506 invoice dan 5.208 detail tersedia di database. SKU, kuantitas, harga satuan, dan subtotal detail cocok. Tidak ada invoice hilang, invoice tambahan, atau detail orphan.

Total header Excel adalah Rp185.109.700, sedangkan total posting adalah Rp185.103.750; selisih Rp5.950 bukan hasil pembulatan atau konversi satuan importer.

Rinciannya:

- 2.286 invoice: header sama dengan subtotal detail.
- 102 invoice: header Rp50/Rp100 lebih rendah dari subtotal detail dan dipetakan sebagai diskon valid.
- 115 invoice: header Rp50 lebih tinggi dari subtotal detail.
- 2 invoice: header Rp100 lebih tinggi dari subtotal detail.
- 1 invoice yang sebelumnya belum terklasifikasi adalah `TRX-20260915-1237`, dengan header Rp100 lebih rendah dari subtotal detail; sehingga kelompok negatif berjumlah 103 dan klasifikasi lengkap berjumlah 2.506 invoice.

Untuk header yang lebih tinggi dari detail, sistem menolak diskon negatif dan menggunakan subtotal detail sebagai total transaksi. Tidak dibuat jurnal penyesuaian.

## Rekonsiliasi operasional

- Pembelian sumber: 87 transaksi, Rp102.270.000.
- Pembelian tambahan aktual: 1.042 transaksi, Rp31.695.800.
- Total pembelian: Rp133.965.800.
- Produksi sumber: 27 batch.
- Produksi tambahan aktual: 1.209 batch.
- Total batch produksi: 1.236.
- Pengeluaran: 18 transaksi, Rp32.700.000.
- Duplicate purchase/production/invoice key: 0.
- Stok negatif dan valuasi negatif: 0.

## Laporan keuangan

| Periode | Transaksi | Detail | Omzet | HPP | Beban | Laba bersih |
|---|---:|---:|---:|---:|---:|---:|
| Agustus 2026 | 842 | 1.781 | Rp64.669.550 | Rp44.759.100 | Rp10.900.000 | Rp9.010.450 |
| September 2026 | 817 | 1.697 | Rp59.002.550 | Rp40.530.960 | Rp10.900.000 | Rp7.571.590 |
| Oktober 2026 | 847 | 1.730 | Rp61.431.650 | Rp42.103.600 | Rp10.900.000 | Rp8.428.050 |
| Total | 2.506 | 5.208 | Rp185.103.750 | Rp127.393.660 | Rp32.700.000 | Rp25.010.090 |

Saldo akhir total periode:

- Kas: Rp47.325.850.
- Bank/QRIS: Rp31.112.100.
- Persediaan: Rp24.797.140.
- Total aset: Rp103.235.090.
- Ekuitas: Rp103.235.090.
- Ledger persediaan dan valuation balance sama sampai dua desimal.
- Jurnal tidak seimbang: 0.

## Idempotency dan HPP

Rerun importer ditolak karena saldo pembukaan sudah diposting. Ini adalah kebijakan `reject-on-rerun`, bukan no-op. Perbandingan sebelum/sesudah menunjukkan tidak ada perubahan jumlah record atau nominal.

HPP produksi mencakup biaya bahan buah yang tersedia dan dihitung melalui MWA. Bahan tambahan yang tidak memiliki kuantitas/harga valid tidak dipaksakan menjadi master bahan atau biaya produksi.

## Browser UAT

HTTP smoke test berhasil untuk Owner dan Cashier pada dashboard, kategori, satuan, produk/stok, riwayat stok, pembelian, resep/produksi, riwayat transaksi, pengeluaran, kasir, laporan penjualan, laba rugi, neraca, dan arus kas. Filter periode 1 Agustus–31 Oktober 2026 menampilkan nominal yang tervalidasi.

Browser visual automation tidak tersedia pada sesi ini. Preview disiapkan untuk UAT manual pada `http://127.0.0.1:8003` menggunakan akun fixture yang tersedia.

Database utama, workbook sumber, akun, dan desain website tidak diubah selama validasi.
