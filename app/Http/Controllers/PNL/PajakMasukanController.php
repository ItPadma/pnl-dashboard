<?php

namespace App\Http\Controllers\PNL;

use App\Exports\PajakMasukanExport;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Utilities\LogController;
use App\Jobs\SyncPajakMasukanJob;
use App\Models\AccessGroup;
use App\Models\PajakMasukanDetail;
use App\Services\MasterDataCacheService;
use App\Services\PajakMasukan\PembelianFilter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Purchases and their tax invoices, copied from Bosnet by PajakMasukanSyncService.
 */
class PajakMasukanController extends Controller
{
    private const SLUG = 'reguler-pajak-masukan';

    private const MAKS_BULAN_TARIK = 6;

    public function __construct(private readonly MasterDataCacheService $cacheService) {}

    public function index(): View
    {
        return view('pnl.reguler.pajak-masukan.index', [
            'kategori' => PajakMasukanDetail::KATEGORI,
            'kolom' => PajakMasukanDetail::KOLOM,
            'bolehTarik' => $this->bolehTulis(),
        ]);
    }

    /**
     * Rows of one tab for DataTables.
     */
    public function data(Request $request): JsonResponse
    {
        $request->validate([
            'kategori' => ['required', Rule::in(array_keys(PajakMasukanDetail::KATEGORI))],
            'start' => 'nullable|integer|min:0',
            'length' => 'nullable|integer|min:1|max:500',
        ]);
        $query = $this->filter($request)->query($request->input('kategori'));
        $total = $query->count();

        $kolom = $request->input('columns.'.$request->integer('order.0.column').'.data');
        // keterangan is composed in PHP, so it has no column to sort on
        $bisaDiurutkan = array_diff(array_keys(PajakMasukanDetail::KOLOM), ['keterangan']);

        $baris = $query
            ->orderBy(
                in_array($kolom, $bisaDiurutkan, true) ? $kolom : 'tgl_acuan',
                $request->input('order.0.dir') === 'desc' ? 'desc' : 'asc',
            )
            ->orderBy('id')
            ->skip($request->integer('start'))
            ->take($request->integer('length', 50))
            ->get()
            ->append('keterangan');

        return response()->json([
            'draw' => $request->integer('draw'),
            'iTotalRecords' => $total,
            'iTotalDisplayRecords' => $total,
            'aaData' => $baris,
            'status' => true,
        ]);
    }

    /**
     * Number of rows per tab.
     */
    public function count(Request $request): JsonResponse
    {
        $jumlah = $this->filter($request)->query()
            ->groupBy('kategori')
            ->pluck(DB::raw('COUNT(*) AS jumlah'), 'kategori');

        return response()->json([
            'status' => true,
            'data' => array_map(
                fn (string $kategori) => (int) ($jumlah[$kategori] ?? 0),
                array_combine(array_keys(PajakMasukanDetail::KATEGORI), array_keys(PajakMasukanDetail::KATEGORI)),
            ),
        ]);
    }

    /**
     * Filter options that occur in the data. The master tables miss several
     * brands and depos that do have purchases.
     */
    public function options(Request $request): JsonResponse
    {
        $request->merge(['periode' => '01/01/2000 - 01/01/2000']);
        $filter = $this->filter($request);
        $pilihan = fn (string $kolom) => $filter->queryDepoUser()
            ->whereNotNull($kolom)->distinct()->orderBy($kolom)->pluck($kolom);
        $terakhir = PajakMasukanDetail::terbit()->max('created_at');

        return response()->json([
            'status' => true,
            'data' => [
                'pt' => $pilihan('company'),
                'brand' => $pilihan('brand'),
                'depo' => $pilihan('depo'),
                'terakhir_ditarik' => $terakhir ? CarbonImmutable::parse($terakhir)->format('d/m/Y H:i') : null,
            ],
        ]);
    }

    /**
     * Queue a new copy of the chosen period from Bosnet.
     */
    public function sync(Request $request): JsonResponse
    {
        abort_unless($this->bolehTulis(), 403, 'Anda tidak punya hak untuk menarik data.');

        $filter = $this->filter($request);
        if ($filter->from->addMonths(self::MAKS_BULAN_TARIK) <= $filter->to) {
            throw ValidationException::withMessages([
                'periode' => 'Sekali tarik paling lama '.self::MAKS_BULAN_TARIK.' bulan.',
            ]);
        }

        SyncPajakMasukanJob::dispatch($filter->from->toDateString(), $filter->to->toDateString(), Auth::id());
        LogController::createLog(
            Auth::id(),
            'Tarik data Pajak Masukan',
            'sync',
            "{$filter->from->toDateString()} - {$filter->to->toDateString()}",
            'pajak_masukan_detail',
            'info',
            $request,
        );

        return response()->json([
            'status' => true,
            'message' => 'Data sedang ditarik di latar belakang. Notifikasi muncul setelah selesai.',
        ], 202);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $request->validate(['kategori' => ['required', Rule::in(['all', ...array_keys(PajakMasukanDetail::KATEGORI)])]]);
        $filter = $this->filter($request);
        $kategori = $request->input('kategori');

        // Several months take longer than the default 30 seconds
        set_time_limit(300);
        $export = new PajakMasukanExport($filter, $kategori === 'all' ? array_keys(PajakMasukanDetail::KATEGORI) : [$kategori]);

        return response()->download(
            $export->simpan(),
            "pajak_masukan_{$kategori}_{$filter->from->format('Ymd')}-{$filter->to->format('Ymd')}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        )->deleteFileAfterSend();
    }

    private function filter(Request $request): PembelianFilter
    {
        return PembelianFilter::fromRequest($request, $this->cacheService);
    }

    private function bolehTulis(): bool
    {
        return Auth::user()->canAccessMenu(self::SLUG, AccessGroup::LEVEL_READ_WRITE);
    }
}
