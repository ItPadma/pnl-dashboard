<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The `status` column was added to the live database by hand, so it is
     * only created where it does not exist yet.
     */
    public function up(): void
    {
        if (Schema::hasColumn('pajak_keluaran_details', 'status')) {
            return;
        }

        Schema::table('pajak_keluaran_details', function (Blueprint $table) {
            $table->string('status', 100)->nullable();
        });
    }

    /**
     * Left empty on purpose: dropping the column would delete data on
     * databases where it existed before this migration.
     */
    public function down(): void {}
};
