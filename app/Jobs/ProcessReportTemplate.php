<?php

namespace App\Jobs;

use App\Enums\FileStatus;
use App\Events\ReportTemplateProcessed;
use App\Models\SurveyFolder;
use App\Models\SurveyTemplate;
use App\Services\FileStorageService;
use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pindahkan template laporan Word hasil upload dari temp ke storage permanen.
 * Owner bisa SurveyTemplate (per form) atau SurveyFolder (per folder —
 * menimpa template form). File custom lama baru dihapus setelah file baru
 * berhasil disimpan.
 */
class ProcessReportTemplate implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(
        public int $templateId,
        public string $tempPath,
        public string $originalName,
        public ?int $userId = null,
        public ?string $ownerClass = null,
    ) {}

    /**
     * Class model pemilik template — default SurveyTemplate agar payload job
     * lama tetap resolve. Whitelist dua model yang punya kolom
     * report_template_*.
     */
    protected function ownerModelClass(): string
    {
        return $this->ownerClass === SurveyFolder::class
            ? SurveyFolder::class
            : SurveyTemplate::class;
    }

    protected function owner(): SurveyFolder|SurveyTemplate|null
    {
        $class = $this->ownerModelClass();

        return $class::find($this->templateId);
    }

    public function handle(FileStorageService $storage): void
    {
        $template = $this->owner();
        if (! $template) {
            $storage->deleteTemp($this->tempPath);

            return;
        }

        // Upload dibatalkan (template dihapus) sebelum job sempat jalan.
        if ($template->report_template_status !== FileStatus::Processing) {
            $storage->deleteTemp($this->tempPath);

            return;
        }

        try {
            $stored = $storage->moveFromTemp(
                $this->tempPath,
                $this->originalName,
                'report-templates',
                [$template->name],
                'template-laporan-'.Str::slug($template->name)
            );

            $oldPath = $template->report_template_path;
            $template->update([
                'report_template_path' => $stored['path'],
                'report_template_name' => $stored['name'],
                'report_template_size' => $stored['size'],
                'report_template_status' => FileStatus::Completed,
                'report_template_error' => null,
                'report_template_processed_at' => now(),
            ]);

            if ($oldPath && $oldPath !== $stored['path']) {
                $storage->delete($oldPath);
            }

            ReportTemplateProcessed::dispatch(
                $template->id,
                $this->ownerModelClass(),
                $template->name,
                FileStatus::Completed->value,
                null,
                $this->userId
            );

            if ($this->userId) {
                NotificationService::send(
                    $this->userId,
                    'Template Laporan Siap',
                    "Template laporan {$template->name} berhasil diupload dan akan dipakai saat generate DOCX berikutnya.",
                    'success'
                );
            }
        } catch (Throwable $e) {
            Log::error('Gagal memproses template laporan', [
                'owner_class' => $this->ownerModelClass(),
                'owner_id' => $this->templateId,
                'error' => $e->getMessage(),
            ]);
            $template->update([
                'report_template_status' => FileStatus::Failed,
                'report_template_error' => $e->getMessage(),
            ]);

            ReportTemplateProcessed::dispatch(
                $template->id,
                $this->ownerModelClass(),
                $template->name,
                FileStatus::Failed->value,
                $e->getMessage(),
                $this->userId
            );

            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        app(FileStorageService::class)->deleteTemp($this->tempPath);
        $class = $this->ownerModelClass();
        $owner = $class::find($this->templateId);
        $class::whereKey($this->templateId)->update([
            'report_template_status' => FileStatus::Failed,
            'report_template_error' => $e->getMessage(),
        ]);

        ReportTemplateProcessed::dispatch(
            $this->templateId,
            $class,
            $owner?->name ?? 'template',
            FileStatus::Failed->value,
            $e->getMessage(),
            $this->userId
        );

        if ($this->userId) {
            NotificationService::send(
                $this->userId,
                'Template Laporan Gagal',
                'Upload template laporan gagal diproses. Silakan coba upload ulang.',
                'danger'
            );
        }
    }
}
