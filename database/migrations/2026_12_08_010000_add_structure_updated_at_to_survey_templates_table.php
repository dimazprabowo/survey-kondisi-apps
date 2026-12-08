<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Penanda waktu perubahan struktur (kategori/sub/grup/item) — dipakai
     * untuk mendeteksi snapshot surveys.structure yang lebih tua dari
     * template sumber. updated_at tidak bisa dipakai karena ikut berubah
     * saat rename / upload template laporan.
     */
    public function up(): void
    {
        Schema::table('survey_templates', function (Blueprint $table) {
            $table->timestamp('structure_updated_at')->nullable()->after('report_template_processed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('survey_templates', function (Blueprint $table) {
            $table->dropColumn('structure_updated_at');
        });
    }
};
