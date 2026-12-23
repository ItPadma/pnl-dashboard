<?php

namespace App\Services\PajakMasukan;

use App\Models\PajakMasukanDetail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Copies purchases from Bosnet to pajak_masukan_detail.
 *
 * New rows are first stored without tgl_acuan, which keeps them off the page.
 * A short transaction then swaps them with the old copy, so that readers wait
 * for the swap only and never see half a month.
 */
class PajakMasukanSyncService
{
    /** SQL Server accepts at most 2100 parameters per statement. */
    private const MAKS_PARAMETER = 2000;

    public function __construct(private readonly BosnetPembelianSource $source) {}

    /**
     * Replace everything dated within the range.
     *
     * @return array{invoice: int, penerimaan: int} Number of rows stored
     */
    public function salin(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $mapper = $this->mapper();
        $invoice = array_map($mapper->invoice(...), $this->source->invoice($from, $to));
        $penerimaan = array_map($mapper->penerimaan(...), $this->source->penerimaan($from, $to));

        $this->ganti($invoice, $penerimaan, function () use ($from, $to) {
            $rentang = [$from->toDateString(), $to->toDateString()];
            PajakMasukanDetail::terbit()->whereBetween('tgl_invoice', $rentang)->delete();
            PajakMasukanDetail::terbit()->where('jenis_dokumen', PajakMasukanDetail::JENIS_PENERIMAAN)
                ->whereBetween('tgl_terima', $rentang)->delete();
        });

        return ['invoice' => count($invoice), 'penerimaan' => count($penerimaan)];
    }

    /**
     * Replace invoices dated outside the range but entered or changed within
     * it, then check for faktur numbers that are used twice.
     *
     * @return int Number of rows stored
     */
    public function salinSusulan(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $susulan = $this->source->invoiceSusulan($from, $to);
        $invoice = array_map($this->mapper()->invoice(...), $susulan['baris']);

        $this->ganti(
            $invoice,
            [],
            fn () => $this->hapus('no_ap_invoice', $susulan['ids']),
            $this->tandaiFakturGanda(...),
        );

        return count($invoice);
    }

    private function mapper(): PembelianRowMapper
    {
        return new PembelianRowMapper($this->source->brandPerSupplier());
    }

    /**
     * Store the rows and publish them, removing older copies of the same
     * documents and the open receipts that these invoices settle.
     *
     * @param  array<int, array<string, mixed>>  $invoice
     * @param  array<int, array<string, mixed>>  $penerimaan
     * @param  callable  $hapusLama  Removes what else the new rows replace
     * @param  callable|null  $sesudah  Runs in the same transaction, after publishing
     */
    private function ganti(array $invoice, array $penerimaan, callable $hapusLama, ?callable $sesudah = null): void
    {
        $baris = [...$invoice, ...$penerimaan];

        $this->bergantian(function () use ($baris, $invoice, $hapusLama, $sesudah) {
            // Left behind by a sync that stopped halfway
            PajakMasukanDetail::whereNull('tgl_acuan')->delete();
            $this->simpan($baris);

            $this->db()->transaction(function () use ($baris, $invoice, $hapusLama, $sesudah) {
                if ($this->db()->getDriverName() === 'sqlsrv') {
                    // Without this lock SQL Server may pick someone reading the page as a deadlock victim
                    $this->db()->select('SELECT TOP (1) id FROM pajak_masukan_detail WITH (TABLOCKX, HOLDLOCK)');
                }
                $hapusLama();
                $this->hapus('no_ap_invoice', array_column($invoice, 'no_ap_invoice'));
                $this->hapus('no_porec', array_column($baris, 'no_porec'), PajakMasukanDetail::JENIS_PENERIMAAN);

                PajakMasukanDetail::whereNull('tgl_acuan')->update([
                    'tgl_acuan' => DB::raw('CASE WHEN no_ap_invoice IS NULL THEN tgl_terima ELSE tgl_faktur_pajak END'),
                ]);
                if ($sesudah) {
                    $sesudah();
                }
            });
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $baris
     */
    private function simpan(array $baris): void
    {
        if ($baris === []) {
            return;
        }

        $waktu = now()->toDateTimeString();
        $perInsert = intdiv(self::MAKS_PARAMETER, count($baris[0]) + 2);
        foreach (array_chunk($baris, $perInsert) as $bagian) {
            PajakMasukanDetail::insert(array_map(
                fn (array $row) => $row + ['created_at' => $waktu, 'updated_at' => $waktu],
                $bagian,
            ));
        }
    }

    /**
     * @param  array<int, string|null>  $nomor
     */
    private function hapus(string $kolom, array $nomor, ?string $jenis = null): void
    {
        foreach (array_chunk(array_unique(array_filter($nomor)), self::MAKS_PARAMETER) as $bagian) {
            PajakMasukanDetail::terbit()->whereIn($kolom, $bagian)
                ->when($jenis, fn ($query) => $query->where('jenis_dokumen', $jenis))
                ->delete();
        }
    }

    /**
     * Mark faktur numbers used by more than one goods invoice. Debit notes and
     * returns are not counted: they normally repeat the number of the invoice.
     */
    private function tandaiFakturGanda(): void
    {
        $fakturPpn = fn () => PajakMasukanDetail::query()
            ->whereIn('kategori', [PajakMasukanDetail::FAKTUR_PPN, PajakMasukanDetail::PERLU_DICEK]);

        $ganda = $fakturPpn()->whereNotNull('kode_jenis_fp')
            ->groupBy('no_fp')
            ->havingRaw('COUNT(DISTINCT no_ap_invoice) > 1')
            ->pluck('no_fp')->all();

        PajakMasukanDetail::where('faktur_ganda', true)->update(['faktur_ganda' => false]);
        foreach (array_chunk($ganda, self::MAKS_PARAMETER) as $bagian) {
            $fakturPpn()->whereIn('no_fp', $bagian)
                ->update(['faktur_ganda' => true, 'kategori' => PajakMasukanDetail::PERLU_DICEK]);
        }

        PajakMasukanDetail::where('kategori', PajakMasukanDetail::PERLU_DICEK)
            ->where('faktur_ganda', false)
            ->whereNull('catatan_cek')
            ->update(['kategori' => PajakMasukanDetail::FAKTUR_PPN]);
    }

    /**
     * Wait for other syncs, so that two of them cannot store the same
     * documents twice. SQL Server drops the lock itself when the process dies.
     */
    private function bergantian(callable $callback): void
    {
        if ($this->db()->getDriverName() !== 'sqlsrv') {
            $callback();

            return;
        }

        $kunci = $this->db()->selectOne(<<<'SQL'
            SET NOCOUNT ON;
            DECLARE @hasil INT;
            EXEC @hasil = sp_getapplock @Resource = 'sync-pajak-masukan', @LockMode = 'Exclusive',
                @LockOwner = 'Session', @LockTimeout = 60000;
            SELECT @hasil AS hasil;
            SQL);
        if ((int) $kunci->hasil < 0) {
            throw new RuntimeException('Tarik data Pajak Masukan lain masih berjalan.');
        }

        try {
            $callback();
        } finally {
            $this->db()->statement("EXEC sp_releaseapplock @Resource = 'sync-pajak-masukan', @LockOwner = 'Session'");
        }
    }

    private function db(): Connection
    {
        return (new PajakMasukanDetail)->getConnection();
    }
}
