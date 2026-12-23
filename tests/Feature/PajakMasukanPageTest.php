<?php

use App\Http\Middleware\AuthnCheck;
use App\Jobs\SyncPajakMasukanJob;
use App\Models\PajakMasukanDetail;
use App\Models\User;
use App\Services\AccessControlService;
use App\Services\MasterDataCacheService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PhpOffice\PhpSpreadsheet\IOFactory;

function barisPembelian(array $overrides = []): void
{
    PajakMasukanDetail::insert(array_replace([
        'jenis_dokumen' => 'ITM', 'no_ap_invoice' => 'AP-1', 'no_invoice' => 'INV-1', 'no_po' => 'PO-1', 'no_porec' => 'RC-1',
        'kategori' => 'faktur_ppn', 'tgl_acuan' => '2026-10-05', 'tgl_faktur_pajak' => '2026-10-05', 'no_fp' => '04002600000000001',
        'company' => 'CAP', 'brand' => 'FORISA', 'depo' => 'PADMA Kenjeran', 'dpp' => 100, 'ppn' => 11,
        'npwp_supplier' => '0017254186415000', 'nama_supplier_sistem' => 'PT FORISA', 'faktur_ganda' => false,
        'catatan_cek' => null, 'created_at' => '2026-12-23 05:31:00',
    ], $overrides));
}

function masukSebagai(string $depo = 'all', bool $bolehTulis = true): void
{
    $user = new class(['name' => 'Tester', 'depo' => $depo]) extends User
    {
        public bool $bolehTulis = true;

        public function canAccessMenu($menu, int $requiredLevel = 1): bool
        {
            return $menu === 'reguler-pajak-masukan' && ($requiredLevel === 1 || $this->bolehTulis);
        }
    };
    $user->id = 7;
    $user->bolehTulis = $bolehTulis;
    test()->actingAs($user);
}

/** @return array<int, string> */
function invoiceTampil(array $filter = []): array
{
    return test()->postJson(route('pnl.reguler.pajak-masukan.data'), [
        'draw' => 1, 'start' => 0, 'length' => 50, 'kategori' => 'faktur_ppn', 'periode' => '01/10/2026 - 31/10/2026',
        'columns' => [['data' => 'no_ap_invoice']], 'order' => [['column' => 0, 'dir' => 'asc']], ...$filter,
    ])->assertOk()->collect('aaData')->pluck('no_ap_invoice')->all();
}

beforeEach(function () {
    /** @var \Tests\TestCase $this */
    expect(DB::getDriverName())->toBe('sqlite')->and(DB::getDatabaseName())->toBe(':memory:');

    $this->artisan('migrate', ['--path' => [
        'database/migrations/2025_07_25_153810_create_pajak_masukan_details_table.php',
        'database/migrations/2026_12_23_000002_add_pembelian_columns_to_pajak_masukan_detail.php',
    ]])->assertSuccessful();

    // Depo names normally come from Redis or master_depos
    $this->mock(MasterDataCacheService::class)->shouldReceive('getDepoNamesByCodes')
        ->andReturnUsing(fn (array $codes) => array_values(array_intersect_key(
            ['999' => 'PADMA Kenjeran', '980' => 'PADMA Gresik 1'], array_flip($codes),
        )));
    // The sidebar reads the menus from SQL Server
    $this->mock(AccessControlService::class)->shouldReceive('getMenuHierarchy')->andReturn(collect());
    $this->withoutMiddleware();
    masukSebagai();
});

