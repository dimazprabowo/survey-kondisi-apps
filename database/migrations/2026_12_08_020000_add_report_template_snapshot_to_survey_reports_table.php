<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot template laporan yang disematkan ke report saat generate.
     * Regenerate biasa tetap memakai snapshot (refresh data saja);
     * tombol "Terapkan" menyalin template efektif terbaru ke snapshot.
     */
    public function up(): void
    {
        Schema::table('survey_reports', function (Blueprint $table) {
            $table->string('report_template_path')->nullable()->after('file_processed_at');
            $table->timestamp('report_template_applied_at')->nullable()->after('report_template_path');
        });
    }

    public function down(): void
    {
        Schema::table('survey_reports', function (Blueprint $table) {
            $table->dropColumn(['report_template_path', 'report_template_applied_at']);
        });
    }
};
