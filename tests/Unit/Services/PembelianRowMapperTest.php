<?php

use App\Services\PajakMasukan\PembelianRowMapper;

/** An invoice line as BosnetPembelianSource returns it. */
function barisInvoice(array $overrides = []): object
{
    return (object) array_replace([
        'jenis_dokumen' => 'ITM', 'no_item' => '0', 'no_ap_invoice' => '980-26-0001499',
        'no_invoice' => '7010360258', 'tgl_invoice' => '2026-11-27 00:00:00.000',
        'no_faktur' => '04002600470193936', 'tgl_faktur' => '2026-11-27 08:56:43.000', 'cash' => '0',
        'kode_produk' => '60314', 'nama_produk' => 'NUTRIJELL', 'tipe_ppn' => 'PPN',
        'company_produk' => 'CAP', 'brand_produk' => 'FORISA', 'satuan' => 'Pcs',
        'qty' => '15000.00', 'qty_pcs' => '15000.00', 'harga' => '998.10978000', 'diskon' => '.00',
        'jumlah' => '14971647.00', 'dpp' => '13487970.00', 'ppn' => '1483677.00',
        'no_porec' => '980-26-0001174', 'tgl_terima' => '2026-11-20 00:00:00.000', 'no_surat_jalan' => 'SJ-1',
        'no_po' => '980-26-0001200', 'tgl_po' => '2026-11-19 00:00:00.000', 'depo' => 'PADMA Gresik 1',
        'supplier_id' => '980-CAP-FNP', 'nama_supplier' => 'PT CAP - PT. FORISA NUSAPERSADA',
        'npwp' => '001.725.418.6-415.000', 'alamat_1' => 'JL. Raya Pegangsaan Dua No. 12', 'alamat_2' => '',
        'distrik' => null, 'kota' => 'Jakarta Utara', 'telepon' => '',
    ], $overrides);
}

function petakanInvoice(array $overrides = []): array
{
    return (new PembelianRowMapper(['CAP-FNP' => 'FORISA']))->invoice(barisInvoice($overrides));
}

it('maps a goods invoice line', function () {
    // When
    $row = petakanInvoice();

    // Then: prices no longer include PPN and dpp = hargatotal - disc
    expect($row)->toMatchArray([
        'kategori' => 'faktur_ppn', 'catatan_cek' => null, 'jenis_dokumen' => 'ITM', 'no_item' => 0,
        'no_ap_invoice' => '980-26-0001499', 'no_invoice' => '7010360258', 'no_fp' => '04002600470193936',
        'kode_jenis_fp' => '04', 'fp_normal_pengganti' => '0', 'tgl_faktur_pajak' => '2026-11-27',
        'tgl_invoice' => '2026-11-27', 'no_porec' => '980-26-0001174',
        'tgl_terima' => '2026-11-20', 'no_po' => '980-26-0001200', 'tgl_po' => '2026-11-19',
        'qty_pcs' => 15000, 'hargasatuan_sblm_ppn' => 899.20, 'disc' => 0.0,
        'hargatotal_sblm_ppn' => 13487970.0, 'dpp' => 13487970.0, 'ppn' => 1483677.0, 'dpp_lain' => 12363972.5,
        'satuan' => 'PCS', 'type_jual' => 'CREDIT', 'tipe_ppn' => 'PPN', 'company' => 'CAP', 'brand' => 'FORISA',
        'depo' => 'PADMA Gresik 1', 'supplier_id' => '980-CAP-FNP', 'npwp_supplier' => '0017254186415000',
        'alamat_sistem' => 'JL. Raya Pegangsaan Dua No. 12, Jakarta Utara', 'no_telepon' => null,
    ]);
});

it('takes PPN out of the discount', function () {
    // Given: 1.110.000 including PPN, of which 111.000 discount
    $row = petakanInvoice([
        'qty' => '10', 'qty_pcs' => '10', 'harga' => '111000', 'jumlah' => '1110000',
        'diskon' => '111000', 'dpp' => '900000', 'ppn' => '99000',
    ]);

    // Then
    expect($row)->toMatchArray([
        'hargasatuan_sblm_ppn' => 100000.0, 'hargatotal_sblm_ppn' => 1000000.0, 'disc' => 100000.0, 'dpp' => 900000.0,
    ]);
});

it('converts the price to the smallest unit', function () {
    // Given: 2 boxes of 12 for 133.200 each, including PPN
    $row = petakanInvoice([
        'qty' => '2', 'qty_pcs' => '24', 'harga' => '133200', 'jumlah' => '266400', 'dpp' => '240000', 'ppn' => '26400',
    ]);

    // Then
    expect($row['qty_pcs'])->toBe(24)->and($row['hargasatuan_sblm_ppn'])->toBe(10000.0);
});

