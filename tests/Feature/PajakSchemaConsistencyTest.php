<?php

/**
 * Guards against code and table structure drifting apart for the pajak
 * keluaran and pajak masukan tables.
 *
 * Only the portable migrations for these tables are run, so the tests work on
 * in-memory sqlite without a SQL Server connection.
 */

use App\Http\Controllers\PNL\RegulerController;
use App\Imports\PajakMasukanCoretaxImport;
use App\Models\PajakKeluaranDetail;
use App\Models\PajakMasukanCoretax;
use App\Models\PajakMasukanDetail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const STATUS_MIGRATION = 'database/migrations/2026_12_23_000001_add_status_to_pajak_keluaran_details.php';

function callRegulerController(string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod(RegulerController::class, $method))
        ->invoke(app(RegulerController::class), ...$arguments);
}

/**
 * @return array<int, string>
 */
function invoicesMatchingColumnFilter(string $column, string $value): array
{
    $query = PajakKeluaranDetail::query();
    callRegulerController('applyFilters', $query, new Request([
        'columns' => [['data' => $column, 'search' => ['value' => $value]]],
    ]));

    return $query->orderBy('no_invoice')->pluck('no_invoice')->all();
}

/**
 * @return array<int, mixed>
 */
function coretaxRow(array $overrides = []): array
{
    return array_replace([
        '0011223344556677', 'PT Penjual', '04', 'FP-001', '15/02/2026',
        'Februari', 2026, 'Februari', 2026, 'APPROVED',
        1000, 916.67, 110, 0, 'Perekam', null, 1, 0, 0,
    ], $overrides);
}

beforeEach(function () {
    /** @var \Tests\TestCase $this */

    // Never migrate anything other than the in-memory test database.
    expect(DB::getDriverName())->toBe('sqlite')
        ->and(DB::getDatabaseName())->toBe(':memory:');

    $this->artisan('migrate', ['--path' => [
        'database/migrations/2025_05_03_013525_create_pkp_details_table.php',
        'database/migrations/2025_05_07_065852_change_table_pkp_detail_to_pajak_keluaran.php',
        'database/migrations/2025_05_08_062851_add_tipe_ppn_to__pajak_keluaran_detail.php',
        'database/migrations/2025_05_08_085942_add_company_to_pajak_keluaran_details.php',
        'database/migrations/2025_05_20_100622_add-has_moved-moved_to-moved_at-to-pajak_keluaran_details.php',
        'database/migrations/2025_07_25_153810_create_pajak_masukan_details_table.php',
        'database/migrations/2025_07_25_153943_create_pajak_masukan_coretaxes_table.php',
        'database/migrations/2025_10_04_100612_update_pajak_masukan_coretax_table.php',
    ]])->assertSuccessful();
});

describe('pajak keluaran sorting and filtering', function () {
    beforeEach(function () {
        // Given: two invoices that differ in type_jual, fp_normal_pengganti and tipe_ppn
        DB::table('pajak_keluaran_details')->insert([
            ['no_invoice' => 'INV-CASH', 'type_jual' => 'CASH', 'fp_normal_pengganti' => '0', 'type_pajak' => '0', 'tipe_ppn' => 'PPN'],
            ['no_invoice' => 'INV-CREDIT', 'type_jual' => 'CREDIT', 'fp_normal_pengganti' => '1', 'type_pajak' => '0', 'tipe_ppn' => 'NON-PPN'],
        ]);
    });

    it('sorts by type_jual', function () {
        // When: the "Type Jual" column is used for sorting
        $column = callRegulerController('resolveSortableColumn', 'type_jual');

        // Then: the query runs and the rows are ordered by that column
        expect(PajakKeluaranDetail::query()->orderBy($column, 'desc')->pluck('no_invoice')->all())
            ->toBe(['INV-CREDIT', 'INV-CASH']);
    });

    it('never resolves a sort column that is missing from the table', function () {
        // Given: every real column plus names that do not exist
        $columns = Schema::getColumnListing('pajak_keluaran_details');
        $requested = [...$columns, 'tipe_jual', 'status_fp', 'jenis', '', null];

        // When / Then: whatever is requested, the result is a real column
        foreach ($requested as $name) {
            expect($columns)->toContain(callRegulerController('resolveSortableColumn', $name));
        }
    });

    it('applies the Type Jual and Status FP column filters', function () {
        // When / Then: each filter narrows the result
        expect(invoicesMatchingColumnFilter('type_jual', 'CREDIT'))->toBe(['INV-CREDIT'])
            ->and(invoicesMatchingColumnFilter('fp_normal_pengganti', '1'))->toBe(['INV-CREDIT']);
    });

    it('filters Type Pajak on tipe_ppn without mixing PPN and NON-PPN', function (string $value, array $expected) {
        // When / Then: only invoices whose tipe_ppn starts with the value match
        expect(invoicesMatchingColumnFilter('tipe_ppn', $value))->toBe($expected);
    })->with([
        'PPN' => ['PPN', ['INV-CASH']],
        'NON-PPN' => ['NON-PPN', ['INV-CREDIT']],
        'partial input' => ['NON', ['INV-CREDIT']],
        'unknown value' => ['XYZ', []],
    ]);

    it('ignores filters on columns that do not exist', function (string $column) {
        // When / Then: no SQL error and no filtering
        expect(invoicesMatchingColumnFilter($column, 'x'))->toBe(['INV-CASH', 'INV-CREDIT']);
    })->with(['tipe_jual', 'status_fp', 'jenis']);
});

