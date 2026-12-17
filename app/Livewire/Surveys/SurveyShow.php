<?php

namespace App\Livewire\Surveys;

use App\Livewire\Traits\HasNotification;
use App\Models\Survey;
use App\Models\SurveyAccessRequest;
use App\Models\SurveyCategory;
use App\Models\SurveyGroupNote;
use App\Models\SurveyReport;
use App\Models\SurveyResponse;
use App\Services\ShipService;
use App\Services\SurveyService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Crypt;
use Livewire\Component;

class SurveyShow extends Component
{
    use AuthorizesRequests, HasNotification;

    public Survey $survey;

    public $activeCategory = 1;

    public $activeSubCategory;

    // Per-request cache responses (tidak diserialisasi Livewire)
    protected $responsesCache = null;

    public function getListeners(): array
    {
        // Refresh saat notifikasi masuk ke user aktif — permintaan akses
        // baru/dibatalkan/disetujui langsung memperbarui card akses.
        return [
            'echo-private:user.'.auth()->id().',NewNotification' => '$refresh',
        ];
    }

    public function mount(Survey $survey)
    {
        $this->authorize('view', $survey);
        $this->survey = $survey->load(['ship', 'creator', 'updater', 'template']);

        $firstCat = $this->categories->first();
        $this->activeCategory = $firstCat?->id ?? 1;
        $this->activeSubCategory = $firstCat?->subCategories->first()?->id;

        // Deep-link tab dari form edit (kembali ke kategori/sub yang sama)
        $categoryParam = request()->query('category');
        if ($categoryParam) {
            try {
                $targetCat = $this->categories->firstWhere('id', Crypt::decryptString($categoryParam));
                if ($targetCat) {
                    $this->activeCategory = $targetCat->id;
                    $this->activeSubCategory = $targetCat->subCategories->first()?->id;

                    $subParam = request()->query('sub');
                    if ($subParam) {
                        $targetSub = $targetCat->subCategories->firstWhere('id', Crypt::decryptString($subParam));
                        if ($targetSub) {
                            $this->activeSubCategory = $targetSub->id;
                        }
                    }
                }
            } catch (\Exception $e) {
                // Param tidak valid — pakai tab default
            }
        }
    }

    public function getCategoriesProperty()
    {
        // Render dari snapshot tersimpan — tidak terpengaruh
        // perubahan/penghapusan master template.
        if ($this->survey->structure) {
            return app(SurveyService::class)->hydrateStructure($this->survey->structure);
        }

        return SurveyCategory::with(['subCategories.itemGroups.items'])
            ->where('survey_template_id', $this->survey->survey_template_id)
            ->orderBy('order_num')
            ->get();
    }

    public function getResponsesProperty()
    {
        // Memoize per-request — dipakai berulang oleh avg calculators di Blade.
        return $this->responsesCache ??= SurveyResponse::where('survey_id', $this->survey->id)
            ->get()
            ->keyBy('survey_item_id');
    }

    public function getGroupNotesProperty()
    {
        return SurveyGroupNote::where('survey_id', $this->survey->id)
            ->orderBy('order_num')
            ->get()
            ->groupBy('survey_item_group_id');
    }

    /**
     * Ringkasan particulars kapal dari snapshot survey — hanya field kunci
     * identitas/klasifikasi untuk header detail (label => value).
     */
    public function getShipSummaryProperty(): array
    {
        $labels = ShipService::fieldLabels();
        $fields = [
            'imo_number', 'call_sign', 'ship_type', 'flag',
            'year_built', 'gross_tonnage', 'class_name', 'owner',
        ];

        $summary = [];
        foreach ($fields as $field) {
            $value = $this->survey->shipSnapshotValue($field);
            if ($value instanceof \BackedEnum) {
                $value = method_exists($value, 'label') ? $value->label() : $value->value;
            }
            $summary[$labels[$field] ?? $field] = $value;
        }

        return $summary;
    }

