<?php

namespace App\Jobs;

use App\Events\UserEvent;
use App\Services\PajakMasukan\PajakMasukanSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Copies purchases from Bosnet: ten days per job, then one job for invoices that
 * were entered late. Each job queues the next, because a queue worker stops or
 * restarts a job that runs longer than 60 to 90 seconds.
 */
class SyncPajakMasukanJob implements ShouldQueue
{
    use Queueable;

    /** Months read again by the daily sync, because invoices arrive weeks after the goods. */
    public const BULAN_HARIAN = 3;

    private const HARI_PER_JOB = 10;

    public int $tries = 1;

    /** Below retry_after in config/queue.php. */
    public int $timeout = 85;

    /**
     * @param  string|null  $from  Y-m-d; without a period the last three months are synced
     * @param  int|null  $userId  User to notify when the sync ends
     * @param  string|null  $awal  Start of the whole period, set by the previous job
     */
    public function __construct(
        public ?string $from = null,
        public ?string $to = null,
        public ?int $userId = null,
        public ?string $awal = null,
    ) {}

    public function handle(PajakMasukanSyncService $service): void
    {
        $from = $this->from
            ? CarbonImmutable::parse($this->from)
            : CarbonImmutable::today()->startOfMonth()->subMonths(self::BULAN_HARIAN);
        $to = $this->to ? CarbonImmutable::parse($this->to) : CarbonImmutable::today();
        $awal = $this->awal ? CarbonImmutable::parse($this->awal) : $from;

        if ($from <= $to) {
            $akhir = $from->addDays(self::HARI_PER_JOB - 1)->min($to);
            $hasil = $service->salin($from, $akhir);
            Log::info('Sync pajak masukan', ['from' => $from->toDateString(), 'to' => $akhir->toDateString(), ...$hasil]);
            self::dispatch($akhir->addDay()->toDateString(), $to->toDateString(), $this->userId, $awal->toDateString());

            return;
        }

        $susulan = $service->salinSusulan($awal, $to);
        Log::info('Sync pajak masukan selesai', ['from' => $awal->toDateString(), 'to' => $to->toDateString(), 'susulan' => $susulan]);
        $this->beritahu('success', "Data {$awal->format('d/m/Y')} - {$to->format('d/m/Y')} selesai ditarik. Klik Filter untuk memuat ulang.");
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Sync pajak masukan gagal', ['from' => $this->from, 'to' => $this->to, 'exception' => $exception]);
        $this->beritahu('error', 'Tarik data berhenti sebelum selesai. Tanggal yang belum ditarik masih memakai data lama; coba lagi atau hubungi IT.');
    }

    private function beritahu(string $tipe, string $pesan): void
    {
        if ($this->userId === null) {
            return;
        }

        try {
            broadcast(new UserEvent($tipe, 'Pajak Masukan', $pesan, $this->userId));
        } catch (Throwable $th) {
            Log::warning('Notifikasi sync pajak masukan gagal dikirim', ['exception' => $th]);
        }
    }
}