it('puts NON-PPN products in their own tab, even without a faktur number', function () {
    // When
    $row = petakanInvoice([
        'tipe_ppn' => 'NON-PPN', 'no_faktur' => 'non ppn (garam-ssm)', 'harga' => '1000', 'qty' => '10', 'qty_pcs' => '10',
        'jumlah' => '10000', 'dpp' => '10000', 'ppn' => '0',
    ]);

    // Then: the price is kept as it is
    expect($row)->toMatchArray([
        'kategori' => 'non_ppn', 'catatan_cek' => null, 'hargasatuan_sblm_ppn' => 1000.0, 'dpp_lain' => null,
        'no_fp' => 'non ppn (garam-ssm)', 'kode_jenis_fp' => null,
    ]);
});

it('explains why a faktur has to be checked', function (array $overrides, string $catatan) {
    // When
    $row = petakanInvoice($overrides);

    // Then
    expect($row['kategori'])->toBe('perlu_dicek')->and($row['catatan_cek'])->toBe($catatan);
})->with([
    'not a faktur number' => [['no_faktur' => '9987426840'], 'Nomor faktur tidak standar'],
    'empty number' => [['no_faktur' => ''], 'Nomor faktur kosong'],
    'other year' => [['no_faktur' => '04002500430349379'], 'Tahun di nomor faktur (2025) berbeda dari tanggal faktur (2026)'],
]);

it('puts notes and negative lines in retur_nota', function (array $overrides) {
    // When / Then: the number of a note is never a faktur number, so it is not checked
    expect(petakanInvoice($overrides))->toMatchArray(['kategori' => 'retur_nota', 'catatan_cek' => null]);
})->with([
    'credit note' => [['jenis_dokumen' => 'CNO', 'no_faktur' => '800054767-NES-W40-26', 'qty' => '1', 'qty_pcs' => '1']],
    'debit note' => [['jenis_dokumen' => 'DNO', 'no_faktur' => '800060479']],
    'negative line' => [['qty' => '-5', 'qty_pcs' => '-5', 'no_faktur' => 'nota retur']],
]);

it('fills PT and brand of a note from the supplier', function (string $supplier, ?string $company, ?string $brand) {
    // Given: a note without a product
    $row = petakanInvoice([
        'jenis_dokumen' => 'CNO', 'kode_produk' => '', 'nama_produk' => null, 'tipe_ppn' => null,
        'company_produk' => null, 'brand_produk' => null, 'supplier_id' => $supplier,
    ]);

    // Then
    expect($row)->toMatchArray(['company' => $company, 'brand' => $brand, 'tipe_ppn' => 'PPN', 'kode_produk' => null]);
})->with([
    'with depo prefix' => ['980-CAP-FNP', 'CAP', 'FORISA'],
    'without depo prefix' => ['CAP-FNP', 'CAP', 'FORISA'],
    'PTW is PAD' => ['999-PTW-NES', 'PAD', null],
    'unknown code' => ['BKE', null, null],
]);

it('keeps the value of an untaxed note', function () {
    // Given: Bosnet leaves dpp empty when a note is not taxed
    $row = petakanInvoice([
        'jenis_dokumen' => 'DNO', 'tipe_ppn' => null, 'qty' => '1', 'qty_pcs' => '1',
        'harga' => '102643', 'jumlah' => '102643', 'dpp' => '0', 'ppn' => '0',
    ]);

    // Then
    expect($row)->toMatchArray(['hargatotal_sblm_ppn' => 102643.0, 'dpp' => 0.0, 'ppn' => 0.0, 'tipe_ppn' => 'NON-PPN']);
});

it('normalises NPWP to 16 digits', function (?string $input, ?string $expected) {
    // When / Then
    expect(petakanInvoice(['npwp' => $input])['npwp_supplier'])->toBe($expected);
})->with([
    '15 digits' => ['31.362.768.9-013.000', '0313627689013000'],
    '16 digits' => ['0028309433041000', '0028309433041000'],
    'only zeros' => ['000.000.000.0-000.000', null],
    'empty' => ['', null],
    'null' => [null, null],
]);

it('maps a receipt that has no invoice yet', function () {
    // When
    $row = (new PembelianRowMapper([]))->penerimaan(barisInvoice(['jenis_dokumen' => 'RCV']));

    // Then: the period follows the receipt date and there is no faktur data
    expect($row)->toMatchArray([
        'kategori' => 'belum_faktur', 'jenis_dokumen' => 'RCV', 'tgl_terima' => '2026-11-20', 'catatan_cek' => null,
        'no_ap_invoice' => null, 'no_invoice' => null, 'no_fp' => null, 'tgl_faktur_pajak' => null, 'tgl_invoice' => null,
        'dpp' => 13487970.0,
    ]);
});

it('marks a returned receipt without a note', function () {
    // When
    $row = (new PembelianRowMapper([]))->penerimaan(barisInvoice(['jenis_dokumen' => 'RCV', 'qty' => '-3', 'qty_pcs' => '-3']));

    // Then
    expect($row)->toMatchArray(['kategori' => 'belum_faktur', 'catatan_cek' => 'Retur, belum ada nota']);
});
