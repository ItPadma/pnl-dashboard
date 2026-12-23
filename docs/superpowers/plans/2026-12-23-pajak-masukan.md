# Pajak Masukan Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fill `pajak_masukan_detail` from Padma_Live and show it on the Pajak Masukan page with five tabs, filters, counters and an Excel export.

**Architecture:** `BosnetPembelianSource` reads raw rows, `PembelianRowMapper` turns them into table rows (including `kategori`), `PajakMasukanSyncService` replaces them ten days at a time, and `PajakMasukanController` serves them.

**Tech Stack:** Laravel 12, SQL Server 2012 (no `STRING_AGG`/`OPENJSON`), Pest on in-memory sqlite, DataTables.

**Spec:** `docs/superpowers/specs/2026-12-23-pajak-masukan-design.md`

## Global Constraints

- Padma_Live is read only. Migrations are not run against the PNL database without separate permission.
- Every query on the table is limited to the user's depos; write actions check `AccessGroup::LEVEL_READ_WRITE` on `reguler-pajak-masukan`.
- At most 2100 bound parameters per statement.
- Tests run on sqlite with only the portable migrations, with `// Given / When / Then` comments.

## Review Focus

- Faktur number typed with a leading apostrophe or punctuation: still recognised.
- Invoice voided after it was synced: disappears on the next sync, and its receipt returns to `belum_faktur`.
- Sync fails halfway: the part being replaced keeps its old rows, and the leftovers never show on the page.
- User limited to one depo asks for another depo by name: gets nothing.
- Same faktur on two invoices, then one is voided: the flag is cleared.

### Task 1: Table columns and model
Files: `database/migrations/2026_12_23_000002_add_pembelian_columns_to_pajak_masukan_detail.php`, `app/Models/PajakMasukanDetail.php`.
- [ ] New columns: `jenis_dokumen, no_item, no_ap_invoice, tgl_invoice, no_po, tgl_po, tgl_terima, no_surat_jalan, company, tipe_ppn, kategori, tgl_acuan, faktur_ganda, catatan_cek`; indexes on (`tgl_acuan`,`kategori`), `no_ap_invoice`, `no_porec`, `no_fp`.

### Task 2: Faktur number
Files: `app/Services/PajakMasukan/NomorFaktur.php`, `tests/Unit/Services/NomorFakturTest.php`.
Produces: `NomorFaktur::parse(?string): NomorFaktur` with `bool $valid, string $nomor, ?string $kodeTransaksi, ?string $status, ?int $tahun`.
- [ ] Tests: 17 digits, 16 digits, apostrophe, two numbers in one field, `POT KLAIM`, empty, 17 digits starting with 99.

### Task 3: Row mapping and category
Files: `app/Services/PajakMasukan/PembelianRowMapper.php`, `tests/Unit/Services/PembelianRowMapperTest.php`.
Produces: `invoice(object $raw): array`, `penerimaan(object $raw): array`.
- [ ] Tests: each category, price without PPN, NPWP padding to 16 digits, PT from supplier code, untaxed nota.

### Task 4: Sync
Files: `BosnetPembelianSource.php`, `PajakMasukanSyncService.php`, `app/Jobs/SyncPajakMasukanJob.php`, `routes/console.php`, `tests/Feature/PajakMasukanSyncTest.php`.
Produces: `salin(CarbonImmutable $from, CarbonImmutable $to): array{invoice:int, penerimaan:int}` and `salinSusulan($from, $to): int`; `SyncPajakMasukanJob` queues itself for the next part.
- [ ] Tests: the Review Focus cases plus late invoices and running twice.

### Task 5: Endpoints and export
Files: `app/Http/Controllers/PNL/PajakMasukanController.php`, `app/Exports/PajakMasukanExport.php` (plain XMLWriter: Laravel Excel keeps every cell in memory), `routes/web.php`, `tests/Feature/PajakMasukanPageTest.php`.
- [ ] Tests: filters, depo scope, counters, invalid input, sync permission, export content.

### Task 6: Page
Files: `resources/views/pnl/reguler/pajak-masukan/index.blade.php`, `script.blade.php`.
- [ ] One table definition for all five tabs. Verify in a browser against a scratch database filled from Padma_Live.
