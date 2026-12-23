<?php

namespace App\Services\PajakMasukan;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads purchases from Bosnet (Padma_Live). Only SELECTs with NOLOCK, so the
 * ERP is never blocked or changed.
 *
 * PO -> receipt (FPoReceipt_s) -> AP invoice (FApInvoice). The tax invoice
 * number is only on the AP invoice.
 */
class BosnetPembelianSource
{
    /** Pacharelleshop, left out just like in pajak keluaran. */
    private const WORKPLACE_DIKECUALIKAN = '777';

    /** An invoice can be dated this long before the goods are received. */
    private const BULAN_SEBELUM_TERIMA = 6;

    private const SELECT_INVOICE = <<<'SQL'
        SELECT
            v.szInvType AS jenis_dokumen, i.shItemNumber AS no_item, v.szFApInvoiceId AS no_ap_invoice,
            v.szDesc AS no_invoice, v.dtmPeriode AS tgl_invoice, v.szFakturPajakId AS no_faktur,
            v.dtmFakturPajak AS tgl_faktur, v.bCash AS cash, i.szProductId AS kode_produk, p.szName AS nama_produk,
            p.szTaxTypeId AS tipe_ppn, p.szCategory_9 AS company_produk, p.szCategory_1 AS brand_produk,
            i.szUomId AS satuan, i.decQty AS qty, i.decUomQty AS qty_pcs, i.decPrice AS harga,
            i.decDiscount AS diskon, i.decAmount AS jumlah, i.decDPP AS dpp, i.decTax AS ppn,
            i.szFPoReceipt_sId AS no_porec, r.dtmReceipt AS tgl_terima, r.szRefDn AS no_surat_jalan,
            po.szFPo_sId AS no_po, po.dtmPO AS tgl_po, w.szName AS depo, v.szSuppId AS supplier_id,
            s.szName AS nama_supplier, s.szNPWP AS npwp, s.SuppszAddress_1 AS alamat_1, s.SuppszAddress_2 AS alamat_2,
            s.SuppszDistrict AS distrik, s.SuppszCity AS kota, s.SuppszPhoneNo_1 AS telepon
        FROM dbo.BOS_AP_FApInvoice v WITH (NOLOCK)
        JOIN dbo.BOS_AP_FApInvoiceItem i WITH (NOLOCK) ON i.szFApInvoiceId = v.szFApInvoiceId
        LEFT JOIN dbo.BOS_PUR_FPoReceipt_s r WITH (NOLOCK) ON r.szFPoReceipt_sId = i.szFPoReceipt_sId
        LEFT JOIN dbo.BOS_PUR_FPo_s po WITH (NOLOCK) ON po.szFPo_sId = r.szPoId
        LEFT JOIN dbo.BOS_AP_Supplier s WITH (NOLOCK) ON s.szSuppId = v.szSuppId
        LEFT JOIN dbo.BOS_INV_Product p WITH (NOLOCK) ON p.szProductId = i.szProductId
        LEFT JOIN dbo.BOS_GL_Workplace w WITH (NOLOCK) ON w.szWorkplaceId = v.szWorkplaceId
        WHERE v.bApplied = 1 AND v.bVoid = 0 AND v.szWorkplaceId <> ?
        SQL;

    private const SUSULAN = <<<'SQL'
        (v.dtmPeriode < ? OR v.dtmPeriode >= ?)
        AND ((v.dtmCreated >= ? AND v.dtmCreated < ?) OR (v.dtmLastUpdated >= ? AND v.dtmLastUpdated < ?))
        SQL;

    /**
     * Most used brand per supplier, for notes that have no product.
     *
     * @return array<string, string> Supplier id without depo prefix => brand
     */
    public function brandPerSupplier(): array
    {
        $rows = $this->select(<<<'SQL'
            SELECT sp.szSuppId AS supplier_id, p.szCategory_1 AS brand, COUNT(*) AS jumlah
            FROM dbo.BOS_AP_SuppProduct sp WITH (NOLOCK)
            JOIN dbo.BOS_INV_Product p WITH (NOLOCK) ON p.szProductId = sp.szProductId
            WHERE p.szCategory_1 <> ''
            GROUP BY sp.szSuppId, p.szCategory_1
            SQL);

        $jumlah = [];
        foreach ($rows as $row) {
            $kode = PembelianRowMapper::kodeSupplier($row->supplier_id);
            $jumlah[$kode][$row->brand] = ($jumlah[$kode][$row->brand] ?? 0) + (int) $row->jumlah;
        }

        return array_map(fn (array $brand) => (string) array_search(max($brand), $brand, true), $jumlah);
    }

    /**
     * Lines of all AP invoices dated within the range.
     *
     * @return array<int, object>
     */
    public function invoice(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->select(
            self::SELECT_INVOICE.' AND v.dtmPeriode >= ? AND v.dtmPeriode < ? ORDER BY v.szFApInvoiceId, i.shItemNumber',
            [self::WORKPLACE_DIKECUALIKAN, ...$this->rentang($from, $to)],
        );
    }

