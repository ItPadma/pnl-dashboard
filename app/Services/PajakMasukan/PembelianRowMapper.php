<?php

namespace App\Services\PajakMasukan;

use App\Models\PajakMasukanDetail;

/**
 * Turns raw Bosnet rows into rows for pajak_masukan_detail, including the tab
 * (kategori) they belong to.
 */
class PembelianRowMapper
{
    /** Bosnet prices include PPN; the effective rate is 11% (12% x 11/12). */
    private const TARIF_PPN = 0.11;

    /** PT code inside a supplier id (999-PTW-NES) => code in master_companies. */
    private const PT_SUPPLIER = [
        'ATA' => 'ATA', 'ATP' => 'ATP', 'CAP' => 'CAP', 'PTW' => 'PAD', 'UMI' => 'UMI', 'URL' => 'URL',
    ];

    /**
     * @param  array<string, string>  $brandPerSupplier  Supplier id without depo prefix => brand
     */
    public function __construct(private readonly array $brandPerSupplier) {}

    /**
     * Supplier id without the depo prefix: 999-PTW-NES => PTW-NES.
     */
    public static function kodeSupplier(?string $supplierId): string
    {
        return (string) preg_replace('/^\d{3}-/', '', trim((string) $supplierId));
    }

    /**
     * Map one line of an AP invoice (goods invoice, credit note or debit note).
     *
     * @return array<string, mixed>
     */
    public function invoice(object $raw): array
    {
        $row = $this->barisUmum($raw);
        $faktur = NomorFaktur::parse($raw->no_faktur);
        $tglFaktur = $this->tanggal($raw->tgl_faktur) ?? $this->tanggal($raw->tgl_invoice);

        $row['no_ap_invoice'] = $raw->no_ap_invoice;
        $row['no_invoice'] = $this->teks($raw->no_invoice);
        $row['tgl_invoice'] = $this->tanggal($raw->tgl_invoice);
        $row['no_fp'] = $this->teks($faktur->nomor);
        $row['kode_jenis_fp'] = $faktur->kodeTransaksi;
        $row['fp_normal_pengganti'] = $faktur->status;
        $row['tgl_faktur_pajak'] = $tglFaktur;

        if ($raw->jenis_dokumen !== PajakMasukanDetail::JENIS_BARANG || (float) $raw->qty < 0) {
            $row['kategori'] = PajakMasukanDetail::RETUR_NOTA;
        } elseif ($row['tipe_ppn'] === 'NON-PPN') {
            $row['kategori'] = PajakMasukanDetail::NON_PPN;
        } else {
            $row['catatan_cek'] = $this->alasanCek($faktur, (string) $tglFaktur);
            $row['kategori'] = $row['catatan_cek'] === null
                ? PajakMasukanDetail::FAKTUR_PPN
                : PajakMasukanDetail::PERLU_DICEK;
        }

        return $row;
    }

    /**
     * Map one line of a goods receipt that has no AP invoice yet.
     *
     * @return array<string, mixed>
     */
    public function penerimaan(object $raw): array
    {
        $row = $this->barisUmum($raw);
        $row['kategori'] = PajakMasukanDetail::BELUM_FAKTUR;
        $row['catatan_cek'] = (float) $raw->qty < 0 ? 'Retur, belum ada nota' : null;

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function barisUmum(object $raw): array
    {
        $qty = (float) $raw->qty;
        $qtyPcs = (float) $raw->qty_pcs;
        $dpp = (float) $raw->dpp;
        $ppn = (float) $raw->ppn;
        $pembagi = $ppn == 0.0 ? 1 : 1 + self::TARIF_PPN;
        $diskon = (float) $raw->diskon / $pembagi;
        $kodeSupplier = self::kodeSupplier($raw->supplier_id);

        return [
            'jenis_dokumen' => $raw->jenis_dokumen,
            'no_item' => (int) $raw->no_item,
            'no_ap_invoice' => null,
            'no_invoice' => null,
            'tgl_invoice' => null,
            'no_fp' => null,
            'kode_jenis_fp' => null,
            'fp_normal_pengganti' => null,
            'tgl_faktur_pajak' => null,
            'kategori' => null,
            'faktur_ganda' => false,
            'catatan_cek' => null,
            'no_porec' => $this->teks($raw->no_porec),
            'tgl_terima' => $this->tanggal($raw->tgl_terima),
            'no_surat_jalan' => $this->teks($raw->no_surat_jalan),
            'no_po' => $this->teks($raw->no_po),
            'tgl_po' => $this->tanggal($raw->tgl_po),
            'kode_produk' => $this->teks($raw->kode_produk),
            'nama_produk' => $this->teks($raw->nama_produk),
            'satuan' => $this->teks(strtoupper((string) $raw->satuan)),
            'qty_pcs' => (int) round($qtyPcs),
            'hargasatuan_sblm_ppn' => $qtyPcs == 0.0 ? 0.0 : round((float) $raw->harga * $qty / $qtyPcs / $pembagi, 2),
            // Bosnet leaves the DPP of an untaxed note at 0, so use its amount instead
            'hargatotal_sblm_ppn' => round($dpp == 0.0 ? (float) $raw->jumlah / $pembagi : $dpp + $diskon, 2),
            'disc' => round($diskon, 2),
            'dpp' => round($dpp, 2),
            'dpp_lain' => $ppn == 0.0 ? null : round($dpp * 11 / 12, 2),
            'ppn' => round($ppn, 2),
            'tipe_ppn' => $this->teks($raw->tipe_ppn) ?? ($ppn == 0.0 ? 'NON-PPN' : 'PPN'),
            'type_jual' => (int) $raw->cash === 1 ? 'CASH' : 'CREDIT',
            'company' => $this->teks($raw->company_produk)
                ?? self::PT_SUPPLIER[strtoupper(strtok($kodeSupplier.'-', '-') ?: '')] ?? null,
            'brand' => $this->teks($raw->brand_produk) ?? $this->brandPerSupplier[$kodeSupplier] ?? null,
            'depo' => $this->teks($raw->depo),
            'supplier_id' => $this->teks($raw->supplier_id),
            'nama_supplier_sistem' => $this->teks($raw->nama_supplier),
            'npwp_supplier' => $this->npwp($raw->npwp),
            'alamat_sistem' => $this->teks(implode(', ', array_filter(
                array_map($this->teks(...), [$raw->alamat_1, $raw->alamat_2, $raw->distrik, $raw->kota]),
            ))),
            'no_telepon' => $this->teks($raw->telepon),
        ];
    }

    private function alasanCek(NomorFaktur $faktur, string $tglFaktur): ?string
    {
        if (! $faktur->valid) {
            return $faktur->nomor === '' ? 'Nomor faktur kosong' : 'Nomor faktur tidak standar';
        }

        $tahun = (int) substr($tglFaktur, 0, 4);

        return $faktur->tahun === $tahun
            ? null
            : "Tahun di nomor faktur ({$faktur->tahun}) berbeda dari tanggal faktur ({$tahun})";
    }

    private function teks(mixed $nilai): ?string
    {
        $teks = trim((string) preg_replace('/\s+/u', ' ', (string) $nilai));

        return $teks === '' ? null : $teks;
    }

    private function tanggal(mixed $nilai): ?string
    {
        return $nilai === null || $nilai === '' ? null : substr((string) $nilai, 0, 10);
    }

    private function npwp(?string $nilai): ?string
    {
        $digit = (string) preg_replace('/\D/', '', (string) $nilai);

        return trim($digit, '0') === '' ? null : str_pad($digit, 16, '0', STR_PAD_LEFT);
    }
}
