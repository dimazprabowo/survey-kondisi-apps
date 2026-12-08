<?php

namespace App\Livewire\Surveys;

use App\Enums\SurveyStatus;
use App\Exports\SurveysCapSummaryExport;
use App\Exports\SurveysExport;
use App\Livewire\Traits\HasNotification;
use App\Livewire\Traits\HasTableSorting;
use App\Models\Ship;
use App\Models\Survey;
use App\Models\SurveyFolder;
use App\Models\SurveyTemplate;
use App\Services\SurveyFolderService;
use App\Services\SurveyService;
use App\Services\SurveyTemplateService;
use App\Traits\HasDynamicLike;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class SurveyManagement extends Component
{
    use AuthorizesRequests, HasDynamicLike, HasNotification, HasTableSorting, WithFileUploads, WithPagination;

    public $search = '';

    public $statusFilter = '';

    public $shipFilter = '';

    public bool $filterChanged = false;

    public $showDeleteModal = false;

    public $deletingSurveyId;

    public $deletingSurveyNumber;

    public bool $showTemplateModal = false;

    /** ID survey yang dicentang untuk export (persist antar halaman). */
    public array $selected = [];

    /** State checkbox "pilih semua" di header — dihitung ulang di render(). */
    public bool $selectAll = false;

    /** Folder aktif — null berarti root (survey tanpa folder). */
    public ?int $folderId = null;

    /** Folder aktif di query string sebagai ciphertext (persist saat refresh). */
    #[Url(as: 'folder')]
    public ?string $folderKey = null;

    // State modal create/rename folder (dibuka via dispatch open-modal)
    public ?int $editingFolderId = null;

    public string $folderName = '';

    // State modal hapus folder
    public bool $showDeleteFolderModal = false;

    public ?int $deletingFolderId = null;

    public string $deletingFolderName = '';

    // State modal pilihan export: 'excel' atau 'pdf' (dibuka via open-modal)
    public string $exportFormat = 'excel';

    // State modal pindah survey ke folder ('' = keluarkan ke root)
    public ?int $movingSurveyId = null;

    /** ID survey untuk bulk move via checkbox — kosong berarti mode single. */
    public array $movingSurveyIds = [];

    public string $movingSurveyNumber = '';

    public string $moveFolderId = '';

    // State modal duplikasi survey ('' = hasil duplikat di root)
    public ?int $duplicatingSurveyId = null;

    public string $duplicatingSurveyNumber = '';

    public string $duplicateFolderId = '';

    // State modal template laporan folder (custom docx per folder)
    public $folderReportTemplateFile;

    public ?int $uploadingTemplateFolderId = null;

    public string $uploadingTemplateFolderName = '';

    // State modal hapus template laporan folder
    public bool $showDeleteFolderTemplateModal = false;

    public ?int $deletingTemplateFolderId = null;

    public string $deletingTemplateFolderName = '';

    public function mount()
    {
        $this->authorize('viewAny', Survey::class);
        $this->sortField = 'survey_date'; // whitelist di SurveyService::getFiltered()
        $this->sortDir = 'desc';
        $this->folderId = $this->resolveFolderKey();
        if ($this->folderKey && ! $this->folderId) {
            $this->folderKey = null; // ciphertext invalid/folder sudah dihapus
        }
        app(SurveyFolderService::class)->failStaleReportTemplateUploads();
    }

    public function getListeners(): array
    {
        // Broadcast status akhir job ProcessReportTemplate — badge template
        // folder langsung berubah tanpa menunggu wire:poll berikutnya.
        return ['echo-private:user.'.auth()->id().',ReportTemplateProcessed' => 'handleReportTemplateProcessed'];
    }

    public function handleReportTemplateProcessed(array $payload): void
    {
        if (($payload['owner_class'] ?? null) !== SurveyFolder::class) {
            return;
        }

        if (($payload['status'] ?? null) === 'completed') {
            $this->notifySuccess("Template laporan folder {$payload['name']} selesai diproses.");
        } else {
            $this->notifyError("Template laporan folder {$payload['name']} gagal diproses: ".($payload['error'] ?? 'unknown'));
        }
    }

    /**
     * Resolve folderId dari ciphertext pada query string.
     * Tampered/expired -> null (fallback ke root).
     */
    private function resolveFolderKey(): ?int
    {
        if (! $this->folderKey) {
            return null;
        }

        try {
            $id = (int) Crypt::decryptString($this->folderKey);
        } catch (\Throwable $e) {
            return null;
        }

        return SurveyFolder::whereKey($id)->exists() ? $id : null;
    }

    // -----------------------------------------------------------------
    //  Foldering
    // -----------------------------------------------------------------

    public function openFolder($id)
    {
        $folder = SurveyFolder::findOrFail($id);
        $this->authorize('view', $folder);
        $this->folderId = $folder->id;
        $this->folderKey = $folder->getRouteKey();
        $this->resetPage();
    }

    public function backToRoot()
    {
        $this->folderId = null;
        $this->folderKey = null;
        $this->resetPage();
    }

    public function createFolder()
    {
        $this->authorize('create', SurveyFolder::class);
        $this->editingFolderId = null;
        $this->folderName = '';
        $this->resetValidation('folderName');
        $this->dispatch('open-modal', 'survey-folder-modal');
    }

    public function editFolder($id)
    {
        $folder = SurveyFolder::findOrFail($id);
        $this->authorize('update', $folder);
        $this->editingFolderId = $folder->id;
        $this->folderName = $folder->name;
        $this->resetValidation('folderName');
        $this->dispatch('open-modal', 'survey-folder-modal');
    }

    public function saveFolder(SurveyFolderService $service)
    {
        try {
            $this->validate([
                'folderName' => [
                    'required', 'string', 'max:255',
                    'unique:survey_folders,name'.($this->editingFolderId ? ','.$this->editingFolderId : ''),
                ],
            ], [], ['folderName' => 'nama folder']);
        } catch (ValidationException $e) {
            $this->notifyValidationError($e);

            throw $e;
        }

        try {
            if ($this->editingFolderId) {
                $folder = SurveyFolder::findOrFail($this->editingFolderId);
                $this->authorize('update', $folder);
                $service->update($folder, ['name' => $this->folderName]);
                $this->notifySuccess('Folder berhasil diubah!');
            } else {
                $this->authorize('create', SurveyFolder::class);
                $service->create(['name' => $this->folderName]);
                $this->notifySuccess('Folder berhasil dibuat!');
            }
            $this->dispatch('close-modal', 'survey-folder-modal');
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengelola folder.');
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function closeFolderModal()
    {
        $this->editingFolderId = null;
        $this->folderName = '';
        $this->resetValidation('folderName');
        $this->dispatch('close-modal', 'survey-folder-modal');
    }

    public function confirmDeleteFolder($id)
    {
        $folder = SurveyFolder::findOrFail($id);
        $this->authorize('delete', $folder);
        $this->deletingFolderId = $folder->id;
        $this->deletingFolderName = $folder->name;
        $this->showDeleteFolderModal = true;
    }

    public function deleteFolder(SurveyFolderService $service)
    {
        try {
            $folder = SurveyFolder::findOrFail($this->deletingFolderId);
            $this->authorize('delete', $folder);
            $service->delete($folder);
            $this->notifySuccess('Folder berhasil dihapus!');
            $this->showDeleteFolderModal = false;
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak dapat menghapus folder ini.');
        } catch (\RuntimeException $e) {
            $this->notifyError($e->getMessage());
            $this->showDeleteFolderModal = false;
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function openFolderReportTemplateModal($id)
    {
        try {
            $folder = SurveyFolder::findOrFail($id);
            $this->authorize('uploadTemplate', $folder);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk upload template laporan folder.');

            return;
        }

        $this->uploadingTemplateFolderId = $folder->id;
        $this->uploadingTemplateFolderName = $folder->name;
        $this->reset(['folderReportTemplateFile']);
        $this->resetValidation();
        $this->dispatch('open-modal', 'folder-report-template-modal');
    }

    public function closeFolderReportTemplateModal()
    {
        $this->reset(['folderReportTemplateFile', 'uploadingTemplateFolderId', 'uploadingTemplateFolderName']);
        $this->resetValidation();
        $this->dispatch('close-modal', 'folder-report-template-modal');
    }

    public function uploadFolderReportTemplate(SurveyFolderService $service)
    {
        try {
            $folder = SurveyFolder::findOrFail($this->uploadingTemplateFolderId);
            $this->authorize('uploadTemplate', $folder);
            $this->validate([
                'folderReportTemplateFile' => file_upload_validation_rule('report-template', true),
            ], [], [
                'folderReportTemplateFile' => 'file template laporan',
            ]);
        } catch (ValidationException $e) {
            $this->notifyValidationError($e);
            throw $e;
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk upload template laporan folder.');

            return;
        }

        try {
            $service->requestReportTemplateUpload($folder, $this->folderReportTemplateFile, auth()->id());
            $this->closeFolderReportTemplateModal();
            $this->notifySuccess("Template laporan folder {$folder->name} sedang diproses.");
        } catch (\Exception $e) {
            report($e);
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function downloadFolderReportTemplate($id, SurveyFolderService $service)
    {
        try {
            $folder = SurveyFolder::findOrFail($id);
            $this->authorize('downloadTemplate', $folder);

            $response = $service->downloadReportTemplate($folder);
            if (! $response) {
                $this->notifyWarning('Template laporan folder tidak ditemukan.');

                return null;
            }

            return $response;
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengunduh template laporan folder.');

            return null;
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');

            return null;
        }
    }

    public function downloadDefaultFolderReportTemplate(SurveyTemplateService $service)
    {
        try {
            $folder = SurveyFolder::findOrFail($this->uploadingTemplateFolderId);
            $this->authorize('downloadTemplate', $folder);

            return $service->downloadDefaultTemplate();
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk mengunduh template laporan.');

            return null;
        }
    }

    public function confirmDeleteFolderReportTemplate($id)
    {
        try {
            $folder = SurveyFolder::findOrFail($id);
            $this->authorize('uploadTemplate', $folder);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk menghapus template laporan folder.');

            return;
        }

        if (! $folder->hasReportTemplate() && $folder->report_template_path === null) {
            $this->notifyWarning('Tidak ada template laporan folder untuk dihapus.');

            return;
        }

        $this->deletingTemplateFolderId = $folder->id;
        $this->deletingTemplateFolderName = $folder->name;
        $this->showDeleteFolderTemplateModal = true;
    }

    public function deleteFolderReportTemplate(SurveyFolderService $service)
    {
        try {
            $folder = SurveyFolder::findOrFail($this->deletingTemplateFolderId);
            $this->authorize('uploadTemplate', $folder);
            $service->deleteReportTemplate($folder);
            $this->showDeleteFolderTemplateModal = false;
            $this->notifySuccess('Template laporan folder dihapus — survey di folder ini kembali memakai template form/default.');
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak memiliki izin untuk menghapus template laporan folder.');
        } catch (\Exception $e) {
            report($e);
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function openMoveModal($surveyId)
    {
        $survey = Survey::findOrFail($surveyId);
        $this->authorize('update', $survey);
        $this->movingSurveyId = $survey->id;
        $this->movingSurveyIds = [];
        $this->movingSurveyNumber = $survey->survey_number;
        $this->moveFolderId = $survey->survey_folder_id ? (string) $survey->survey_folder_id : '';
        $this->dispatch('open-modal', 'survey-move-modal');
    }

    /** Buka modal pindah untuk SEMUA survey yang dicentang. */
    public function openBulkMoveModal()
    {
        abort_if($this->selected === [], 404);

        try {
            Survey::whereIn('id', array_map('intval', $this->selected))->get()
                ->each(fn (Survey $s) => $this->authorize('update', $s));
        } catch (AuthorizationException $e) {
            $this->notifyError('Ada survey yang tidak dapat Anda pindahkan (bukan pemilik).');

            return;
        }

        $this->movingSurveyId = null;
        $this->movingSurveyIds = array_map('intval', $this->selected);
        $this->movingSurveyNumber = '';
        $this->moveFolderId = '';
        $this->dispatch('open-modal', 'survey-move-modal');
    }

    public function saveMove(SurveyFolderService $service)
    {
        try {
            $folder = $this->moveFolderId !== ''
                ? SurveyFolder::findOrFail((int) $this->moveFolderId)
                : null;

            // Mode bulk: pindahkan semua survey tercentang
            if ($this->movingSurveyIds !== []) {
                $surveys = Survey::whereIn('id', $this->movingSurveyIds)->get();
                abort_if($surveys->isEmpty(), 404);
                $surveys->each(fn (Survey $s) => $this->authorize('update', $s));

                $count = $service->moveSurveys($surveys->modelKeys(), $folder);
                $this->selected = [];
                $this->dispatch('close-modal', 'survey-move-modal');
                $this->notifySuccess($folder
                    ? "{$count} survey dipindahkan ke folder {$folder->name}."
                    : "{$count} survey dikeluarkan dari folder.");

                return;
            }

            $survey = Survey::findOrFail($this->movingSurveyId);
            $this->authorize('update', $survey);

            $service->moveSurvey($survey, $folder);
            $this->dispatch('close-modal', 'survey-move-modal');
            $this->notifySuccess($folder
                ? "Survey {$survey->survey_number} dipindahkan ke folder {$folder->name}."
                : "Survey {$survey->survey_number} dikeluarkan dari folder.");
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak dapat memindahkan survey ini.');
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function closeMoveModal()
    {
        $this->movingSurveyId = null;
        $this->movingSurveyIds = [];
        $this->movingSurveyNumber = '';
        $this->moveFolderId = '';
        $this->dispatch('close-modal', 'survey-move-modal');
    }

    // -----------------------------------------------------------------
    //  Duplikasi survey (tanpa value respon)
    // -----------------------------------------------------------------

    public function openDuplicateModal($surveyId)
    {
        $survey = Survey::findOrFail($surveyId);
        $this->authorize('view', $survey);
        $this->authorize('create', Survey::class);

        $this->duplicatingSurveyId = $survey->id;
        $this->duplicatingSurveyNumber = $survey->survey_number;
        // Default: folder survey sumber — duplikat berada "di sebelah" aslinya
        $this->duplicateFolderId = $survey->survey_folder_id ? (string) $survey->survey_folder_id : '';
        $this->dispatch('open-modal', 'survey-duplicate-modal');
    }

    public function duplicateSurvey(SurveyService $service)
    {
        try {
            $source = Survey::findOrFail($this->duplicatingSurveyId);
            $this->authorize('view', $source);
            $this->authorize('create', Survey::class);
            $folder = $this->duplicateFolderId !== ''
                ? SurveyFolder::findOrFail((int) $this->duplicateFolderId)
                : null;

            $new = $service->duplicateWithoutValues($source, $folder);
            $this->dispatch('close-modal', 'survey-duplicate-modal');
            $this->notifySuccess("Survey {$source->survey_number} diduplikasi menjadi {$new->survey_number}.");
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak dapat menduplikasi survey ini.');
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    public function closeDuplicateModal()
    {
        $this->duplicatingSurveyId = null;
        $this->duplicatingSurveyNumber = '';
        $this->duplicateFolderId = '';
        $this->dispatch('close-modal', 'survey-duplicate-modal');
    }

    /**
     * Opsi folder untuk modal pindah survey.
     */
    public function getFolderOptionsProperty(): array
    {
        return SurveyFolder::orderBy('name')->get()->map(fn ($f) => [
            'value' => (string) $f->id,
            'label' => $f->name,
        ])->toArray();
    }

    public function updatingSearch()
    {
        $this->resetPage();
        $this->filterChanged = true;
    }

    public function updatingStatusFilter()
    {
        $this->resetPage();
        $this->filterChanged = true;
    }

    public function updatingShipFilter()
    {
        $this->resetPage();
        $this->filterChanged = true;
    }

    public function resetFilters()
    {
        $this->statusFilter = '';
        $this->shipFilter = '';
        $this->resetPage();
        $this->filterChanged = true;
        $this->notifySuccess('Filter berhasil direset.');
    }

    public function getStatusOptionsProperty(): array
    {
        return collect(SurveyStatus::cases())->map(fn ($case) => [
            'value' => $case->value,
            'label' => $case->label(),
        ])->toArray();
    }

    public function getShipOptionsProperty(): array
    {
        return Ship::active()->orderBy('name')->get()->map(fn ($ship) => [
            'value' => (string) $ship->id,
            'label' => $ship->name,
        ])->toArray();
    }

    public function confirmDelete($id)
    {
        try {
            $survey = Survey::findOrFail($id);
            $this->authorize('delete', $survey);
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak dapat menghapus survey ini.');

            return;
        }

        $this->deletingSurveyId = $survey->id;
        $this->deletingSurveyNumber = $survey->survey_number;
        $this->showDeleteModal = true;
    }

    public function delete(SurveyService $service)
    {
        try {
            $survey = Survey::findOrFail($this->deletingSurveyId);
            $this->authorize('delete', $survey);
            $service->delete($survey);
            $this->notifySuccess('Survey berhasil dihapus!');
            $this->showDeleteModal = false;
        } catch (AuthorizationException $e) {
            $this->notifyError('Anda tidak dapat menghapus survey ini.');
        } catch (\Exception $e) {
            $this->notifyError('Terjadi kesalahan sistem. Silakan coba lagi.');
        }
    }

    /**
     * Centang/hapus centang semua baris di halaman saat ini.
     */
    public function updatedSelectAll(bool $value)
    {
        $pageIds = app(SurveyService::class)->getFiltered(
            $this->search,
            $this->statusFilter,
            $this->shipFilter ? (int) $this->shipFilter : null,
            15,
            $this->sortField,
            $this->sortDir,
            $this->folderScope()
        )->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->selected = $value
            ? array_values(array_unique(array_merge($this->selected, $pageIds)))
            : array_values(array_diff($this->selected, $pageIds));
    }

    public function clearSelection()
    {
        $this->selected = [];
    }

    /**
     * Buka modal pilihan data export (normal vs ringkasan CAP per tipe kapal).
     */
    public function openExportModal(string $format)
    {
        $this->authorize($format === 'pdf' ? 'exportPdf' : 'exportExcel', Survey::class);
        $this->exportFormat = $format;
        $this->dispatch('open-modal', 'survey-export-modal');
    }

    /**
     * Jalankan export sesuai pilihan di modal: 'normal' = flat list seperti
     * sekarang, 'cap' = executive summary per tipe kapal/template form.
     */
    public function runExport(string $mode)
    {
        $this->dispatch('close-modal', 'survey-export-modal');

        return match ([$this->exportFormat, $mode]) {
            ['excel', 'normal'] => $this->exportExcel(),
            ['excel', 'cap'] => $this->exportCapExcel(),
            ['pdf', 'normal'] => $this->exportPdf(app(SurveyService::class)),
            ['pdf', 'cap'] => $this->exportCapPdf(app(SurveyService::class)),
            default => $this->notifyError('Format export tidak dikenal.'),
        };
    }

    public function closeExportModal()
    {
        $this->dispatch('close-modal', 'survey-export-modal');
    }

    public function exportCapExcel()
    {
        $this->authorize('exportExcel', Survey::class);

        return (new SurveysCapSummaryExport(
            $this->search,
            $this->statusFilter,
            $this->shipFilter ? (int) $this->shipFilter : null,
            array_map('intval', $this->selected),
            $this->folderScope()
        ))->download('survey-cap-summary-'.now()->format('Y-m-d-His').'.xlsx');
    }

    public function exportCapPdf(SurveyService $service)
    {
        $this->authorize('exportPdf', Survey::class);

        $pdf = Pdf::loadView('exports.surveys-cap-pdf', [
            'groups' => $service->capSummaryGroups($this->exportScopedSurveys()->get()),
            'folderName' => $this->folderId ? SurveyFolder::find($this->folderId)?->name : null,
        ]);
        $pdf->setPaper('a4', 'landscape');

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            'survey-cap-summary-'.now()->format('Y-m-d-His').'.pdf'
        );
    }

    public function exportExcel()
    {
        $this->authorize('exportExcel', Survey::class);

        return (new SurveysExport(
            $this->search,
            $this->statusFilter,
            $this->shipFilter ? (int) $this->shipFilter : null,
            array_map('intval', $this->selected),
            $this->folderScope()
        ))->download('survey-'.now()->format('Y-m-d-His').'.xlsx');
    }

    /**
     * Query survey mengikuti filter halaman + scope folder + seleksi —
     * dipakai bersama export PDF normal dan ringkasan CAP.
     */
    protected function exportScopedSurveys(): Builder
    {
        $query = Survey::with(['ship:id,name,code,year_built,ship_type', 'creator:id,name', 'template:id,name,code', 'folder:id,name']);
        app(SurveyService::class)->applyFilters($query, $this->search, $this->statusFilter, $this->shipFilter ? (int) $this->shipFilter : null);

        return $query
            ->when($this->folderScope() === false, fn ($q) => $q->whereNull('survey_folder_id'))
            ->when(is_int($this->folderScope()), fn ($q) => $q->where('survey_folder_id', $this->folderScope()))
            ->when($this->selected !== [], fn ($q) => $q->whereIn('id', array_map('intval', $this->selected)))
            ->latest('survey_date');
    }

    public function exportPdf(SurveyService $service)
    {
        $this->authorize('exportPdf', Survey::class);

        $surveys = $this->exportScopedSurveys()->get();

        $pdf = Pdf::loadView('exports.surveys-pdf', [
            'surveys' => $surveys,
            'folderName' => $this->folderId ? SurveyFolder::find($this->folderId)?->name : null,
        ]);
        $pdf->setPaper('a4', 'landscape');

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            'survey-'.now()->format('Y-m-d-His').'.pdf'
        );
    }

    public function createSurvey()
    {
        $this->authorize('create', Survey::class);
        $this->showTemplateModal = true;
    }

    public function closeTemplateModal()
    {
        $this->showTemplateModal = false;
    }

    public function proceedWithTemplate($templateId)
    {
        $this->authorize('create', Survey::class);
        $template = SurveyTemplate::active()->findOrFail($templateId);

        // Survey baru dibuat dari dalam folder langsung masuk folder tsb.
        $params = ['template' => $template->getRouteKey()];
        if ($this->folderId) {
            $params['folder'] = Crypt::encryptString((string) $this->folderId);
        }

        return $this->redirect(route('surveys.create', $params), navigate: true);
    }

    public function getTemplateOptionsProperty(): array
    {
        return SurveyTemplate::active()
            ->withCount('categories')
            ->orderBy('is_default', 'desc')
            ->orderBy('name')
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'description' => $t->description,
                'is_default' => $t->is_default,
                'categories_count' => $t->categories_count,
            ])
            ->toArray();
    }

    public function viewSurvey($id)
    {
        $survey = Survey::findOrFail($id);
        $this->authorize('view', $survey);

        return $this->redirect(route('surveys.show', $survey), navigate: true);
    }

    public function editSurvey($id)
    {
        $survey = Survey::findOrFail($id);
        $this->authorize('update', $survey);

        return $this->redirect(route('surveys.edit', $survey), navigate: true);
    }

    /**
     * Scope folder untuk query: di dalam folder = folder tsb; di root tanpa
     * search/filter = hanya survey tanpa folder (false); di root dengan
     * search/filter aktif = global lintas folder (null) agar hasil di dalam
     * folder ikut ditemukan.
     */
    protected function folderScope(): int|false|null
    {
        if ($this->folderId !== null) {
            return $this->folderId;
        }

        return ($this->search !== '' || $this->statusFilter !== '' || $this->shipFilter !== '')
            ? null
            : false;
    }

    /**
     * Susun pesan hasil pencarian/filter: jumlah folder yang cocok beserta
     * total survey di dalamnya, lalu jumlah survey di list. Di dalam folder
     * aktif pesannya menyebut nama folder tsb; saat search global di root,
     * nama folder yang memuat hasil ikut disebutkan.
     */
    protected function searchResultMessage(int $surveyTotal, $folders, ?SurveyFolder $currentFolder): string
    {
        if ($currentFolder) {
            return $surveyTotal > 0
                ? "Ditemukan {$surveyTotal} data survey di folder {$currentFolder->name}."
                : "Tidak ada data yang cocok di folder {$currentFolder->name}.";
        }

        $parts = [];
        if ($folders->isNotEmpty()) {
            $inside = $folders->sum('surveys_count');
            $parts[] = "{$folders->count()} folder ({$inside} survey di dalamnya)";
        }
        if ($surveyTotal > 0 || $parts === []) {
            $parts[] = "{$surveyTotal} data survey";
        }

        $message = 'Ditemukan '.implode(' dan ', $parts).'.';

        // Search global: sebutkan folder mana yang memuat hasil.
        $matched = $folders->filter(fn ($f) => ($f->matched_surveys_count ?? 0) > 0);
        if ($matched->isNotEmpty()) {
            $names = $matched->take(3)
                ->map(fn ($f) => "{$f->name} ({$f->matched_surveys_count})")
                ->implode(', ');
            $suffix = $matched->count() > 3 ? ', +'.($matched->count() - 3).' folder lain' : '';
            $message .= " {$matched->sum('matched_surveys_count')} survey di antaranya ada di folder: {$names}{$suffix}.";
        }

        return $message;
    }

    public function render(SurveyService $service, SurveyFolderService $folderService)
    {
        // Folder aktif bisa saja sudah dihapus user lain — fallback ke root.
        $currentFolder = $this->folderId ? SurveyFolder::find($this->folderId) : null;
        if ($this->folderId && ! $currentFolder) {
            $this->folderId = null;
            $this->folderKey = null;
        }

        $surveys = $service->getFiltered(
            $this->search,
            $this->statusFilter,
            $this->shipFilter ? (int) $this->shipFilter : null,
            15,
            $this->sortField,
            $this->sortDir,
            $this->folderScope()
        );

        // Strip folder hanya di root — folder tidak bertingkat (1 level).
        $folders = $this->folderId === null
            ? $folderService->getFolders($this->search, $this->statusFilter, $this->shipFilter ? (int) $this->shipFilter : null)
            : collect();

        if ($this->filterChanged) {
            $this->notifySuccess($this->searchResultMessage($surveys->total(), $folders, $currentFolder));
            $this->filterChanged = false;
        }

        // Checkbox header checked hanya jika SEMUA baris halaman ini tercentang —
        // dihitung ulang tiap render agar uncheck manual ikut tersinkron.
        $pageIds = $surveys->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->selectAll = $pageIds !== [] && array_diff($pageIds, $this->selected) === [];

        return view('livewire.surveys.survey-management', [
            'surveys' => $surveys,
            'folders' => $folders,
            'currentFolder' => $currentFolder,
        ]);
    }
}
