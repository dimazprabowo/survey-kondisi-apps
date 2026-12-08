<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Template laporan Word custom per folder survey — menimpa template milik
     * form template untuk seluruh survey di dalam folder tersebut.
     */
    public function up(): void
    {
        Schema::table('survey_folders', function (Blueprint $table) {
            $table->string('report_template_path')->nullable()->after('created_by');
            $table->string('report_template_name')->nullable();
            $table->unsignedBigInteger('report_template_size')->nullable();
            $table->enum('report_template_status', ['processing', 'completed', 'failed'])->nullable();
            $table->text('report_template_error')->nullable();
            $table->timestamp('report_template_processed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('survey_folders', function (Blueprint $table) {
            $table->dropColumn([
                'report_template_path',
                'report_template_name',
                'report_template_size',
                'report_template_status',
                'report_template_error',
                'report_template_processed_at',
            ]);
        });
    }
};