    public function setCategory($categoryId): void
    {
        $this->activeCategory = $categoryId;
        $this->activeSubCategory = $this->categories
            ->firstWhere('id', $categoryId)
            ?->subCategories->first()?->id;
    }

    public function setSubCategory($subCategoryId): void
    {
        $this->activeSubCategory = $subCategoryId;
    }

    /**
     * Item group average dari responses yang sudah eager-loaded (tanpa query tambahan).
     * Delegasi ke SurveyService — single source of truth perhitungan rata-rata.
     */
    public function itemGroupAvg($itemGroup): ?float
    {
        return app(SurveyService::class)->itemGroupAvg($itemGroup, $this->responses);
    }

    /**
     * Sub-category average (average of item group averages).
     */
    public function subCategoryAvg($subCat): ?float
    {
        return app(SurveyService::class)->subCategoryAvg($subCat, $this->responses);
    }

    /**
     * Category average (average of sub-category averages).
     */
    public function categoryAvg($cat): ?float
    {
        return app(SurveyService::class)->categoryAvg($cat, $this->responses);
    }

    public function editSurvey()
    {
        $this->authorize('update', $this->survey);

        // Deep-link ke tab kategori/sub kategori yang sedang dilihat
        $params = [];
        if ($this->activeCategory) {
            $params['category'] = Crypt::encryptString((string) $this->activeCategory);
        }
        if ($this->activeSubCategory) {
            $params['sub'] = Crypt::encryptString((string) $this->activeSubCategory);
        }

        $url = route('surveys.edit', $this->survey);
        if ($params) {
            $url .= '?'.http_build_query($params);
        }

        return $this->redirect($url, navigate: true);
    }

