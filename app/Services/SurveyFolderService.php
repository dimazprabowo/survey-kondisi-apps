<?php

namespace App\Services;

use App\Enums\FileStatus;
use App\Jobs\ProcessReportTemplate;
use App\Models\Survey;
use App\Models\SurveyFolder;
use App\Traits\HasDynamicLike;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SurveyFolderService
{
    use HasDynamicLike;

    public function __construct(protected SurveyService $surveys = new SurveyService) {}

    /**
     * Daftar folder + jumlah survey di dalamnya, untuk strip folder di index.
     * Saat ada kriteria aktif (search/status/template/kapal): folder tampil bila
     * namanya cocok dengan search ATAU berisi survey yang memenuhi semua
     * kriteria (matched_surveys_count = jumlah hasil di dalam folder tsb,
     * pakai predicate filter yang sama dengan list survey). Tanpa search,
     * kecocokan nama folder tidak relevan — folder hanya tampil bila punya
     * survey yang cocok.
     */
    public function getFolders(?string $search = null, ?string $statusFilter = null, ?int $templateId = null, ?int $shipId = null): Collection
    {
        $hasCriteria = $search || ($statusFilter !== null && $statusFilter !== '') || $templateId || $shipId;
        $query = SurveyFolder::withCount('surveys')->orderBy('name');

        if ($hasCriteria) {
            $operator = $this->getLikeOperator();
            $match = fn ($sq) => $this->surveys->applyFilters($sq, $search, $statusFilter, $templateId, $shipId);
            $query
                ->where(function ($q) use ($search, $operator, $match) {
                    if ($search) {
                        $q->where('name', $operator, "%{$search}%")
                            ->orWhereHas('surveys', $match);
                    } else {
                        $q->whereHas('surveys', $match);
                    }
                })
                ->withCount(['surveys as matched_surveys_count' => $match]);
        }

        return $query->get();
    }

    public function create(array $data): SurveyFolder
    {
        return SurveyFolder::create([
            'name' => trim($data['name']),
            'created_by' => auth()->id(),
        ]);
    }

    public function update(SurveyFolder $folder, array $data): SurveyFolder
    {
        $folder->update(['name' => trim($data['name'])]);

        return $folder->fresh();
    }

    /**
     * Folder hanya bisa dihapus jika kosong — survey di dalamnya harus
     * dipindahkan keluar dulu (data survey tidak ikut terhapus diam-diam).
     */
    public function delete(SurveyFolder $folder): void
    {
        if ($folder->surveys()->exists()) {
            throw new \RuntimeException('Folder tidak dapat dihapus karena masih berisi survey. Pindahkan survey keluar folder terlebih dahulu.');
        }

        // File template laporan custom ikut dibersihkan agar tidak orphan.
        app(FileStorageService::class)->delete($folder->report_template_path);

        $folder->delete();
    }

    /**
     * Antre upload template laporan Word custom milik folder. File dipindah
     * dari temp oleh job; record langsung bertanda processing.
     */
    public function requestReportTemplateUpload(SurveyFolder $folder, UploadedFile $file, ?int $userId = null): void
    {
        $storage = app(FileStorageService::class);
        $temp = $storage->storeTemp($file, 'report-templates');

        try {
            DB::transaction(function () use ($folder, $temp, $userId) {
                $folder->update([
                    'report_template_name' => $temp['original_name'],
                    'report_template_status' => FileStatus::Processing,
                    'report_template_error' => null,
                ]);

                ProcessReportTemplate::dispatch($folder->id, $temp['path'], $temp['original_name'], $userId, SurveyFolder::class);
            });
        } catch (\Throwable $e) {
            $storage->deleteTemp($temp['path']);
            throw $e;
        }
    }

    /**
     * Hapus template laporan custom folder — generate laporan kembali
     * memakai template milik form template / default bawaan sistem.
     */
    public function deleteReportTemplate(SurveyFolder $folder): void
    {
        DB::transaction(function () use ($folder) {
            app(FileStorageService::class)->delete($folder->report_template_path);
            $folder->update([
                'report_template_path' => null,
                'report_template_name' => null,
                'report_template_size' => null,
                'report_template_status' => null,
                'report_template_error' => null,
                'report_template_processed_at' => null,
            ]);
        });
    }

    /**
     * Tandai upload "processing" yang tidak pernah selesai (worker mati /
     * job hilang) sebagai gagal, agar status tidak menggantung permanen.
     */
    public function failStaleReportTemplateUploads(int $minutes = 10): void
    {
        SurveyFolder::where('report_template_status', FileStatus::Processing)
            ->where('updated_at', '<', now()->subMinutes($minutes))
            ->update([
                'report_template_status' => FileStatus::Failed,
                'report_template_error' => 'Proses upload terputus — silakan upload ulang.',
            ]);
    }

    public function downloadReportTemplate(SurveyFolder $folder)
    {
        $storage = app(FileStorageService::class);
        if (! $folder->hasReportTemplate() || ! $storage->exists($folder->report_template_path)) {
            return null;
        }

        return $storage->download(
            $folder->report_template_path,
            'template-laporan-folder-'.Str::slug($folder->name).'.docx'
        );
    }

    /**
     * Path lokal absolut template laporan custom folder untuk
     * TemplateProcessor. Disk remote (S3) disalin ke file temp — caller
     * meng-unlink bila is_temp true. Null bila tidak ada template custom /
     * file hilang -> generate pakai template form template / default.
     *
     * @return array{path: string, is_temp: bool}|null
     */
    public function reportTemplateLocalPath(SurveyFolder $folder): ?array
    {
        if (! $folder->hasReportTemplate()) {
            return null;
        }

        return app(FileStorageService::class)->localPath($folder->report_template_path);
    }

    /**
     * Pindahkan survey ke folder (null = keluarkan ke root index).
     */
    public function moveSurvey(Survey $survey, ?SurveyFolder $folder): void
    {
        $this->moveSurveys([$survey->id], $folder);
    }

    /**
     * Pindahkan beberapa survey sekaligus (bulk) ke folder.
     * Mengembalikan jumlah survey yang ter-update.
     */
    public function moveSurveys(array $surveyIds, ?SurveyFolder $folder): int
    {
        return DB::transaction(
            fn () => Survey::whereIn('id', array_map('intval', $surveyIds))
                ->update(['survey_folder_id' => $folder?->id])
        );
    }
}