describe('table data', function () {
    it('returns the rows of one tab within the period', function () {
        // Given
        barisPembelian();
        barisPembelian(['no_ap_invoice' => 'AP-SEP', 'tgl_acuan' => '2026-09-30']);
        barisPembelian(['no_ap_invoice' => 'AP-NON', 'kategori' => 'non_ppn']);

        // When
        $response = $this->postJson(route('pnl.reguler.pajak-masukan.data'), [
            'draw' => 3, 'start' => 0, 'length' => 10, 'kategori' => 'faktur_ppn', 'periode' => '01/10/2026 - 31/10/2026',
        ]);

        // Then
        $response->assertOk()->assertJsonPath('draw', 3)->assertJsonPath('iTotalRecords', 1)
            ->assertJsonPath('iTotalDisplayRecords', 1)->assertJsonPath('aaData.0.no_ap_invoice', 'AP-1')
            ->assertJsonPath('aaData.0.tgl_faktur_pajak', '2026-10-05')->assertJsonPath('aaData.0.keterangan', '');
    });

    it('includes the first and last day of the period', function () {
        // Given
        barisPembelian(['no_ap_invoice' => 'A', 'tgl_acuan' => '2026-10-01']);
        barisPembelian(['no_ap_invoice' => 'B', 'tgl_acuan' => '2026-10-31']);

        // When / Then
        expect(invoiceTampil())->toBe(['A', 'B']);
    });

    it('filters on PT, brand, depo and search text', function (array $filter, array $expected) {
        // Given
        barisPembelian(['no_ap_invoice' => 'A']);
        barisPembelian([
            'no_ap_invoice' => 'B', 'company' => 'PAD', 'brand' => 'NESTLE', 'depo' => 'PADMA Gresik 1',
            'no_fp' => '04002600000000999', 'nama_supplier_sistem' => 'PT NESTLE 100%',
        ]);

        // When / Then
        expect(invoiceTampil($filter))->toBe($expected);
    })->with([
        'nothing selected' => [['pt' => [], 'brand' => null], ['A', 'B']],
        'all' => [['pt' => ['all'], 'depo' => ['all']], ['A', 'B']],
        'PT' => [['pt' => ['PAD']], ['B']],
        'two PT' => [['pt' => ['PAD', 'CAP']], ['A', 'B']],
        'brand' => [['brand' => ['FORISA']], ['A']],
        'depo' => [['depo' => ['PADMA Gresik 1']], ['B']],
        'faktur number' => [['search' => ['value' => '0000999']], ['B']],
        'wildcard is taken literally' => [['search' => ['value' => '100%']], ['B']],
        'no match' => [['search' => ['value' => 'xyz']], []],
    ]);

    it('limits the rows to the depos of the user', function (string $depo, array $filter, array $expected) {
        // Given
        barisPembelian(['no_ap_invoice' => 'A']);
        barisPembelian(['no_ap_invoice' => 'B', 'depo' => 'PADMA Gresik 1']);
        barisPembelian(['no_ap_invoice' => 'C', 'depo' => null]);
        masukSebagai($depo);

        // When / Then
        expect(invoiceTampil($filter))->toBe($expected);
    })->with([
        'own depo' => ['999', [], ['A']],
        'two depos' => ['999|980', [], ['A', 'B']],
        'asking for another depo' => ['999', ['depo' => ['PADMA Gresik 1']], []],
        'asking for all' => ['999', ['depo' => ['all']], ['A']],
        'unknown depo code' => ['123', [], []],
        'no depo at all' => ['', [], []],
    ]);

    it('ignores a sort column that does not exist', function () {
        // Given
        barisPembelian();

        // When / Then
        expect(invoiceTampil(['columns' => [['data' => 'id; DROP TABLE users']]]))->toBe(['AP-1']);
    });

    it('rejects invalid input', function (array $input, string $field) {
        // When / Then
        $this->postJson(route('pnl.reguler.pajak-masukan.data'), [
            'kategori' => 'faktur_ppn', 'periode' => '01/10/2026 - 31/10/2026', ...$input,
        ])->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'unknown tab' => [['kategori' => 'pkp'], 'kategori'],
        'missing period' => [['periode' => ''], 'periode'],
        'other date format' => [['periode' => '2026-10-01 - 2026-10-31'], 'periode'],
        'date that does not exist' => [['periode' => '31/02/2026 - 31/03/2026'], 'periode'],
        'end before start' => [['periode' => '31/10/2026 - 01/10/2026'], 'periode'],
        'all rows at once' => [['length' => -1], 'length'],
    ]);
});

it('counts every tab with the same filters', function () {
    // Given
    barisPembelian();
    barisPembelian();
    barisPembelian(['kategori' => 'belum_faktur']);
    barisPembelian(['kategori' => 'non_ppn', 'depo' => 'PADMA Gresik 1']);
    masukSebagai('999');

    // When / Then: other depos are not counted and empty tabs are 0
    $this->postJson(route('pnl.reguler.pajak-masukan.count'), ['periode' => '01/10/2026 - 31/10/2026'])
        ->assertOk()->assertJsonPath('data', [
            'faktur_ppn' => 2, 'non_ppn' => 0, 'retur_nota' => 0, 'belum_faktur' => 1, 'perlu_dicek' => 0,
        ]);
});

it('offers only filter options the user may see', function () {
    // Given
    barisPembelian();
    barisPembelian(['company' => 'PAD', 'brand' => 'NESTLE', 'depo' => 'PADMA Gresik 1']);
    barisPembelian(['company' => null, 'brand' => null]);
    masukSebagai('999');

    // When / Then
    $this->postJson(route('pnl.reguler.pajak-masukan.options'))->assertOk()
        ->assertJsonPath('data.pt', ['CAP'])->assertJsonPath('data.brand', ['FORISA'])
        ->assertJsonPath('data.depo', ['PADMA Kenjeran'])->assertJsonPath('data.terakhir_ditarik', '23/12/2026 05:31');
});

