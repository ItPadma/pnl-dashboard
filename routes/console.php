<?php

use App\Jobs\PajakKeluaranDetailJob;
use App\Jobs\SyncPajakMasukanJob;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new PajakKeluaranDetailJob)->dailyAt('05:00');
Schedule::job(new SyncPajakMasukanJob)->dailyAt('05:30');
