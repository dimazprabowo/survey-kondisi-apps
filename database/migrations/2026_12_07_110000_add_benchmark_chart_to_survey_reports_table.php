<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('survey_reports', function (Blueprint $table) {
            // Grafik benchmark (umur kapal vs CAP rating) yang digenerate
            // terpisah oleh user — tersimpan sebagai file agar bisa diunduh
            // dan dipakai ulang saat generate DOCX. include_benchmark_chart
            // menentukan apakah placeholder ${benchmark_chart} di template
            // diisi gambar atau dikosongkan.
            $table->string('benchmark_chart_path')->nullable()->after('edited_by');
            $table->string('benchmark_chart_name')->nullable();
            $table->unsignedBigInteger('benchmark_chart_size')->nullable();
            $table->timestamp('benchmark_chart_generated_at')->nullable();
            $table->boolean('include_benchmark_chart')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('survey_reports', function (Blueprint $table) {
            $table->dropColumn([
                'benchmark_chart_path',
                'benchmark_chart_name',
                'benchmark_chart_size',
                'benchmark_chart_generated_at',
                'include_benchmark_chart',
            ]);
        });
    }
};
