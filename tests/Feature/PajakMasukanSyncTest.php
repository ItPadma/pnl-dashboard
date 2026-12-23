<?php

use App\Jobs\SyncPajakMasukanJob;
use App\Models\PajakMasukanDetail;
use App\Services\PajakMasukan\BosnetPembelianSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** In-memory Bosnet: documents can be added, changed and voided between syncs. */
class FakeBosnetSource extends BosnetPembelianSource
{
    /** @var array<int, object> */
    public array $invoices = [];

    /** @var array<int, object> */
    public array $receipts = [];

    public ?string $gagalSejak = null;

    public function brandPerSupplier(): array
    {
        return [];
    }

    public function invoice(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($this->gagalSejak !== null && $to->toDateString() >= $this->gagalSejak) {
            throw new RuntimeException('Bosnet tidak bisa dihubungi');
        }

        return $this->aktif($this->invoices, fn ($i) => $this->dalam($i->tgl_invoice, $from, $to));
    }

    public function invoiceSusulan(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $susulan = array_filter($this->invoices, fn ($i) => ! $this->dalam($i->tgl_invoice, $from, $to)
            && $this->dalam($i->diubah, $from, $to));

        return ['ids' => array_values(array_unique(array_column($susulan, 'no_ap_invoice'))), 'baris' => $this->aktif($susulan)];
    }

    public function penerimaan(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $difakturkan = array_column($this->aktif($this->invoices), 'no_porec');

        return $this->aktif($this->receipts, fn ($r) => $this->dalam($r->tgl_terima, $from, $to)
            && ! in_array($r->no_porec, $difakturkan, true));
    }

    private function aktif(array $rows, ?callable $filter = null): array
    {
        return array_values(array_filter($rows, fn ($r) => ! $r->void && (! $filter || $filter($r))));
    }

    private function dalam(string $tanggal, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return $tanggal >= $from->toDateString() && $tanggal <= $to->toDateString();
    }
}

function dokumenBosnet(array $overrides): object
{
    return (object) array_replace([
        'jenis_dokumen' => 'ITM', 'no_item' => 0, 'no_ap_invoice' => 'AP-1', 'no_invoice' => 'INV-1',
        'tgl_invoice' => '2026-10-05', 'no_faktur' => '04002600000000001', 'tgl_faktur' => '2026-10-05', 'cash' => 0,
        'kode_produk' => 'P1', 'nama_produk' => 'Produk', 'tipe_ppn' => 'PPN', 'company_produk' => 'CAP',
        'brand_produk' => 'FORISA', 'satuan' => 'PCS', 'qty' => 1, 'qty_pcs' => 1, 'harga' => 111, 'diskon' => 0,
        'jumlah' => 111, 'dpp' => 100, 'ppn' => 11, 'no_porec' => 'RC-1', 'tgl_terima' => '2026-10-03',
        'no_surat_jalan' => 'SJ', 'no_po' => 'PO-1', 'tgl_po' => '2026-10-01', 'depo' => 'PADMA Kenjeran',
        'supplier_id' => '999-CAP-FNP', 'nama_supplier' => 'PT X', 'npwp' => '', 'alamat_1' => '', 'alamat_2' => '',
        'distrik' => '', 'kota' => '', 'telepon' => '', 'void' => false, 'diubah' => $overrides['tgl_invoice'] ?? '2026-10-05',
    ], $overrides);
}

function penerimaanBosnet(array $overrides = []): object
{
    return dokumenBosnet(['jenis_dokumen' => 'RCV', 'no_ap_invoice' => null, ...$overrides]);
}

/** @return array<string, string> document number => kategori */
function isiTabel(): array
{
    return PajakMasukanDetail::query()->orderBy('id')->get()
        ->mapWithKeys(fn ($r) => [$r->no_ap_invoice ?? $r->no_porec => $r->kategori])->all();
}

function tarik(string $from = '2026-10-01', string $to = '2026-10-31'): void
{
    SyncPajakMasukanJob::dispatchSync($from, $to);
}

beforeEach(function () {
    /** @var \Tests\TestCase $this */
    expect(DB::getDriverName())->toBe('sqlite')->and(DB::getDatabaseName())->toBe(':memory:');

    $this->artisan('migrate', ['--path' => [
        'database/migrations/2025_07_25_153810_create_pajak_masukan_details_table.php',
        'database/migrations/2026_12_23_000002_add_pembelian_columns_to_pajak_masukan_detail.php',
    ]])->assertSuccessful();

    $this->bosnet = new FakeBosnetSource;
    $this->app->instance(BosnetPembelianSource::class, $this->bosnet);
});