    /**
     * AP invoices dated outside the range but entered or changed within it.
     * `ids` also holds voided invoices, so that they can be removed.
     *
     * @return array{ids: array<int, string>, baris: array<int, object>}
     */
    public function invoiceSusulan(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rentang = $this->rentang($from, $to);
        $bindings = [self::WORKPLACE_DIKECUALIKAN, ...$rentang, ...$rentang, ...$rentang];

        return [
            'ids' => array_column($this->select(
                'SELECT v.szFApInvoiceId AS id FROM dbo.BOS_AP_FApInvoice v WITH (NOLOCK) WHERE v.szWorkplaceId <> ? AND '.self::SUSULAN,
                $bindings,
            ), 'id'),
            'baris' => $this->select(self::SELECT_INVOICE.' AND '.self::SUSULAN.' ORDER BY v.szFApInvoiceId, i.shItemNumber', $bindings),
        ];
    }

    /**
     * Lines of receipts within the range that no AP invoice refers to. Samples
     * and claims are left out because they are never invoiced.
     *
     * @return array<int, object>
     */
    public function penerimaan(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->select(<<<'SQL'
            WITH difakturkan AS (
                SELECT DISTINCT i.szFPoReceipt_sId
                FROM dbo.BOS_AP_FApInvoice v WITH (NOLOCK)
                JOIN dbo.BOS_AP_FApInvoiceItem i WITH (NOLOCK) ON i.szFApInvoiceId = v.szFApInvoiceId
                WHERE v.dtmPeriode >= ? AND v.bApplied = 1 AND v.bVoid = 0 AND i.szFPoReceipt_sId <> ''
            )
            SELECT
                'RCV' AS jenis_dokumen, i.shItemNumber AS no_item, NULL AS cash, i.szProductId AS kode_produk,
                p.szName AS nama_produk, p.szTaxTypeId AS tipe_ppn, p.szCategory_9 AS company_produk,
                p.szCategory_1 AS brand_produk, i.szUomId AS satuan, i.decQty AS qty, i.decBaseQty_S AS qty_pcs,
                i.decPrice AS harga, i.decDiscount AS diskon, i.decAmount AS jumlah, i.decDPP AS dpp, i.decPPN AS ppn,
                r.szFPoReceipt_sId AS no_porec, r.dtmReceipt AS tgl_terima, r.szRefDn AS no_surat_jalan,
                po.szFPo_sId AS no_po, po.dtmPO AS tgl_po, w.szName AS depo, po.szSupplierId AS supplier_id,
                s.szName AS nama_supplier, s.szNPWP AS npwp, s.SuppszAddress_1 AS alamat_1, s.SuppszAddress_2 AS alamat_2,
                s.SuppszDistrict AS distrik, s.SuppszCity AS kota, s.SuppszPhoneNo_1 AS telepon
            FROM dbo.BOS_PUR_FPoReceipt_s r WITH (NOLOCK)
            JOIN dbo.BOS_PUR_FPoReceipt_sItem i WITH (NOLOCK) ON i.szFPoReceipt_sId = r.szFPoReceipt_sId
            LEFT JOIN difakturkan d ON d.szFPoReceipt_sId = r.szFPoReceipt_sId
            LEFT JOIN dbo.BOS_PUR_FPo_s po WITH (NOLOCK) ON po.szFPo_sId = r.szPoId
            LEFT JOIN dbo.BOS_AP_Supplier s WITH (NOLOCK) ON s.szSuppId = po.szSupplierId
            LEFT JOIN dbo.BOS_INV_Product p WITH (NOLOCK) ON p.szProductId = i.szProductId
            LEFT JOIN dbo.BOS_GL_Workplace w WITH (NOLOCK) ON w.szWorkplaceId = r.szWorkplaceId
            WHERE r.bApplied = 1 AND r.bVoid = 0 AND r.szWorkplaceId <> ?
                AND ISNULL(r.purchaseTypeId, '') NOT IN ('SAMPLE', 'KLAIM')
                AND r.dtmReceipt >= ? AND r.dtmReceipt < ? AND d.szFPoReceipt_sId IS NULL
            ORDER BY r.szFPoReceipt_sId, i.shItemNumber
            SQL, [
            $from->subMonthsNoOverflow(self::BULAN_SEBELUM_TERIMA)->toDateString(),
            self::WORKPLACE_DIKECUALIKAN,
            ...$this->rentang($from, $to),
        ]);
    }

    /**
     * @return array{0: string, 1: string} First day, and the day after the last day
     */
    private function rentang(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [$from->toDateString(), $to->addDay()->toDateString()];
    }

    /**
     * @param  array<int, mixed>  $bindings
     * @return array<int, object>
     */
    private function select(string $sql, array $bindings = []): array
    {
        return DB::connection('bosnet_live')->select($sql, $bindings);
    }
}
