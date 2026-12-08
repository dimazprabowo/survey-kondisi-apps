<?php

namespace App\Models;

use App\Enums\FileStatus;
use App\Traits\Blameable;
use App\Traits\HasEncryptedRouteKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class SurveyTemplate extends Model
{
    use Blameable, HasEncryptedRouteKey, HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'name',
        'code',
        'description',
        'is_active',
        'is_default',
        'created_by',
        'report_template_path',
        'report_template_name',
        'report_template_size',
        'report_template_status',
        'report_template_error',
        'report_template_processed_at',
        'structure_updated_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'report_template_status' => FileStatus::class,
        'report_template_processed_at' => 'datetime',
        'structure_updated_at' => 'datetime',
    ];

    public function categories(): HasMany
    {
        return $this->hasMany(SurveyCategory::class)->orderBy('order_num');
    }

    public function surveys(): HasMany
    {
        return $this->hasMany(Survey::class);
    }

    /**
     * Template punya file laporan Word custom yang siap dipakai generate.
     * Keberadaan file di storage diverifikasi di Service/DocxBuilder, bukan
     * di sini — method ini aman dipanggil per baris list (tanpa hit disk/S3
     * per record).
     */
    public function hasReportTemplate(): bool
    {
        return filled($this->report_template_path)
            && $this->report_template_status === FileStatus::Completed;
    }

    public function reportTemplateProcessing(): bool
    {
        return $this->report_template_status === FileStatus::Processing;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeDefault($query)
    {
        return $query->where('is_default', true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'code', 'description', 'is_active', 'is_default', 'report_template_name', 'report_template_status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('survey_template');
    }
}
