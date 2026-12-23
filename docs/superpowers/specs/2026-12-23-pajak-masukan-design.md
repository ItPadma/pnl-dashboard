# Desain: menu Pajak Masukan (daftar pembelian)

Disetujui 2026-12-23. Pencocokan dengan CoreTax dikerjakan terpisah, setelah ada satu file export Pajak Masukan asli dari CoreTax.

## Tujuan

Tim pajak bisa melihat semua pembelian beserta faktur pajaknya, tahu barang mana yang fakturnya belum datang, dan menemukan nomor faktur yang salah ketik.

## Sumber data (Padma_Live, hanya dibaca)

PO (`BOS_PUR_FPo_s`) -> penerimaan (`BOS_PUR_FPoReceipt_s`, `_sItem`) -> invoice supplier (`BOS_AP_FApInvoice`, `Item`). Nomor faktur ada di invoice (`szFakturPajakId`), bukan di PO. `szDesc` pada invoice adalah nomor invoice supplier.

- Hanya dokumen `bApplied = 1` dan `bVoid = 0`, tanpa workplace 777 (Pacharelleshop).
- Harga di Bosnet sudah termasuk PPN; `decDPP` dan `decTax` dipakai apa adanya.
- PT diambil dari produk, atau dari kode supplier jika tidak ada produk (`999-PTW-NES`: PTW = PAD).

## Tab

| Kunci | Isi | Tanggal acuan periode |
|---|---|---|
| `faktur_ppn` | Invoice barang, produk PPN, nomor faktur wajar | tanggal faktur |
| `non_ppn` | Invoice barang, produk NON-PPN | tanggal faktur |
| `retur_nota` | Nota kredit (CNO), nota debit (DNO), dan baris invoice dengan qty negatif | tanggal faktur |
| `belum_faktur` | Penerimaan yang belum punya invoice; tidak termasuk SAMPLE dan KLAIM karena tidak pernah difakturkan | tanggal terima |
| `perlu_dicek` | Seperti `faktur_ppn`, tetapi nomornya tidak standar, tahun di nomor berbeda dari tahun tanggal faktur, atau dipakai lebih dari satu invoice barang | tanggal faktur |

Nomor faktur standar: 17 digit CoreTax (`KK SS YY` + 11 digit) atau 16 digit e-Faktur lama (`KKS.CCC-YY.########`). Tanda baca diabaikan.

Kategori dihitung sekali saat data ditarik dan disimpan di kolom `kategori`, supaya aturannya tidak tersebar seperti di Pajak Keluaran.

## Tarik data

- Terjadwal tiap hari 05:30 untuk tiga bulan terakhir, dan manual lewat tombol (butuh hak READ_WRITE, maksimal 6 bulan sekali tarik).
- Data ditarik per 10 hari, satu job antrean per potongan, karena pekerja antrean memutus job yang lebih lama dari 60-90 detik. Baris baru disimpan dulu tanpa `tgl_acuan` (belum tampil), lalu ditukar dengan baris lama dalam satu transaksi singkat, supaya halaman tidak menunggu dan tidak pernah menampilkan data setengah jadi. Invoice di luar rentang yang dibuat atau diubah dalam rentang ikut ditarik, karena 1,6% faktur dicatat lebih dari 90 hari kemudian.

## Pendekatan

1. **Salin ke tabel PNL (dipilih).** Tabel ini juga dipakai untuk middleware FAS, dan halaman tidak bergantung pada Bosnet. Data setua tarikan terakhir.
2. Baca Padma_Live langsung. Selalu baru, tetapi tabel PNL tetap kosong dan setiap filter membebani ERP.
3. Stored procedure seperti Pajak Keluaran. Hanya jalan jika kedua database satu server, sedangkan nilai bawaan konfigurasi menunjuk server berbeda.

## Di luar cakupan

Pencocokan CoreTax, halaman Non-Reguler, centang/pindah tipe seperti Pajak Keluaran, perubahan pada Padma_Live.
