# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

General conventions, code style, and setup commands live in AGENTS.md:

@AGENTS.md

Where this file and AGENTS.md disagree (tests, frontend), this file is the verified one. `README.md` is the stock Laravel readme.

## Commands

```bash
composer run dev                 # server + queue listener + Vite; does NOT start Reverb
php artisan reverb:start         # needed for toast notifications / progress updates
composer test                    # clears cached config, then runs the whole suite
php artisan config:clear && php artisan test --filter "stores reporting month"   # single test
./vendor/bin/pint path/to/File.php    # format only files you touch; the repo as a whole is not Pint-clean
```

`DatabaseSeeder` only runs `MasterPkpSeeder`. Run `UserSeeder`, `AccessGroupSeeder` and `MenuSeeder` explicitly with `db:seed --class=`.

`.env.example` is missing keys the code needs: `JWT_SECRET` (`php artisan jwt:secret`), `REVERB_*`, `CORETAX_ID`/`CORETAX_PASS`, `DB_RDW_252_*`.

## Tests: read before running

- Never run tests with a cached config. `phpunit.xml` overrides are ignored then, and `RefreshDatabase` would wipe the configured SQL Server database.
- `phpunit.xml` selects in-memory sqlite, but every `RefreshDatabase` test currently fails during migration, for two reasons (`PajakSchemaConsistencyTest` avoids this by running only selected migrations):
  1. The `2025_12_24_*` menu/access-group migrations hardcode `Schema::connection('sqlsrv')`, so they open a SQL Server connection (slow ODBC timeouts when unreachable).
  2. The two `*nik_digits*` migrations run T-SQL with no driver guard. Newer migrations use `if (DB::getDriverName() !== 'sqlsrv') return;`; follow that pattern.
- Even with those bypassed there are other failures: missing `use` imports in `PajakKeluaranExportTest`, the cache tests needing the phpredis extension and a live Redis, and `ExampleTest` expecting 200 where `/` redirects to login. Compare against a baseline before blaming your change.
- Queries using `LEN`, `ISNULL` or `nik_digits` cannot run on sqlite.
- `MasterKabupatenKota` and the other region models use the `rdw_252` connection, which `phpunit.xml` does not override. `config/database.php` falls back to real internal hosts when env vars are unset, so set `DB_RDW_252_HOST` and `DB_LIVE_HOST` to something local when testing.

## Architecture

### Domain vocabulary
Pajak keluaran = output tax, pajak masukan = input tax, PKP / NPKP = VAT-registered / non-registered customer, retur = return, depo = branch, PT = company (column `company`), masa pajak = reporting period, CoreTax = the government tax portal. UI text, log messages and many comments are in Indonesian.

### Database connections
SQL Server is the real target, and raw T-SQL is common.
- `sqlsrv`: the app database (default)
- `bosnet_live`: the ERP that sales data comes from
- `rdw_252`: region reference data used to validate NIK prefixes

### Pajak keluaran is the core of the app
Everything revolves around `pajak_keluaran_details`, one row per invoice + DO + product. A row's category ("tipe") is not stored. It is derived at query time and shown as nine tabs: `pkp`, `pkpnppn`, `npkp`, `npkpnppn`, `retur`, `nonstandar`, `pembatalan`, `koreksi`, `pending`.

- Automatic (`has_moved = 'n'`): from `tipe_ppn`, the sign of `qty_pcs`, `hargatotal_sblm_ppn` with a -1,000,000 threshold, whether `customer_id` is an active `master_pkp` row, and NIK validity (`scopeStandardNik`, on the computed column `nik_digits`).
- Manual (`has_moved = 'y'`): `moved_to` wins. `pembatalan`, `koreksi` and `pending` exist only this way.
- `nonstandar` is the catch-all: moved there manually, bad NIK, or matching no other category.

**These rules are duplicated and must be changed together:**
- `RegulerController::applyFilters` (tables) and `applyTipeCountConditions` (counters)
- `BuildsPajakKeluaranQuery::applySingleTipeCondition` (all exports)
- `applyNonStandarScope` and `nonStandarFallbackConditionSql`, in both the controller and the trait
- `RegulerController::buildNonStandarReason` / `isNonStandarFallback` (the PHP version, for the reason column)
- `NettInvoiceController` (its own retur and NPKP conditions)

The category cannot be a computed column: it depends on `master_pkp`, and SQL Server rejects subqueries in computed columns.

PKP customer IDs are inlined into raw SQL with `escapeSqlIdList()` on purpose: binding them exceeds SQL Server's 2100-parameter limit. Do not turn these back into `whereIn`.

