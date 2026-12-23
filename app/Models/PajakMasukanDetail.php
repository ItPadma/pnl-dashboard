<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One product line of a purchase, copied from Bosnet by PajakMasukanSyncService.
 * Rows are replaced on every sync, so nothing entered by a user may be stored here.
 */
class PajakMasukanDetail extends Model
{
    public const FAKTUR_PPN = 'faktur_ppn';

    public const NON_PPN = 'non_ppn';

    public const RETUR_NOTA = 'retur_nota';

    public const BELUM_FAKTUR = 'belum_faktur';

    public const PERLU_DICEK = 'perlu_dicek';

    /** Tabs on the page, in display order. */
    public const KATEGORI = [
        self::FAKTUR_PPN => 'Faktur PPN',
        self::NON_PPN => 'Non-PPN',
        self::RETUR_NOTA => 'Retur & Nota',
        self::BELUM_FAKTUR => 'Belum Ada Faktur',
        self::PERLU_DICEK => 'Perlu Dicek',
    ];

    /** Columns on the page and in the export, in display order. */
    public const KOLOM = [
        'no_invoice' => 'NO INVOICE',
        'no_fp' => 'NO FAKTUR PAJAK',
        'tgl_faktur_pajak' => 'TGL FAKTUR PAJAK',
        'keterangan' => 'KETERANGAN',
        'nama_supplier_sistem' => 'NAMA SUPPLIER',
        'npwp_supplier' => 'NPWP SUPPLIER',
        'kode_produk' => 'KODE PRODUK',
        'nama_produk' => 'NAMA PRODUK',
        'qty_pcs' => 'QTY (PCS)',
        'satuan' => 'SATUAN',
        'hargasatuan_sblm_ppn' => 'HARGA SATUAN',
        'hargatotal_sblm_ppn' => 'HARGA TOTAL',
        'disc' => 'DISC',
        'dpp' => 'DPP',
        'dpp_lain' => 'DPP LAIN',
        'ppn' => 'PPN',
        'no_po' => 'NO PO',
        'tgl_po' => 'TGL PO',
        'no_porec' => 'NO PENERIMAAN',
        'tgl_terima' => 'TGL TERIMA',
        'no_surat_jalan' => 'NO SURAT JALAN',
        'no_ap_invoice' => 'NO INVOICE BOSNET',
        'jenis_dokumen' => 'JENIS DOKUMEN',
        'company' => 'PT',
        'brand' => 'BRAND',
        'depo' => 'DEPO',
        'tipe_ppn' => 'TYPE PAJAK',
        'kode_jenis_fp' => 'KODE JENIS FP',
        'fp_normal_pengganti' => 'STATUS FP',
        'type_jual' => 'TYPE BELI',
        'supplier_id' => 'SUPPLIER ID',
        'alamat_sistem' => 'ALAMAT',
        'no_telepon' => 'NO TELEPON',
    ];

    /** AP invoice for goods; the other AP types are credit (CNO) and debit (DNO) notes. */
    public const JENIS_BARANG = 'ITM';

    /** Goods receipt without an AP invoice. */
    public const JENIS_PENERIMAAN = 'RCV';

    protected $table = 'pajak_masukan_detail';

    protected $guarded = ['id'];

    protected $casts = [
        'tgl_faktur_pajak' => 'date:Y-m-d',
        'tgl_invoice' => 'date:Y-m-d',
        'tgl_po' => 'date:Y-m-d',
        'tgl_terima' => 'date:Y-m-d',
        'tgl_acuan' => 'date:Y-m-d',
        'faktur_ganda' => 'boolean',
    ];

    /**
     * Rows the page may show. PajakMasukanSyncService stores new rows without
     * tgl_acuan until the whole copy is complete.
     */
    public function scopeTerbit(Builder $query): void
    {
        $query->whereNotNull('tgl_acuan');
    }

    /**
     * Everything the user should know about this row.
     */
    public function getKeteranganAttribute(): string
    {
        return implode('; ', array_filter([
            $this->catatan_cek,
            $this->faktur_ganda ? 'Nomor faktur dipakai lebih dari satu invoice' : null,
        ]));
    }
}
