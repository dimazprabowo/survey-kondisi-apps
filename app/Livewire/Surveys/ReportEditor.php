<?php

namespace App\Livewire\Surveys;

use App\Enums\FileStatus;
use App\Livewire\Traits\HasNotification;
use App\Models\Survey;
use App\Models\SurveyGroupNote;
use App\Models\SurveyReport;
use App\Models\SurveyReportDocumentation;
use App\Models\SurveyResponse;
use App\Services\ShipService;
use App\Services\SurveyReportService;
use App\Services\SurveyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

class ReportEditor extends Component
{
    use AuthorizesRequests, HasNotification, WithFileUploads;

    public Survey $survey;

    public SurveyReport $report;

    // Meta laporan
    public $report_number;

    public $report_title;

    public $approval_place;

    public $approval_date;

    public $approver_name;

    public $inspector_1;

    public $inspector_2;

    /**
     * Konten narasi per section: key => string.
     * Key tetap: executive_summary, bab1_intro, cap_standards, memoranda,
     * cap_breakdown_intro, benchmark_intro, benchmark_closing, temuan_intro.
     * Key dinamis: finding_{catId}, saran_{catId}.
     */
    public array $sectionContent = [];

    /**
     * Kategori dari snapshot struktur survey — untuk daftar
     * section finding dan saran per kategori di form.
     */
    public array $categories = [];

    public $documentationPhoto;

    public ?int $documentationCategoryId = null;

    // Kategori BAB III yang sedang dilihat di preview (disinkron dari Alpine, deferred)
    public $previewCategoryId = null;

    public array $cropData = [];

    public bool $showCropModal = false;

    public ?int $deleteDocumentationId = null;

    public bool $showDeleteDocumentationModal = false;

    // Per-request cache responses (dipakai ulang oleh avg calculators)
    protected ?Collection $responsesCache = null;

    public function mount(Survey $survey, SurveyReportService $service, SurveyService $surveyService)
    {
        $survey->loadMissing('ship.certificates');
        $this->survey = $survey;
        $this->authorize('viewAny', SurveyReport::class);
        $this->report = $service->getOrCreate($survey);
        $this->authorize('view', $this->report);

        $this->fill($this->report->only([
            'report_number', 'report_title',
            'approval_place', 'approver_name', 'inspector_1', 'inspector_2',
        ]));
        $this->approval_date = $this->report->approval_date?->format('Y-m-d');

        $this->sectionContent = $this->report->sections
            ->mapWithKeys(fn ($s) => [$s->key => $s->content ?? ''])
            ->all();

        $this->categories = $surveyService->hydrateStructure($survey->structure)
            ->map(fn ($cat) => ['id' => $cat->id, 'label' => $cat->label])
            ->all();
    }

    public function rules()
    {
        return [
            'report_number' => ['required', 'string', 'max:255'],
            'report_title' => ['required', 'string', 'max:255'],
            'approval_place' => ['nullable', 'string', 'max:255'],
            'approval_date' => ['nullable', 'date'],
            'approver_name' => ['nullable', 'string', 'max:255'],
            'inspector_1' => ['nullable', 'string', 'max:255'],
            'inspector_2' => ['nullable', 'string', 'max:255'],
            'sectionContent' => ['array'],
            'sectionContent.*' => ['nullable', 'string', 'max:65000'],
            'documentationPhoto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
            'cropData.x' => ['nullable', 'numeric', 'min:0'],
            'cropData.y' => ['nullable', 'numeric', 'min:0'],
            'cropData.width' => ['nullable', 'numeric', 'min:1'],
            'cropData.height' => ['nullable', 'numeric', 'min:1'],
        ];
    }

    public function validationAttributes()
    {
        $attrs = [
            'report_number' => 'nomor laporan',
            'report_title' => 'judul laporan',
            'approval_place' => 'tempat pengesahan',
            'approval_date' => 'tanggal pengesahan',
            'approver_name' => 'nama penyetuju',
            'inspector_1' => 'inspector 1',
            'inspector_2' => 'inspector 2',
            'sectionContent.executive_summary' => 'executive summary',
            'sectionContent.bab1_intro' => 'narasi pembuka BAB I',
            'sectionContent.cap_standards' => 'daftar standar CAP',
            'sectionContent.memoranda' => 'memoranda',
            'sectionContent.cap_breakdown_intro' => 'kalimat pembuka tabel CAP breakdown',
            'sectionContent.benchmark_intro' => 'narasi pembuka grafik benchmark',
            'sectionContent.benchmark_closing' => 'narasi penutup grafik benchmark',
            'sectionContent.temuan_intro' => 'narasi pembuka tabel temuan',
        ];

        foreach ($this->categories as $cat) {
            $attrs['sectionContent.finding_'.$cat['id']] = 'keterangan temuan '.$cat['label'];
            $attrs['sectionContent.saran_'.$cat['id']] = 'saran '.$cat['label'];
        }

        return $attrs;
    }

