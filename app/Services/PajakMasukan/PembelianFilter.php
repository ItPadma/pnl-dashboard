<?php

namespace App\Services\PajakMasukan;

use App\Models\PajakMasukanDetail;
use App\Services\MasterDataCacheService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Filters of the Pajak Masukan page. The table, the counters and the export
 * all go through this class, so they always agree and never leave the depos
 * of the user.
 */
final readonly class PembelianFilter
{
    private const KOLOM_PENCARIAN = [
        'no_invoice', 'no_ap_invoice', 'no_fp', 'no_po', 'no_porec', 'no_surat_jalan',
        'kode_produk', 'nama_produk', 'nama_supplier_sistem', 'npwp_supplier',
    ];

    /**
     * @param  array<int, string>  $pt  Empty means all, also for brand and depo
     * @param  array<int, string>  $brand
     * @param  array<int, string>  $depo  Depo names
     * @param  array<int, string>|null  $depoUser  Depo names the user may see; null means all
     */
    private function __construct(
        public ?CarbonImmutable $from,
        public ?CarbonImmutable $to,
        private array $pt,
        private array $brand,
        private array $depo,
        private ?array $depoUser,
        private string $cari,
    ) {}

    public static function fromRequest(Request $request, MasterDataCacheService $cache): self
    {
        $request->validate([
            'pt' => 'nullable|array', 'pt.*' => 'nullable|string',
            'brand' => 'nullable|array', 'brand.*' => 'nullable|string',
            'depo' => 'nullable|array', 'depo.*' => 'nullable|string',
            'search.value' => 'nullable|string|max:100',
        ]);
        [$from, $to] = self::periode($request->input('periode'));
        $kodeDepo = getLoggedInUserInfo()?->depo ?? [];

        return new self(
            $from,
            $to,
            self::pilihan($request->input('pt')),
            self::pilihan($request->input('brand')),
            self::pilihan($request->input('depo')),
            in_array('all', $kodeDepo, true) ? null : $cache->getDepoNamesByCodes($kodeDepo),
            trim((string) $request->input('search.value')),
        );
    }

    /**
     * Rows within the depos of the user, without the other filters.
     */
    public function queryDepoUser(): Builder
    {
        return PajakMasukanDetail::terbit()
            ->when($this->depoUser !== null, fn (Builder $q) => $q->whereIn('depo', $this->depoUser));
    }

    public function query(?string $kategori = null): Builder
    {
        return $this->queryDepoUser()
            ->whereBetween('tgl_acuan', [$this->from->toDateString(), $this->to->toDateString()])
            ->when($kategori, fn (Builder $q) => $q->where('kategori', $kategori))
            ->when($this->pt, fn (Builder $q) => $q->whereIn('company', $this->pt))
            ->when($this->brand, fn (Builder $q) => $q->whereIn('brand', $this->brand))
            ->when($this->depo, fn (Builder $q) => $q->whereIn('depo', $this->depo))
            ->when($this->cari !== '', fn (Builder $q) => $q->where(function (Builder $cari) {
                $pola = '%'.str_replace(['!', '%', '_', '['], ['!!', '!%', '!_', '!['], $this->cari).'%';
                foreach (self::KOLOM_PENCARIAN as $kolom) {
                    $cari->orWhereRaw("{$kolom} LIKE ? ESCAPE '!'", [$pola]);
                }
            }));
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     *
     * @throws ValidationException
     */
    private static function periode(mixed $periode): array
    {
        $bagian = is_string($periode) ? explode(' - ', $periode) : [];
        $tanggal = array_map(function (string $teks) {
            $hasil = \DateTimeImmutable::createFromFormat('!d/m/Y', $teks);

            // createFromFormat turns 31/02 into 03/03
            return $hasil && $hasil->format('d/m/Y') === $teks ? CarbonImmutable::instance($hasil) : null;
        }, $bagian);

        if (count($tanggal) !== 2 || in_array(null, $tanggal, true) || $tanggal[0] > $tanggal[1]) {
            throw ValidationException::withMessages(['periode' => 'Periode harus berformat dd/mm/yyyy - dd/mm/yyyy.']);
        }

        return $tanggal;
    }

    /**
     * @return array<int, string>
     */
    private static function pilihan(?array $nilai): array
    {
        $nilai = array_values(array_filter($nilai ?? [], fn ($v) => $v !== null && $v !== ''));

        return in_array('all', $nilai, true) ? [] : $nilai;
    }
}
