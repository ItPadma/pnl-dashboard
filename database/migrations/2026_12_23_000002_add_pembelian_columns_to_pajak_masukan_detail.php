<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'jenis_dokumen', 'no_item', 'no_ap_invoice', 'tgl_invoice', 'no_po', 'tgl_po', 'tgl_terima',
        'no_surat_jalan', 'company', 'tipe_ppn', 'kategori', 'tgl_acuan', 'faktur_ganda', 'catatan_cek',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('pajak_masukan_detail', function (Blueprint $table) {
            // Origin of the row in Bosnet: ITM, CNO, DNO (AP invoice) or RCV (receipt without invoice)
            $table->string('jenis_dokumen', 10)->nullable();
            $table->integer('no_item')->nullable();
            $table->string('no_ap_invoice', 50)->nullable();
            $table->date('tgl_invoice')->nullable();
            $table->string('no_po', 50)->nullable();
            $table->date('tgl_po')->nullable();
            $table->date('tgl_terima')->nullable();
            $table->string('no_surat_jalan', 50)->nullable();
            $table->string('company', 50)->nullable();
            $table->string('tipe_ppn', 50)->nullable();
            // Tab the row belongs to, and the date the period filter works on
            $table->string('kategori', 20)->nullable();
            $table->date('tgl_acuan')->nullable();
            $table->boolean('faktur_ganda')->default(false);
            $table->string('catatan_cek', 255)->nullable();

            $table->index(['tgl_acuan', 'kategori'], 'ix_pmd_acuan_kategori');
            $table->index('no_ap_invoice', 'ix_pmd_no_ap_invoice');
            $table->index('no_porec', 'ix_pmd_no_porec');
            $table->index('no_fp', 'ix_pmd_no_fp');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pajak_masukan_detail', function (Blueprint $table) {
            $table->dropIndex('ix_pmd_acuan_kategori');
            $table->dropIndex('ix_pmd_no_ap_invoice');
            $table->dropIndex('ix_pmd_no_porec');
            $table->dropIndex('ix_pmd_no_fp');
        });

        Schema::table('pajak_masukan_detail', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