    public function save(SurveyReportService $service)
    {
        try {
            $this->authorize('update', $this->report);
            $this->validate();
        } catch (ValidationException $e) {
            $this->notifyValidationError($e);
            throw $e;
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengubah laporan.');

            return;
        }

        try {
            $service->updateMeta($this->report, [
                'report_number' => $this->report_number,
                'report_title' => $this->report_title,
                'approval_place' => $this->approval_place ?: null,
                'approval_date' => $this->approval_date ?: null,
                'approver_name' => $this->approver_name ?: null,
                'inspector_1' => $this->inspector_1 ?: null,
                'inspector_2' => $this->inspector_2 ?: null,
            ]);
            $service->saveSections($this->report, $this->sectionContent);
            $this->report->refresh();
            $this->notifySuccess('Laporan berhasil disimpan!');
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function prepareGenerate(SurveyReportService $service)
    {
        try {
            $this->authorize('generate', $this->report);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk generate laporan.');

            return;
        }

        if (! $this->report->edited_file_path) {
            return $this->generate($service);
        }

        $this->dispatch('confirm-report-regenerate',
            action: 'generate',
            title: 'Generate Ulang Dokumen?',
            message: 'Dokumen ini pernah diedit melalui OnlyOffice. Generate ulang akan membuat dokumen baru berdasarkan data aplikasi dan menggantikan versi edit aktif. Perubahan manual pada versi edit tidak akan ikut ke dokumen baru. Versi edit lama baru dihapus setelah generate berhasil.',
            confirmText: 'Ya, Generate Ulang',
            cancelText: 'Batal',
            type: 'warning',
        );
    }

    public function generate(SurveyReportService $service)
    {
        try {
            $this->authorize('generate', $this->report);
            $this->validate();
        } catch (ValidationException $e) {
            $this->dispatch('confirm-report-regenerate-close');
            $this->notifyValidationError($e);
            throw $e;
        } catch (AuthorizationException $e) {
            $this->dispatch('confirm-report-regenerate-close');
            $this->notifyError('Anda tidak memiliki izin untuk generate laporan.');

            return;
        }

        try {
            // Simpan dulu agar file hasil generate memakai konten terakhir
            $this->save($service);

            if ($this->getErrorBag()->isNotEmpty()) {
                return;
            }

            $service->requestGenerate($this->report->refresh(), auth()->id());
            $this->dispatch('confirm-report-regenerate-close');
            $this->notifySuccess('Generate laporan dimulai. File akan tersedia setelah proses selesai.');
        } catch (\Exception $e) {
            $this->dispatch('confirm-report-regenerate-close');
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    /**
     * Banner "template diperbarui": Terapkan selalu minta konfirmasi karena
     * selain menyematkan template baru, aksi ini juga me-regenerate dokumen.
     * Regenerate biasa (prepareGenerate) tetap memakai snapshot lama.
     */
    public function prepareApplyTemplate(SurveyReportService $service)
    {
        try {
            $this->authorize('generate', $this->report);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk generate laporan.');

            return;
        }

        $info = $service->effectiveReportTemplateInfo($this->report->survey);

        $this->dispatch('confirm-report-apply-template',
            action: 'applyTemplate',
            title: 'Terapkan Template Laporan Terbaru?',
            message: 'Template "'.$info['name'].'" ('.$info['source'].') akan disematkan ke laporan ini dan dokumen digenerate ulang memakai template tersebut. Perubahan manual pada versi edit Word tidak akan ikut ke dokumen baru.',
            confirmText: 'Ya, Terapkan',
            cancelText: 'Batal',
            type: 'warning',
        );
    }

    public function applyTemplate(SurveyReportService $service)
    {
        try {
            $this->authorize('generate', $this->report);
            $this->validate();
        } catch (ValidationException $e) {
            $this->dispatch('confirm-report-apply-template-close');
            $this->notifyValidationError($e);
            throw $e;
        } catch (AuthorizationException $e) {
            $this->dispatch('confirm-report-apply-template-close');
            $this->notifyError('Anda tidak memiliki izin untuk generate laporan.');

            return;
        }

        try {
            // Simpan dulu agar file hasil generate memakai konten terakhir
            $this->save($service);

            if ($this->getErrorBag()->isNotEmpty()) {
                return;
            }

            $service->requestGenerate($this->report->refresh(), auth()->id(), applyNewTemplate: true);
            $this->dispatch('confirm-report-apply-template-close');
            $this->notifySuccess('Template laporan terbaru sedang diterapkan. File akan tersedia setelah proses selesai.');
        } catch (\Exception $e) {
            $this->dispatch('confirm-report-apply-template-close');
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function download(SurveyReportService $service)
    {
        try {
            $this->authorize('view', $this->report);

            if (! $service->activeFilePath($this->report)) {
                $this->notifyWarning('File laporan belum tersedia.');

                return null;
            }

            return $service->download($this->report);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengunduh laporan.');

            return null;
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');

            return null;
        }
    }

    /**
     * Render grafik benchmark (umur kapal vs CAP rating) lalu simpan
     * sebagai file permanen report — sinkron, render PNG cepat.
     */
    public function generateBenchmarkChart(SurveyReportService $service)
    {
        try {
            $this->authorize('generate', $this->report);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk generate grafik.');

            return;
        }

        try {
            $service->generateBenchmarkChart($this->report);
            $this->report->refresh();
            $this->notifySuccess('Grafik benchmark berhasil digenerate.');
        } catch (\RuntimeException $e) {
            $this->notifyError($e->getMessage());
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function downloadBenchmarkChart(SurveyReportService $service)
    {
        try {
            $this->authorize('view', $this->report);

            $response = $service->downloadBenchmarkChart($this->report);
            if (! $response) {
                $this->notifyWarning('Grafik benchmark belum digenerate.');

                return null;
            }

            return $response;
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengunduh grafik.');

            return null;
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');

            return null;
        }
    }

    /**
     * Toggle apakah grafik benchmark disertakan di dokumen Word.
     */
    public function toggleBenchmarkChart(SurveyReportService $service)
    {
        try {
            $this->authorize('update', $this->report);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengubah pengaturan laporan.');

            return;
        }

        try {
            $service->setBenchmarkChartIncluded($this->report, ! $this->report->include_benchmark_chart);
            $this->report->refresh();
            $this->notifySuccess($this->report->include_benchmark_chart
                ? 'Grafik benchmark akan disertakan di dokumen Word.'
                : 'Grafik benchmark tidak disertakan di dokumen Word.');
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function editWord()
    {
        try {
            $this->authorize('editWord', $this->report);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengedit dokumen Word.');

            return;
        }

        if ($this->report->file_status === FileStatus::Processing) {
            $this->notifyWarning('Laporan sedang digenerate. Tunggu proses selesai agar editor membuka versi terbaru.');

            return;
        }

        if (! $this->report->edited_file_path
            && ($this->report->file_status !== FileStatus::Completed || ! $this->report->file_path)) {
            $this->notifyWarning('Generate DOCX terlebih dahulu sebelum edit Word.');

            return;
        }

        return $this->redirect(route('surveys.report.word', $this->survey), navigate: true);
    }

    /**
     * Polling ringan saat status processing agar UI update tanpa refresh manual.
     */
    public function refreshStatus(): void
    {
        $this->authorize('view', $this->report);

        if ($this->report->file_status === FileStatus::Processing) {
            $this->report->refresh();
        }

        $this->report->unsetRelation('documentations');
    }

    public function editSurvey()
    {
        $this->authorize('update', $this->survey);

        $url = route('surveys.edit', $this->survey);
        if ($this->previewCategoryId) {
            $url .= '?category='.urlencode(Crypt::encryptString((string) $this->previewCategoryId));
        }

        return $this->redirect($url, navigate: true);
    }

    public function updatedDocumentationPhoto(): void
    {
        try {
            $this->authorize('update', $this->report);
            $this->validateOnly('documentationPhoto');
        } catch (AuthorizationException $e) {
            $this->documentationPhoto = null;
            $this->notifyError('Anda tidak memiliki izin untuk mengubah dokumentasi.');

            return;
        } catch (ValidationException $e) {
            $this->dispatch('documentation-photo-invalid');
            throw $e;
        }
        $this->showCropModal = true;
        $this->dispatch('documentation-photo-ready');
    }

    public function cancelDocumentationCrop(): void
    {
        $this->showCropModal = false;
        $this->documentationPhoto = null;
        $this->cropData = [];
    }

    public function saveDocumentation(SurveyReportService $service): void
    {
        try {
            $this->authorize('update', $this->report);
            abort_unless(collect($this->categories)->contains('id', $this->documentationCategoryId), 404);
            $this->validate([
                'documentationPhoto' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
                'cropData.x' => ['required', 'numeric', 'min:0'],
                'cropData.y' => ['required', 'numeric', 'min:0'],
                'cropData.width' => ['required', 'numeric', 'min:1'],
                'cropData.height' => ['required', 'numeric', 'min:1'],
            ]);

            $service->requestDocumentationUpload(
                $this->report,
                $this->documentationCategoryId,
                $this->documentationPhoto,
                $this->cropData
            );
            $this->showCropModal = false;
            $this->documentationPhoto = null;
            $this->cropData = [];
            $this->report->unsetRelation('documentations');
            $this->notifySuccess('Foto dokumentasi sedang diproses.');
        } catch (ValidationException $e) {
            $this->notifyValidationError($e);
            throw $e;
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengubah dokumentasi.');
        } catch (\Exception $e) {
            report($e);
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function confirmDeleteDocumentation(int $documentationId): void
    {
        $documentation = SurveyReportDocumentation::findOrFail($documentationId);
        abort_unless($documentation->survey_report_id === $this->report->id, 404);
        $this->authorize('update', $this->report);
        $this->deleteDocumentationId = $documentationId;
        $this->showDeleteDocumentationModal = true;
    }

    public function deleteDocumentation(SurveyReportService $service): void
    {
        try {
            $documentation = SurveyReportDocumentation::findOrFail($this->deleteDocumentationId);
            abort_unless($documentation->survey_report_id === $this->report->id, 404);
            $this->authorize('update', $this->report);
            $service->deleteDocumentation($documentation);
            $this->deleteDocumentationId = null;
            $this->showDeleteDocumentationModal = false;
            $this->report->unsetRelation('documentations');
            $this->notifySuccess('Foto dokumentasi berhasil dihapus.');
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk menghapus dokumentasi.');
        } catch (\Exception $e) {
            report($e);
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    // -----------------------------------------------------------------
    //  BAB III read-only preview (delegasi avg ke SurveyService —
    //  pola sama dengan SurveyShow, tanpa duplikasi perhitungan)
    // -----------------------------------------------------------------

    public function getResponsesProperty(): Collection
    {
        return $this->responsesCache ??= SurveyResponse::where('survey_id', $this->survey->id)
            ->get()
            ->keyBy('survey_item_id');
    }

    public function itemGroupAvg($itemGroup): ?float
    {
        return app(SurveyService::class)->itemGroupAvg($itemGroup, $this->responses);
    }

    public function subCategoryAvg($subCat): ?float
    {
        return app(SurveyService::class)->subCategoryAvg($subCat, $this->responses);
    }

    public function categoryAvg($cat): ?float
    {
        return app(SurveyService::class)->categoryAvg($cat, $this->responses);
    }

    public function overallAvg(Collection $categories): ?float
    {
        return app(SurveyService::class)->overallAvg($categories, $this->responses);
    }

    /**
     * Data kapal laporan adalah snapshot milik survey — edit diarahkan ke
     * langkah Data Kapal (step 2) form survey, bukan master data.
     */
    public function editShip()
    {
        $this->authorize('update', $this->survey);

        return $this->redirect(route('surveys.edit', ['survey' => $this->survey, 'step' => 2]), navigate: true);
    }

    public function back()
    {
        return $this->redirect(route('surveys.show', $this->survey), navigate: true);
    }

    public function indexUrl(): string
    {
        return survey_index_url($this->survey->folder);
    }

    public function render()
    {
        return view('livewire.surveys.report-editor', [
            // Particulars laporan dari snapshot survey (immutable); survey
            // lama tanpa snapshot jatuh kembali ke relasi ship.
            'ship' => app(ShipService::class)->hydrateFromSnapshot(
                $this->survey->ship_snapshot ?? [],
                $this->survey->ship
            ),
            'bab3Categories' => app(SurveyService::class)->hydrateStructure($this->survey->structure),
            'responses' => $this->responses,
            'groupNotes' => SurveyGroupNote::where('survey_id', $this->survey->id)
                ->orderBy('order_num')
                ->get()
                ->groupBy('survey_item_group_id'),
            'documentations' => $this->report->documentations->keyBy('survey_category_id'),
            'capReference' => app(SurveyReportService::class)->capReference(),
            // Template laporan efektif (folder → form) yang diperbarui
            // setelah file ini digenerate — trigger banner generate ulang.
            'staleTemplateAt' => app(SurveyReportService::class)->staleReportTemplateAt($this->report),
        ]);
    }
}