    /**
     * Unduh checklist kosong (PDF) dari struktur snapshot survey — kolom
     * Checklist & Keterangan untuk dicentang/diisi manual di lapangan.
     */
    public function exportChecklistPdf()
    {
        $this->authorize('exportPdf', $this->survey);

        $pdf = Pdf::loadView('exports.survey-checklist-pdf', [
            'survey' => $this->survey,
            'categories' => $this->categories,
        ]);
        $pdf->setPaper('a4', 'portrait');

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            'checklist-'.$this->survey->survey_number.'-'.now()->format('Y-m-d-His').'.pdf'
        );
    }

    public function openReport()
    {
        $this->authorize('viewAny', SurveyReport::class);

        return $this->redirect(route('surveys.report', $this->survey), navigate: true);
    }

    public function indexUrl(): string
    {
        return survey_index_url($this->survey->folder);
    }

    public function backToList()
    {
        return $this->redirect($this->indexUrl(), navigate: true);
    }

    /**
     * Request akses edit milik user aktif (bila ada) — dipakai untuk
     * status tombol "Minta Akses Edit" di action bar.
     */
    public function getMyAccessRequestProperty(): ?SurveyAccessRequest
    {
        return $this->survey->accessRequests()
            ->where('user_id', auth()->id())
            ->first();
    }

    public function requestAccess(SurveyService $service): void
    {
        if (! auth()->user()->can('surveys_update')) {
            $this->notifyError('Anda tidak memiliki izin mengedit survey.');

            return;
        }

        if ($this->survey->isEditableBy(auth()->user())) {
            $this->notifyInfo('Anda sudah memiliki akses edit survey ini.');

            return;
        }

        if (! $this->survey->created_by) {
            $this->notifyError('Survey ini tidak memiliki pemilik untuk dimintai akses.');

            return;
        }

        $request = $service->requestEditAccess($this->survey, auth()->user());
        $this->notifySuccess(
            $request->wasRecentlyCreated
                ? 'Permintaan akses edit dikirim ke pemilik survey.'
                : 'Permintaan akses edit dikirim ulang ke pemilik survey.'
        );
    }

    public function approveAccess($id, SurveyService $service): void
    {
        $this->authorize('manageAccess', $this->survey);

        $request = $this->survey->accessRequests()->pending()->findOrFail($id);
        $service->decideAccessRequest($request, true, auth()->user());
        $this->notifySuccess("Akses edit untuk {$request->requester->name} disetujui.");
    }

    public function rejectAccess($id, SurveyService $service): void
    {
        $this->authorize('manageAccess', $this->survey);

        $request = $this->survey->accessRequests()->pending()->findOrFail($id);
        $service->decideAccessRequest($request, false, auth()->user());
        $this->notifySuccess("Permintaan akses {$request->requester->name} ditolak.");
    }

    /**
     * Buka modal konfirmasi pencabutan akses — pemilik sadar bahwa
     * kolaborator akan langsung kehilangan akses edit + dinotifikasi.
     */
    public function confirmRevokeAccess($id): void
    {
        $this->authorize('manageAccess', $this->survey);

        $request = $this->survey->accessRequests()->approved()
            ->with('requester:id,name')->findOrFail($id);

        $this->dispatch('confirm-revoke-access',
            action: 'revokeAccess',
            actionParams: [$request->id],
            title: 'Cabut Akses Edit?',
            message: "Akses edit {$request->requester->name} untuk survey ini akan dicabut dan mereka dinotifikasi. Anda bisa meminta mereka mengajukan ulang bila diperlukan.",
            confirmText: 'Ya, Cabut Akses',
            cancelText: 'Batal',
            type: 'danger',
        );
    }

    public function revokeAccess($id, SurveyService $service): void
    {
        $this->authorize('manageAccess', $this->survey);

        $request = $this->survey->accessRequests()->approved()->findOrFail($id);
        $name = $request->requester->name;
        $service->revokeAccess($request);
        $this->dispatch('confirm-revoke-access-close');
        $this->notifySuccess("Akses edit {$name} dicabut.");
    }

    /**
     * Buka modal konfirmasi pembatalan permintaan milik sendiri.
     */
    public function confirmCancelAccessRequest(): void
    {
        $this->authorize('cancelAccessRequest', $this->survey);

        $this->survey->accessRequests()->pending()
            ->where('user_id', auth()->id())->firstOrFail();

        $this->dispatch('confirm-cancel-access-request',
            action: 'cancelAccessRequest',
            title: 'Batalkan Permintaan Akses?',
            message: 'Permintaan akses edit Anda akan dibatalkan dan pemilik survey dinotifikasi. Anda dapat mengajukan ulang kapan saja.',
            confirmText: 'Ya, Batalkan',
            cancelText: 'Kembali',
            type: 'warning',
        );
    }

    /**
     * Pemohon membatalkan permintaan akses yang masih pending — notifikasi
     * realtime ke pemilik dikirim oleh service (pola sama saat pengajuan).
     */
    public function cancelAccessRequest(SurveyService $service): void
    {
        $this->authorize('cancelAccessRequest', $this->survey);

        $request = $this->survey->accessRequests()->pending()
            ->where('user_id', auth()->id())->firstOrFail();

        $service->cancelEditAccess($request, auth()->user());
        $this->dispatch('confirm-cancel-access-request-close');
        $this->notifySuccess('Permintaan akses edit berhasil dibatalkan.');
    }

    public function render()
    {
        $isOwner = auth()->user()->can('manageAccess', $this->survey);

        return view('livewire.surveys.survey-show', [
            'categories' => $this->categories,
            'responses' => $this->responses,
            'groupNotes' => $this->groupNotes,
            'pendingRequests' => $isOwner
                ? $this->survey->accessRequests()->pending()->with('requester:id,name')->oldest()->get()
                : collect(),
            'collaborators' => $isOwner
                ? $this->survey->accessRequests()->approved()->with('requester:id,name')->oldest('decided_at')->get()
                : collect(),
        ]);
    }
}