describe('Type Pajak column on the pajak keluaran screens', function () {
    it('is bound to tipe_ppn in all nine tabs of both screens', function (string $pattern) {
        // Given: the table script of every tab
        $scripts = array_filter(
            array_map(file_get_contents(...), glob(resource_path("views/pnl/reguler/pajak-keluaran/{$pattern}"))),
            fn (string $script) => str_contains($script, "data: 'alamat_npwp_lengkap'"),
        );

        // Then: none of them still shows type_pajak, which is always 0
        expect($scripts)->toHaveCount(9);
        foreach ($scripts as $script) {
            expect($script)->toContain("data: 'tipe_ppn'")->not->toContain("'type_pajak'");
        }
    })->with(['*-script.blade.php', '*-script-db.blade.php']);

    it('lists every tipe_ppn of an invoice on the grouped screen', function (array $products, string $expected) {
        /** @var \Tests\TestCase $this */

        // Given: one invoice with a product per tipe_ppn value
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2025_05_06_045100_create_master_pkps_table.php',
            'database/migrations/2026_02_12_000001_add_is_active_to_master_pkp_table.php',
        ]])->assertSuccessful();
        foreach ($products as $tipePpn) {
            DB::table('pajak_keluaran_details')->insert(['no_invoice' => 'INV-1', 'tipe_ppn' => $tipePpn]);
        }
        $this->withoutMiddleware()->actingAs(new User(['name' => 'Tester', 'depo' => 'all']));

        // When: the grouped table data is requested
        $response = $this->postJson(route('pnl.reguler.pajak-keluaran-db.dtdata'), [
            'draw' => 1, 'start' => 0, 'length' => 10, 'grouped' => true,
        ]);

        // Then: the invoice row shows each value once
        $response->assertOk()
            ->assertJsonCount(1, 'aaData')
            ->assertJsonPath('aaData.0.tipe_ppn', $expected);
    })->with([
        'PPN only' => [['PPN', 'PPN'], 'PPN'],
        'NON-PPN only' => [['NON-PPN'], 'NON-PPN'],
        'mixed' => [['PPN', 'NON-PPN', 'PPN'], 'PPN, NON-PPN'],
        'mixed, other order' => [['NON-PPN', 'PPN'], 'PPN, NON-PPN'],
        'missing value' => [[null], ''],
    ]);
});

describe('pajak keluaran status column', function () {
    it('is created by a migration so every fillable column exists', function () {
        // When: the status migration runs on a fresh database
        $this->artisan('migrate', ['--path' => [STATUS_MIGRATION]])->assertSuccessful();

        // Then: no fillable attribute points at a missing column
        expect(array_diff(
            (new PajakKeluaranDetail)->getFillable(),
            Schema::getColumnListing('pajak_keluaran_details'),
        ))->toBe([]);
    });

    it('leaves a manually added column and its data alone', function () {
        // Given: a database where status was added by hand, as in production
        Schema::table('pajak_keluaran_details', fn ($table) => $table->string('status', 100)->nullable());
        DB::table('pajak_keluaran_details')->insert(['no_invoice' => 'INV-1', 'status' => 'keep']);

        // When: the migration runs and is rolled back
        $this->artisan('migrate', ['--path' => [STATUS_MIGRATION]])->assertSuccessful();
        $this->artisan('migrate:rollback', ['--path' => [STATUS_MIGRATION], '--step' => 1])->assertSuccessful();

        // Then: the existing value is still there
        expect(DB::table('pajak_keluaran_details')->value('status'))->toBe('keep');
    });
});

describe('pajak masukan', function () {
    it('stores kode_transaksi when importing a CoreTax file', function () {
        // When: a new invoice is imported
        (new PajakMasukanCoretaxImport)->collection(collect([coretaxRow()]));

        // Then: the transaction code is saved
        expect(PajakMasukanCoretax::sole()->kode_transaksi)->toBe('04');
    });

    it('updates kode_transaksi when the invoice was imported before', function () {
        // Given: an invoice stored without a transaction code
        DB::table('pajak_masukan_coretax')->insert(['nomor_faktur_pajak' => 'FP-001']);

        // When: the same invoice is imported again
        (new PajakMasukanCoretaxImport)->collection(collect([coretaxRow([2 => '07'])]));

        // Then: the existing row is updated
        expect(PajakMasukanCoretax::sole()->kode_transaksi)->toBe('07');
    });

    it('does not store a row with an invalid date', function () {
        // When: the invoice date cannot be parsed
        $import = new PajakMasukanCoretaxImport;
        $import->collection(collect([coretaxRow([4 => 'bukan tanggal'])]));

        // Then: the row is counted as an error and skipped
        expect($import->getErrorCount())->toBe(1)
            ->and(PajakMasukanCoretax::count())->toBe(0);
    });

    it('points the detail model at the existing table', function () {
        expect(Schema::hasTable((new PajakMasukanDetail)->getTable()))->toBeTrue()
            ->and(PajakMasukanDetail::count())->toBe(0);
    });
});
