<?php

namespace App\Models;

use App\Enums\FileStatus;
use App\Traits\Blameable;
use App\Traits\HasEncryptedRouteKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class SurveyFolder extends Model
{
    use Blameable, HasEncryptedRouteKey, LogsActivity;

    protected $fillable = [
        'name',
        'created_by',
        'report_template_path',
        'report_template_name',
        'report_template_size',
        'report_template_status',
        'report_template_error',
        'report_template_processed_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'report_template_status' => FileStatus::class,
        'report_template_processed_at' => 'datetime',
    ];

    public function surveys(): HasMany
    {
        return $this->hasMany(Survey::class);
    }

    public function hasReportTemplate(): bool
    {
        return filled($this->report_template_path)
            && $this->report_template_status === FileStatus::Completed;
    }

    public function reportTemplateProcessing(): bool
    {
        return $this->report_template_status === FileStatus::Processing;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'report_template_name', 'report_template_status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('survey_folder');
    }
}