describe('manual sync', function () {
    beforeEach(fn () => Queue::fake());

    it('queues a sync for the chosen period', function () {
        // When
        $this->postJson(route('pnl.reguler.pajak-masukan.sync'), ['periode' => '01/09/2026 - 31/10/2026'])->assertStatus(202);

        // Then
        Queue::assertPushed(fn (SyncPajakMasukanJob $job) => $job->from === '2026-09-01' && $job->to === '2026-10-31' && $job->userId === 7);
    });

    it('is refused without write access', function () {
        // Given
        masukSebagai(bolehTulis: false);

        // When / Then
        $this->postJson(route('pnl.reguler.pajak-masukan.sync'), ['periode' => '01/09/2026 - 31/10/2026'])->assertForbidden();
        Queue::assertNothingPushed();
    });

    it('is refused for a period longer than six months', function () {
        // When / Then
        $this->postJson(route('pnl.reguler.pajak-masukan.sync'), ['periode' => '01/01/2026 - 31/07/2026'])
            ->assertUnprocessable()->assertJsonValidationErrors('periode');
        Queue::assertNothingPushed();
    });
});

describe('export', function () {
    /** @return array<string, array<int, array<int, mixed>>> sheet title => rows */
    function isiExcel(array $query): array
    {
        $response = test()->get(route('pnl.reguler.pajak-masukan.export', $query))->assertOk();
        $buku = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $isi = [];
        foreach ($buku->getAllSheets() as $sheet) {
            $isi[$sheet->getTitle()] = $sheet->toArray(null, false, true);
        }

        return $isi;
    }

    it('writes one tab with long numbers intact', function () {
        // Given
        barisPembelian();
        barisPembelian(['kategori' => 'non_ppn']);

        // When
        $isi = isiExcel(['kategori' => 'faktur_ppn', 'periode' => '01/10/2026 - 31/10/2026']);

        // Then
        expect(array_keys($isi))->toBe(['Faktur PPN'])->and($isi['Faktur PPN'])->toHaveCount(2);
        $baris = array_combine($isi['Faktur PPN'][0], $isi['Faktur PPN'][1]);
        expect($baris['NO FAKTUR PAJAK'])->toBe('04002600000000001')
            ->and($baris['NPWP SUPPLIER'])->toBe('0017254186415000')
            ->and($baris['DPP'])->toBe('100.00')
            ->and($baris['TGL FAKTUR PAJAK'])->toBe('05/10/2026');
    });

    it('writes a sheet per tab for all tabs, within the depos of the user', function () {
        // Given
        barisPembelian();
        barisPembelian(['depo' => 'PADMA Gresik 1']);
        masukSebagai('999');

        // When
        $isi = isiExcel(['kategori' => 'all', 'periode' => '01/10/2026 - 31/10/2026']);

        // Then
        expect(array_keys($isi))->toBe(['Faktur PPN', 'Non-PPN', 'Retur & Nota', 'Belum Ada Faktur', 'Perlu Dicek'])
            ->and($isi['Faktur PPN'])->toHaveCount(2)->and($isi['Non-PPN'])->toHaveCount(1);
    });

    it('survives special characters in names', function () {
        // Given: markup characters and a control character that XML does not allow
        barisPembelian(['nama_supplier_sistem' => "PT <A> & \"B\"\x02 C"]);

        // When
        $isi = isiExcel(['kategori' => 'faktur_ppn', 'periode' => '01/10/2026 - 31/10/2026']);

        // Then
        expect($isi['Faktur PPN'][1])->toContain('PT <A> & "B" C');
    });
});

it('shows the page with a tab for every category', function () {
    // When / Then
    $response = $this->get(route('pnl.reguler.pajak-masukan.index'))->assertOk();
    foreach (PajakMasukanDetail::KATEGORI as $kategori => $label) {
        $response->assertSee("table-{$kategori}", false)->assertSee($label);
    }
});

it('hides the sync button without write access', function () {
    // Given
    masukSebagai(bolehTulis: false);

    // When / Then
    $this->get(route('pnl.reguler.pajak-masukan.index'))->assertOk()->assertDontSee('btn-sync');
});

it('protects every route and renews the login only on the page itself', function () {
    // When
    $middleware = collect(['index', 'data', 'count', 'options', 'sync', 'export'])
        ->mapWithKeys(fn ($nama) => [$nama => Route::getRoutes()->getByName("pnl.reguler.pajak-masukan.{$nama}")->gatherMiddleware()]);

    // Then: AuthnCheck replaces the session, which breaks other requests sent at the same time
    expect($middleware->every(fn ($m) => in_array('menu.access:reguler-pajak-masukan', $m, true)))->toBeTrue()
        ->and($middleware->filter(fn ($m) => in_array(AuthnCheck::class, $m, true))->keys()->all())->toBe(['index']);
});