it('stores invoices and receipts without an invoice', function () {
    // Given: one invoiced receipt and one that is still open
    $this->bosnet->invoices = [dokumenBosnet(['tgl_faktur' => '2026-10-06'])];
    $this->bosnet->receipts = [penerimaanBosnet(), penerimaanBosnet(['no_porec' => 'RC-2'])];

    // When
    tarik();

    // Then
    expect(isiTabel())->toBe(['AP-1' => 'faktur_ppn', 'RC-2' => 'belum_faktur'])
        ->and(PajakMasukanDetail::whereNull('created_at')->count())->toBe(0)
        // The period filter uses the faktur date, or the receipt date without a faktur
        ->and(PajakMasukanDetail::orderBy('id')->pluck('tgl_acuan')->map->toDateString()->all())->toBe(['2026-10-06', '2026-10-03']);
});

it('gives the same result when run twice', function () {
    // Given: more rows than fit in one insert statement
    $this->bosnet->invoices = array_map(fn ($i) => dokumenBosnet(['no_item' => $i]), range(0, 119));
    $this->bosnet->receipts = [penerimaanBosnet(['no_porec' => 'RC-2'])];

    // When
    tarik();
    tarik();

    // Then
    expect(PajakMasukanDetail::count())->toBe(121)
        ->and(PajakMasukanDetail::where('no_ap_invoice', 'AP-1')->distinct()->count('no_item'))->toBe(120);
});

it('moves a receipt out of belum_faktur when its invoice arrives months later', function () {
    // Given: a July receipt that is still open after the first sync
    $this->bosnet->receipts = [penerimaanBosnet(['tgl_terima' => '2026-07-20'])];
    tarik('2026-07-01', '2026-07-31');
    expect(isiTabel())->toBe(['RC-1' => 'belum_faktur']);

    // When: the invoice is entered in October with a July date, and only October is synced
    $this->bosnet->invoices = [dokumenBosnet(['tgl_invoice' => '2026-07-21', 'tgl_faktur' => '2026-07-21', 'diubah' => '2026-10-10'])];
    tarik();

    // Then
    expect(isiTabel())->toBe(['AP-1' => 'faktur_ppn']);
});

it('removes a voided invoice and reopens its receipt', function () {
    // Given
    $this->bosnet->invoices = [dokumenBosnet([])];
    $this->bosnet->receipts = [penerimaanBosnet()];
    tarik();

    // When
    $this->bosnet->invoices[0]->void = true;
    tarik();

    // Then
    expect(isiTabel())->toBe(['RC-1' => 'belum_faktur']);
});

it('removes an invoice from an older month that was voided recently', function () {
    // Given
    $this->bosnet->invoices = [dokumenBosnet(['tgl_invoice' => '2026-07-21', 'tgl_faktur' => '2026-07-21'])];
    tarik('2026-07-01', '2026-07-31');

    // When
    $this->bosnet->invoices[0]->void = true;
    $this->bosnet->invoices[0]->diubah = '2026-10-10';
    tarik();

    // Then
    expect(isiTabel())->toBe([]);
});

it('does not duplicate a document whose date was changed', function () {
    // Given: an invoice and an open receipt synced in September
    $this->bosnet->invoices = [dokumenBosnet(['tgl_invoice' => '2026-09-30', 'tgl_faktur' => '2026-09-30'])];
    $this->bosnet->receipts = [penerimaanBosnet(['no_porec' => 'RC-2', 'tgl_terima' => '2026-09-30'])];
    tarik('2026-09-01', '2026-09-30');

    // When: both move to October and only October is synced
    $this->bosnet->invoices = [dokumenBosnet([])];
    $this->bosnet->receipts = [penerimaanBosnet(['no_porec' => 'RC-2', 'tgl_terima' => '2026-10-01'])];
    tarik();

    // Then
    expect(PajakMasukanDetail::count())->toBe(2);
});

it('flags a faktur used by two goods invoices and clears it again', function () {
    // Given: the same number on two invoices, plus a debit note and a return that may share it
    $this->bosnet->invoices = [
        dokumenBosnet([]),
        dokumenBosnet(['no_ap_invoice' => 'AP-2', 'no_porec' => 'RC-2']),
        dokumenBosnet(['no_ap_invoice' => 'AP-3', 'no_faktur' => '04002600000000002', 'no_porec' => 'RC-3']),
        dokumenBosnet(['no_ap_invoice' => 'DN-3', 'no_faktur' => '04002600000000002', 'jenis_dokumen' => 'DNO', 'no_porec' => null]),
        dokumenBosnet(['no_ap_invoice' => 'RT-3', 'no_faktur' => '04002600000000002', 'qty' => -1, 'qty_pcs' => -1, 'no_porec' => 'RC-4']),
    ];

    // When
    tarik();

    // Then
    expect(isiTabel())->toBe([
        'AP-1' => 'perlu_dicek', 'AP-2' => 'perlu_dicek', 'AP-3' => 'faktur_ppn', 'DN-3' => 'retur_nota', 'RT-3' => 'retur_nota',
    ])->and(PajakMasukanDetail::where('no_ap_invoice', 'AP-1')->sole()->keterangan)
        ->toBe('Nomor faktur dipakai lebih dari satu invoice');

    // When: one of them is voided
    $this->bosnet->invoices[1]->void = true;
    tarik();

    // Then
    expect(isiTabel()['AP-1'])->toBe('faktur_ppn')
        ->and(PajakMasukanDetail::where('faktur_ganda', true)->count())->toBe(0);
});