Row lifecycle: `is_checked` (user selected it) then `is_downloaded` (set by the export's `markAsDownloaded()`, called by the controller right after building the file). Exporting therefore changes data, and downloaded rows drop out of nett-invoice.

### Two parallel pajak keluaran screens
| | `pajak-keluaran` | `pajak-keluaran-db` |
|---|---|---|
| Table rows | one per product | grouped by invoice (`grouped=true`) |
| Data / export methods | `dtPKGetData` / `download` | `dtPKDbGetData` / `downloadDb` |
| Excel output | raw columns, one sheet per tipe when several are selected | CoreTax import template (`Faktur` + `DetailFaktur` sheets) |
| View scripts | `*-script.blade.php` | `*-script-db.blade.php` |

Each tab has its own near-identical script partial, so a table change usually means editing nine partials per screen. Both screens are gated by the `reguler-pajak-keluaran` slug.

The "Type Pajak" column shows `tipe_ppn`. The similarly named `type_pajak` column is always 0. On the grouped screen an invoice can hold both values (`PPN, NON-PPN`).

### Nett invoice
`NettInvoiceController::processNett` offsets retur invoices (oldest first) against NPKP invoices. `nett_invoice_headers` holds the NPKP side, `nett_invoice_details` the retur side, and `nett_invoice_histories` each pairing. A partly used retur keeps its `remaining_value` and can be reused; 0 means fully used. The reporting month comes from the end date of the period: day 15 or earlier counts as the previous month. An NPKP invoice can be netted once per reporting month.

### Getting data in
- `PajakKeluaranDetailJob` (scheduled daily at 05:00) is the only pajak keluaran sync wired up in PHP. It passes `DB::select` rows (`stdClass`) to `create()`, which throws a `TypeError` that the job catches and only logs, so check the logs before assuming it works.
- `PajakKeluaranDetail::getFromLive()` has no callers.
- The set-based procedures in `database/stored_pocedures/` (sic) are not called from PHP. See the README there.

### Pajak masukan
`pajak_masukan_detail` holds one row per purchased product, copied from Bosnet by `SyncPajakMasukanJob` (daily at 05:30 for the last three months, or with the button on the page). Unlike pajak keluaran, the tab (`kategori`) is stored: `PembelianRowMapper` decides it during the sync, so a rule change needs a new sync.

- PO -> receipt -> AP invoice; the faktur number exists only on the AP invoice (`BOS_AP_FApInvoice.szFakturPajakId`). A receipt without an AP invoice goes to `belum_faktur`.
- The job copies ten days and queues itself for the next ten. New rows have no `tgl_acuan` until the copy is complete, so every query for users must start from `PajakMasukanDetail::terbit()` (`PembelianFilter` does).
- `pajak_masukan_coretax` is not compared with these rows yet.

### Access control: three separate layers
1. **Login**: `AuthnCheck` restores the session from the `auth_token` JWT cookie. It is applied per route, not globally. It also replaces the session on every request, so endpoints that a page calls in parallel must rely on `menu.access` alone; with `AuthnCheck` they fail with 419.
2. **Menu**: `menu.access:<slug>` only requires READ. Write actions must also check `canAccessMenu($slug, AccessGroup::LEVEL_READ_WRITE)` in the controller, and in Blade to hide buttons. The level is the highest across the user's active groups, using the per-user custom level if set. `role = 'superuser'` bypasses groups.
3. **Depo**: `users.depo` holds pipe-delimited codes or `all`, but `pajak_keluaran_details.depo` holds names. Translate with `MasterDataCacheService::getDepoNamesByCodes()`, and scope every new query on this table (see `buildScopedPajakKeluaranQuery`, `applyDepoFilterWithAccessGuard`).

A slug with no row in `menus` returns 403 for everyone, superusers included. `MenuSeeder` lacks `reguler-nett-invoice`, `master-data-referensi`, `coretax-scraping` and `utilities-mail-sender`. The sidebar is also built from this table, so a new page needs a route, a slug and a menu row.

### Frontend
Pages do not use Vite or Tailwind: no view contains `@vite`. The UI is the Kaiadmin Bootstrap theme with jQuery, DataTables, Select2 and toastr, served from `public/assets`, with page JavaScript inline in Blade partials. Editing `resources/js` or `resources/css` has no visible effect. Echo is set up inline in `layouts/master.blade.php`.

DataTables endpoints return the legacy keys `iTotalRecords`, `iTotalDisplayRecords` and `aaData`. Period filters are strings: `dd/mm/yyyy - dd/mm/yyyy`.

### Caching, notifications, scraping
- `MasterDataCacheService` always uses the `redis` store, whatever `CACHE_STORE` or its constructor argument says, and falls back to the database on error. `MasterDataObserver` clears it on Eloquent events only, so bulk or raw updates leave it stale.
- `UserEvent` takes a user **ID** as its last argument. Passing `Auth::user()`, as `NettInvoiceController` does in its error handlers, throws a `TypeError` that hides the original error. Broadcast events are queued, so they need a queue worker as well as Reverb.
- CoreTax scraping (`ScrapingJob*`) drives Chrome through Selenium at `localhost:4444` and waits for the user to solve a captcha. The chain stops after step 2; the later steps are unfinished.
- The non-reguler pages are static views with no backend.

## Conventions from `.agent/rules`
- Commits and PRs: Conventional Commits prefix, English imperative summary of about 50 characters, bulleted body. PR bodies need Overview, Changes and Test Content sections.
- Tests: list the cases first (normal, error, boundary), include at least as many failure cases as normal ones, and mark each test with `// Given`, `// When`, `// Then` comments.