it('keeps the old rows of the part that fails to sync', function () {
    // Given
    $this->bosnet->invoices = [dokumenBosnet([]), dokumenBosnet(['no_ap_invoice' => 'AP-2', 'tgl_invoice' => '2026-11-05', 'tgl_faktur' => '2026-11-05', 'no_faktur' => '04002600000000002'])];
    tarik('2026-10-01', '2026-11-30');

    // When: Bosnet stops responding while November is read
    $this->bosnet->gagalSejak = '2026-11-01';

    // Then
    expect(fn () => tarik('2026-10-01', '2026-11-30'))->toThrow(RuntimeException::class)
        ->and(isiTabel())->toBe(['AP-2' => 'faktur_ppn', 'AP-1' => 'faktur_ppn']);
});

it('syncs the last three months when the job has no period', function () {
    // Given
    $this->travelTo('2026-12-23 05:30:00');
    $this->bosnet->invoices = [
        dokumenBosnet(['no_ap_invoice' => 'AUG', 'tgl_invoice' => '2026-08-31', 'tgl_faktur' => '2026-08-31']),
        dokumenBosnet(['no_ap_invoice' => 'SEP', 'tgl_invoice' => '2026-09-01', 'tgl_faktur' => '2026-09-01', 'no_faktur' => '04002600000000002']),
        dokumenBosnet(['no_ap_invoice' => 'DES', 'tgl_invoice' => '2026-12-23', 'tgl_faktur' => '2026-12-23', 'no_faktur' => '04002600000000003']),
    ];

    // When
    SyncPajakMasukanJob::dispatchSync();

    // Then
    expect(array_keys(isiTabel()))->toBe(['SEP', 'DES']);
});

it('splits the period over several jobs, so that none outlives the queue timeout', function () {
    // Given: the last invoice is dated before the period but was entered within it
    Queue::fake();
    $this->bosnet->invoices = [
        dokumenBosnet(['no_ap_invoice' => 'OKT', 'tgl_invoice' => '2026-10-31']),
        dokumenBosnet(['no_ap_invoice' => 'NOV', 'tgl_invoice' => '2026-11-05', 'no_faktur' => '04002600000000002']),
        dokumenBosnet(['no_ap_invoice' => 'JUL', 'tgl_invoice' => '2026-07-21', 'no_faktur' => '04002600000000003', 'diubah' => '2026-10-26']),
    ];

    // When: run every job that the previous one queued
    $langkah = [];
    for ($job = new SyncPajakMasukanJob('2026-10-25', '2026-11-05', 7); $job; $job = $berikut) {
        $sebelum = Queue::pushed(SyncPajakMasukanJob::class)->count();
        app()->call([$job, 'handle']);
        $berikut = Queue::pushed(SyncPajakMasukanJob::class)->slice($sebelum)->first();
        $langkah[] = [$job->from, $job->userId, array_keys(isiTabel())];
    }

    // Then
    expect($langkah)->toBe([
        ['2026-10-25', 7, ['OKT']],
        ['2026-11-04', 7, ['OKT', 'NOV']],
        ['2026-11-06', 7, ['OKT', 'NOV', 'JUL']],
    ]);
});

it('keeps showing the old copy when storing the new one fails halfway', function () {
    // Given: one stored line, and then more lines than fit in one insert statement
    $this->bosnet->invoices = [dokumenBosnet([])];
    tarik();
    $this->bosnet->invoices = array_map(fn ($i) => dokumenBosnet(['no_item' => $i]), range(0, 119));

    // When
    $insert = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$insert) {
        if (str_starts_with($sql, 'insert') && ++$insert === 2) {
            throw new RuntimeException('Koneksi putus');
        }
    });

    // Then
    expect(fn () => tarik())->toThrow(RuntimeException::class)
        ->and(PajakMasukanDetail::terbit()->count())->toBe(1);

    // When: the next sync cleans up what was left behind
    tarik();

    // Then
    expect(PajakMasukanDetail::terbit()->count())->toBe(120)->and(PajakMasukanDetail::count())->toBe(120);
});
