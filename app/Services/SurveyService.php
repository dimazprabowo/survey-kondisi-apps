<?php

namespace App\Services;

use App\Enums\SurveyAccessStatus;
use App\Enums\SurveyItemType;
use App\Enums\SurveyStatus;
use App\Models\Ship;
use App\Models\Survey;
use App\Models\SurveyAccessRequest;
use App\Models\SurveyFolder;
use App\Models\SurveyGroupNote;
use App\Models\SurveyResponse;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Traits\HasDynamicLike;
use App\Traits\SortsQuery;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SurveyService
{
    use HasDynamicLike, SortsQuery;

    /**
     * @param  int|false|null  $folderId  int = survey dalam folder tsb,
     *                                    false = hanya survey tanpa folder (root),
     *                                    null = tanpa filter folder.
     */
    public function getFiltered(
        ?string $search = null,
        ?string $statusFilter = null,
        ?int $templateId = null,
        ?int $shipId = null,
        int $perPage = 15,
        ?string $sortField = null,
        string $sortDir = 'desc',
        int|false|null $folderId = null
    ): LengthAwarePaginator {
        // approvedAccessRequests di-scope ke user aktif agar gate @can('update'/'delete')
        // per baris tidak memicu N+1 (Survey::isEditableBy memakai relasi ter-load).
        $query = Survey::with([
            'ship:id,name,year_built',
            'creator:id,name',
            'template:id,name,code',
            'folder:id,name',
            'approvedAccessRequests' => fn ($q) => $q->where('user_id', auth()->id()),
        ]);

        $this->applyFilters($query, $search, $statusFilter, $templateId, $shipId);

        if ($folderId === false) {
            $query->whereNull('survey_folder_id');
        } elseif (is_int($folderId)) {
            $query->where('survey_folder_id', $folderId);
        }

        $shipSubquery = '('.Ship::select('name')->whereColumn('ships.id', 'surveys.ship_id')->limit(1)->toSql().')';
        $templateSubquery = '('.SurveyTemplate::select('name')->whereColumn('survey_templates.id', 'surveys.survey_template_id')->limit(1)->toSql().')';

        $sortable = [
            'survey_number' => 'surveys.survey_number',
            // ship_display_name jatuh ke ship_snapshot untuk survey "Kapal Baru"
            // (ship_id null) — COALESCE agar namanya ikut terurut, bukan NULL.
            'ship' => "COALESCE({$shipSubquery}, {$this->jsonTextExpression('ship_snapshot', ['attributes', 'name'])})",
            // Kolom template di blade juga fallback ke structure.template_name.
            'template' => "COALESCE({$templateSubquery}, {$this->jsonTextExpression('structure', ['template_name'])})",
            'survey_date' => 'surveys.survey_date',
            'surveyor' => 'surveys.surveyor',
            'overall_cap_score' => 'surveys.overall_cap_score',
            'status' => 'CASE surveys.status '.collect(SurveyStatus::cases())
                ->map(fn ($s, $i) => "WHEN '{$s->value}' THEN {$i}")
                ->implode(' ').' ELSE '.count(SurveyStatus::cases()).' END',
        ];

        // Nilai kosong (NULL, badge "-") dianggap nilai terkecil. CASE pada
        // 'status' mengurutkan mengikuti urutan workflow enum (draft →
        // in_progress → completed → cancelled), bukan alfabet nilai kolom.
        $this->applySorting($query, $sortable, $sortField, $sortDir, 'survey_date', 'desc', 'surveys.id');

        return $query->paginate($perPage);
    }

    /**
     * Ekspresi SQL lintas-driver untuk membaca teks di dalam kolom JSON
     * (dipakai whitelist sortable agar fallback snapshot ikut terurut).
     * Pola driver-aware yang sama dengan DashboardService::datePartExpression.
     */
    private function jsonTextExpression(string $column, array $segments): string
    {
        $dotPath = '$.'.implode('.', $segments);

        return match (Survey::query()->getConnection()->getDriverName()) {
            'sqlite' => "json_extract(surveys.{$column}, '{$dotPath}')",
            'mysql', 'mariadb' => "JSON_UNQUOTE(JSON_EXTRACT(surveys.{$column}, '{$dotPath}'))",
            default => 'surveys.'.$column
                .(count($segments) > 1
                    ? '->'.implode('->', array_map(fn ($s) => "'{$s}'", array_slice($segments, 0, -1)))
                    : '')
                ."->>'".end($segments)."'",
        };
    }

    /**
     * Terapkan seluruh kriteria filter index survey (search + status +
     * template + kapal) ke query — dipakai bersama oleh getFiltered
     * (list), export, dan SurveyFolderService (hitung match per folder)
     * agar cakupan filter selalu konsisten.
     */
    public function applyFilters($query, ?string $search = null, ?string $statusFilter = null, ?int $templateId = null, ?int $shipId = null): void
    {
        if ($search) {
            $this->applySearch($query, $search);
        }

        if ($statusFilter !== null && $statusFilter !== '') {
            $query->where('status', $statusFilter);
        }

        if ($templateId) {
            $query->where('survey_template_id', $templateId);
        }

        if ($shipId) {
            $query->where('ship_id', $shipId);
        }
    }

    /**
     * Terapkan predicate search survey ke query — dipakai bersama oleh
     * getFiltered (list) dan SurveyFolderService (hitung match per folder)
     * agar cakupan kolom search selalu konsisten.
     */
    public function applySearch($query, string $search): void
    {
        $operator = $this->getLikeOperator();
        $query->where(function ($q) use ($search, $operator) {
            $q->where('survey_number', $operator, "%{$search}%")
                ->orWhere('surveyor', $operator, "%{$search}%")
                ->orWhere('location', $operator, "%{$search}%")
                ->orWhereHas('ship', function ($sq) use ($search, $operator) {
                    $sq->where('name', $operator, "%{$search}%");
                })
                // Survey "Kapal Baru" (ship_id null) tidak punya relasi ship —
                // namanya hidup di ship_snapshot JSON; cari juga ke sana.
                ->orWhere('ship_snapshot->attributes->name', $operator, "%{$search}%");
        });
    }

    public function generateSurveyNumber(): string
    {
        $year = now()->format('Y');
        $prefix = 'SVY-'.$year.'-';
        $last = Survey::withTrashed()
            ->where('survey_number', 'like', $prefix.'%')
            ->orderByRaw('CAST(SUBSTRING(survey_number, '.(strlen($prefix) + 1).') AS INTEGER) DESC')
            ->first();
        $next = $last ? ((int) substr($last->survey_number, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function create(array $data): Survey
    {
        return DB::transaction(function () use ($data) {
            $data['survey_number'] = $data['survey_number'] ?? $this->generateSurveyNumber();
            $data['created_by'] = $data['created_by'] ?? auth()->id();
            $data['status'] = $data['status'] ?? SurveyStatus::Draft->value;

            $data['structure'] = $data['structure'] ?? $this->buildStructureSnapshot($data['survey_template_id'] ?? null);

            $survey = Survey::create($data);

            // Pre-create empty responses for all items
            $this->initResponses($survey);

            return $survey;
        });
    }

    /**
     * Snapshot struktur template (kategori -> sub -> grup -> item) ke array.
     * Disimpan sekali saat survey dibuat — perubahan template setelahnya
     * tidak memengaruhi survey yang sudah ada.
     */
    public function buildStructureSnapshot(?int $templateId): ?array
    {
        if (! $templateId) {
            return null;
        }

        $template = SurveyTemplate::with('categories.subCategories.itemGroups.items')->find($templateId);

        if (! $template) {
            return null;
        }

        return [
            'template_id' => $template->id,
            'template_name' => $template->name,
            'snapshot_at' => now()->toIso8601String(),
            'categories' => $template->categories->sortBy('order_num')->map(fn ($cat) => [
                'id' => $cat->id,
                'label' => $cat->label,
                'order_num' => $cat->order_num,
                'subCategories' => $cat->subCategories->sortBy('order_num')->map(fn ($sc) => [
                    'id' => $sc->id,
                    'name' => $sc->name,
                    'order_num' => $sc->order_num,
                    'itemGroups' => $sc->itemGroups->sortBy('order_num')->map(fn ($ig) => [
                        'id' => $ig->id,
                        'name' => $ig->name,
                        'order_num' => $ig->order_num,
                        'items' => $ig->items->sortBy('order_num')->map(fn ($item) => [
                            'id' => $item->id,
                            'name' => $item->name,
                            'order_num' => $item->order_num,
                            'item_type' => $item->item_type->value,
                            'score_labels' => $item->score_labels ?? ['C', 'V'],
                            'has_date_fields' => (bool) $item->has_date_fields,
                        ])->values()->all(),
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * Hydrate snapshot JSON menjadi tree object dengan shape yang sama
     * seperti model template (dipakai komponen form/show).
     */
    public function hydrateStructure(?array $structure): Collection
    {
        return collect($structure['categories'] ?? [])->map(function ($cat) {
            $cat = (object) $cat;
            $cat->subCategories = collect($cat->subCategories ?? [])->map(function ($sc) {
                $sc = (object) $sc;
                $sc->itemGroups = collect($sc->itemGroups ?? [])->map(function ($ig) {
                    $ig = (object) $ig;
                    $ig->items = collect($ig->items ?? [])->map(function ($item) {
                        $item = (object) $item;
                        $item->item_type = SurveyItemType::from($item->item_type);
                        $item->score_labels = $item->score_labels ?? ['C', 'V'];
                        $item->has_date_fields = (bool) ($item->has_date_fields ?? false);

                        return $item;
                    });

                    return $ig;
                });

                return $sc;
            });

            return $cat;
        });
    }

    /**
     * Timestamp struktur template yang lebih baru dari snapshot survey.
     * Null bila template dihapus, belum ada penanda perubahan struktur,
     * atau snapshot survey masih baru. structure_updated_at (bukan
     * updated_at) dipakai agar rename/upload template laporan tidak
     * memicu false positive.
     */
    public function structureSnapshotOutdatedAt(Survey $survey): ?Carbon
    {
        $template = $survey->relationLoaded('template')
            ? $survey->template
            : SurveyTemplate::find($survey->survey_template_id);
        $templateUpdatedAt = $template?->structure_updated_at;
        $snapshotAt = $survey->structure['snapshot_at'] ?? null;

        if (! $templateUpdatedAt || ! $snapshotAt) {
            return null;
        }

        return $templateUpdatedAt->gt(Carbon::parse($snapshotAt)) ? $templateUpdatedAt : null;
    }

    /**
     * Diff snapshot tersimpan vs struktur template terkini (merge by id).
     * Dipakai untuk preview sebelum apply: item baru/diubah/dihapus, plus
     * jumlah jawaban & catatan grup yang ikut hilang bersama node terhapus.
     */
    public function diffStructureSnapshot(Survey $survey): ?array
    {
        $old = $survey->structure;
        $fresh = $this->buildStructureSnapshot($survey->survey_template_id);

        if (! $old || ! $fresh) {
            return null;
        }

        $oldItems = $this->structureItemsById($old);
        $newItems = $this->structureItemsById($fresh);
        $oldGroupIds = $this->structureItemGroupIds($old);
        $newGroupIds = $this->structureItemGroupIds($fresh);

        $added = $newItems->keys()->diff($oldItems->keys());
        $removedIds = $oldItems->keys()->diff($newItems->keys());
        $changed = $newItems->keys()->intersect($oldItems->keys())
            ->filter(fn ($id) => $this->structureItemChanged($oldItems->get($id), $newItems->get($id)));

        $removedGroupIds = $oldGroupIds->diff($newGroupIds);

        // Jawaban "hilang" = baris respon berisi data pada item terhapus —
        // baris kosong ikut dihapus tapi bukan kehilangan data.
        $responsesLost = $removedIds->isEmpty() ? 0 : SurveyResponse::where('survey_id', $survey->id)
            ->whereIn('survey_item_id', $removedIds)
            ->get()
            ->filter(fn ($r) => $this->surveyResponseHasData($r))
            ->count();

        $notesLost = $removedGroupIds->isEmpty() ? 0 : SurveyGroupNote::where('survey_id', $survey->id)
            ->whereIn('survey_item_group_id', $removedGroupIds)
            ->count();

        return [
            'snapshot_at' => $old['snapshot_at'] ?? null,
            'added' => $added->map(fn ($id) => $newItems->get($id)['name'])->values()->all(),
            'changed' => $changed->map(fn ($id) => $newItems->get($id)['name'])->values()->all(),
            'removed' => $removedIds->map(fn ($id) => $oldItems->get($id)['name'])->values()->all(),
            'responses_lost' => $responsesLost,
            'notes_lost' => $notesLost,
        ];
    }

    /**
     * Terapkan snapshot terbaru dari template ke survey (merge by id):
     * item baru dibuatkan baris respon kosong, item terhapus beserta
     * jawabannya dihapus, catatan grup yatim dibersihkan, skor CAP
     * dihitung ulang, dan DOCX hasil generate ditandai basi.
     */
    public function applyStructureSnapshot(Survey $survey): void
    {
        DB::transaction(function () use ($survey) {
            $fresh = $this->buildStructureSnapshot($survey->survey_template_id);

            if (! $fresh) {
                throw new \RuntimeException('Struktur template tidak tersedia.');
            }

            $newItemIds = $this->structureItemsById($fresh)->keys();
            $newGroupIds = $this->structureItemGroupIds($fresh);

            // Baris respon kosong untuk item baru di snapshot terbaru.
            $existingIds = SurveyResponse::where('survey_id', $survey->id)->pluck('survey_item_id');
            $missingRows = $newItemIds->diff($existingIds)->map(fn ($id) => [
                'survey_id' => $survey->id,
                'survey_item_id' => $id,
                'scores' => null,
                'avg_score' => null,
                'date_issued' => null,
                'date_expired' => null,
            ]);
            foreach ($missingRows->chunk(500) as $chunk) {
                DB::table('survey_responses')->insert($chunk->all());
            }

            SurveyResponse::where('survey_id', $survey->id)
                ->whereNotIn('survey_item_id', $newItemIds->all())
                ->delete();
            SurveyGroupNote::where('survey_id', $survey->id)
                ->whereNotIn('survey_item_group_id', $newGroupIds->all())
                ->delete();

            $survey->structure = $fresh;
            $survey->save();

            $this->recalculateOverall($survey->id);

            $report = $survey->report;
            if ($report) {
                app(SurveyReportService::class)->markGeneratedFileOutdated($report);
                $report->save();
            }
        });
    }

    /**
     * Preview ganti template form. Item dicocokkan by PATH
     * (kategori › sub › grup › item, bukan id — id item antar-template
     * berbeda) sehingga jawaban item yang sama dipertahankan.
     * Null bila snapshot survey atau struktur template tujuan tidak ada.
     */
    public function previewTemplateSwitch(Survey $survey, int $newTemplateId): ?array
    {
        $old = $survey->structure;
        $fresh = $this->buildStructureSnapshot($newTemplateId);

        if (! $old || ! $fresh) {
            return null;
        }

        $oldItems = $this->structureItemsByPath($old);
        $newItems = $this->structureItemsByPath($fresh);

        $matched = $newItems->keys()->intersect($oldItems->keys());
        $added = $newItems->keys()->diff($oldItems->keys());
        $removed = $oldItems->keys()->diff($newItems->keys());

        $removedItemIds = $removed->map(fn ($p) => $oldItems->get($p)['id']);
        $oldGroups = $this->structureGroupsByPath($old);
        $removedGroupIds = $oldGroups->keys()
            ->diff($this->structureGroupsByPath($fresh)->keys())
            ->map(fn ($p) => $oldGroups->get($p)['id']);

        $responsesLost = $removedItemIds->isEmpty() ? 0 : SurveyResponse::where('survey_id', $survey->id)
            ->whereIn('survey_item_id', $removedItemIds)
            ->get()
            ->filter(fn ($r) => $this->surveyResponseHasData($r))
            ->count();

        $notesLost = $removedGroupIds->isEmpty() ? 0 : SurveyGroupNote::where('survey_id', $survey->id)
            ->whereIn('survey_item_group_id', $removedGroupIds)
            ->count();

        // Section report (finding_/saran_{catId}) & dokumentasi foto ter-keyed
        // by id kategori — di-remap by label; yang tak cocok ikut hilang.
        $catIdRemap = $this->templateSwitchCategoryIdMap($old, $fresh);
        $report = $survey->report;
        $sectionsLost = $report
            ? $report->sections->filter(fn ($s) => ($cid = $this->sectionCategoryId($s->key)) !== null
                && ! isset($catIdRemap[$cid]))->count()
            : 0;
        $docsLost = $report
            ? $report->documentations->filter(fn ($d) => ! isset($catIdRemap[$d->survey_category_id]))->count()
            : 0;

        return [
            'template_id' => $newTemplateId,
            'from_template' => $old['template_name'] ?? $survey->template?->name,
            'to_template' => $fresh['template_name'] ?? null,
            'matched' => $matched->count(),
            'added' => $added->map(fn ($p) => $newItems->get($p)['name'] ?? '')->values()->all(),
            'removed' => $removed->map(fn ($p) => $oldItems->get($p)['name'] ?? '')->values()->all(),
            'responses_lost' => $responsesLost,
            'notes_lost' => $notesLost,
            'sections_lost' => $sectionsLost,
            'docs_lost' => $docsLost,
        ];
    }

    /**
     * Ganti template form survey: struktur diambil dari template tujuan,
     * jawaban/catatan/section/dokumentasi yang path-nya cocok di-remap ke
     * id node baru, yang tak cocok dihapus. Satu transaksi; skor CAP
     * dihitung ulang dan DOCX hasil generate ditandai basi.
     */
    public function switchTemplate(Survey $survey, int $newTemplateId): void
    {
        DB::transaction(function () use ($survey, $newTemplateId) {
            $fresh = $this->buildStructureSnapshot($newTemplateId);

            if (! $fresh) {
                throw new \RuntimeException('Struktur template tidak tersedia.');
            }

            $old = $survey->structure ?? [];
            $oldItems = $this->structureItemsByPath($old);
            $newItems = $this->structureItemsByPath($fresh);

            // Map id item baru => id item lama (yang path-nya cocok).
            $itemIdRemap = $newItems->keys()
                ->intersect($oldItems->keys())
                ->mapWithKeys(fn ($p) => [$newItems->get($p)['id'] => $oldItems->get($p)['id']]);

            // Response dibangun ulang: matched menyalin data lama ke id baru,
            // item baru dapat baris kosong, sisanya terhapus.
            $existing = DB::table('survey_responses')
                ->where('survey_id', $survey->id)->get()->keyBy('survey_item_id');
            $rows = $newItems->map(function ($item) use ($survey, $existing, $itemIdRemap) {
                $src = isset($itemIdRemap[$item['id']]) ? $existing->get($itemIdRemap[$item['id']]) : null;

                return [
                    'survey_id' => $survey->id,
                    'survey_item_id' => $item['id'],
                    'scores' => $src?->scores,
                    'avg_score' => $src?->avg_score,
                    'date_issued' => $src?->date_issued,
                    'date_expired' => $src?->date_expired,
                    'qty' => $src?->qty,
                    'specification' => $src?->specification,
                ];
            })->values();

            DB::table('survey_responses')->where('survey_id', $survey->id)->delete();
            foreach ($rows->chunk(500) as $chunk) {
                DB::table('survey_responses')->insert($chunk->all());
            }

            // Catatan grup di-remap by path kategori › sub › grup.
            $oldGroups = $this->structureGroupsByPath($old);
            $newGroups = $this->structureGroupsByPath($fresh);
            $groupIdRemap = $newGroups->keys()
                ->intersect($oldGroups->keys())
                ->mapWithKeys(fn ($p) => [$newGroups->get($p)['id'] => $oldGroups->get($p)['id']])
                ->flip(); // id grup lama => id grup baru

            $noteRows = DB::table('survey_group_notes')
                ->where('survey_id', $survey->id)->get()
                ->filter(fn ($n) => isset($groupIdRemap[$n->survey_item_group_id]))
                ->map(fn ($n) => [
                    'survey_id' => $survey->id,
                    'survey_item_group_id' => $groupIdRemap[$n->survey_item_group_id],
                    'note' => $n->note,
                    'order_num' => $n->order_num,
                    'created_at' => $n->created_at,
                    'updated_at' => $n->updated_at,
                ])->values();

            DB::table('survey_group_notes')->where('survey_id', $survey->id)->delete();
            foreach ($noteRows->chunk(500) as $chunk) {
                DB::table('survey_group_notes')->insert($chunk->all());
            }

            $this->remapReportArtifacts($survey, $this->templateSwitchCategoryIdMap($old, $fresh));

            $survey->survey_template_id = $newTemplateId;
            $survey->structure = $fresh;
            $survey->save();

            $this->recalculateOverall($survey->id);

            $report = $survey->report;
            if ($report) {
                app(SurveyReportService::class)->markGeneratedFileOutdated($report);
                $report->save();
            }
        });
    }

    /**
     * Remap artefak laporan yang ter-keyed by id kategori snapshot:
     * section finding_/saran_ dan dokumentasi foto — cocokkan by label
     * kategori; yang tak cocok dihapus (file dokumentasi ikut dibersihkan).
     */
    protected function remapReportArtifacts(Survey $survey, array $catIdRemap): void
    {
        $report = $survey->report;

        if (! $report) {
            return;
        }

        // Section finding_/saran_: dua fase rename (temp lalu final) agar
        // tidak melanggar unique key saat terjadi swap antar id kategori.
        $sections = DB::table('survey_report_sections')
            ->where('survey_report_id', $report->id)->get();
        $kept = [];
        foreach ($sections as $s) {
            $catId = $this->sectionCategoryId($s->key);
            if ($catId === null || ! isset($catIdRemap[$catId])) {
                continue;
            }
            $newKey = explode('_', $s->key, 2)[0].'_'.$catIdRemap[$catId];
            // Klaim pertama menang bila dua kategori lama punya label sama.
            if (! in_array($newKey, $kept, true)) {
                $kept[$s->id] = $newKey;
            }
        }
        DB::table('survey_report_sections')->where('survey_report_id', $report->id)
            ->where(fn ($q) => $q->where('key', 'like', 'finding_%')->orWhere('key', 'like', 'saran_%'))
            ->whereNotIn('id', array_keys($kept))->delete();
        foreach ($kept as $id => $newKey) {
            DB::table('survey_report_sections')->where('id', $id)
                ->update(['key' => '__tmp_'.$id, 'updated_at' => now()]);
        }
        foreach ($kept as $id => $newKey) {
            DB::table('survey_report_sections')->where('id', $id)
                ->update(['key' => $newKey, 'updated_at' => now()]);
        }

        // Dokumentasi foto: id kategori di-remap; yatim dihapus + filenya.
        $docs = $report->documentations()->get();
        $claimed = [];
        foreach ($docs as $doc) {
            $newCatId = $catIdRemap[$doc->survey_category_id] ?? null;
            if ($newCatId === null || isset($claimed[$newCatId])) {
                app(FileStorageService::class)->delete($doc->file_path);
                $doc->delete();

                continue;
            }
            $claimed[$newCatId] = true;
            DB::table('survey_report_documentations')->where('id', $doc->id)
                ->update(['survey_category_id' => 9_000_000_000 + $doc->id]);
        }
        foreach ($docs as $doc) {
            if (! $doc->exists) {
                continue;
            }
            DB::table('survey_report_documentations')->where('id', $doc->id)
                ->update(['survey_category_id' => $catIdRemap[$doc->getOriginal('survey_category_id')]]);
        }
    }

    /**
     * Map id kategori lama => baru berdasar label yang sama (normalized).
     */
    protected function templateSwitchCategoryIdMap(array $old, array $new): array
    {
        $newByLabel = collect($new['categories'] ?? [])
            ->mapWithKeys(fn ($c) => [$this->normalizeNodeName($c['label'] ?? '') => $c['id']]);

        $map = [];
        foreach ($old['categories'] ?? [] as $c) {
            $label = $this->normalizeNodeName($c['label'] ?? '');
            if (isset($newByLabel[$label])) {
                $map[$c['id']] = $newByLabel[$label];
            }
        }

        return $map;
    }

    /**
     * Id kategori dari key section dinamis finding_{id} / saran_{id}.
     */
    protected function sectionCategoryId(string $key): ?int
    {
        return preg_match('/^(?:finding|saran)_(\d+)$/', $key, $m) ? (int) $m[1] : null;
    }

    /**
     * Baris respon dianggap berisi data (bukan placeholder kosong) bila
     * salah satu field jawaban terisi.
     */
    protected function surveyResponseHasData(SurveyResponse $r): bool
    {
        return $r->avg_score !== null
            || $r->qty !== null
            || $r->date_issued !== null
            || $r->date_expired !== null
            || filled($r->specification)
            || collect($r->scores ?? [])->contains(fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Normalisasi nama node struktur untuk perbandingan antar template.
     */
    protected function normalizeNodeName(?string $name): string
    {
        return mb_strtolower(trim((string) $name));
    }

    /**
     * Kumpulkan item snapshot sebagai map path => atribut — dipakai untuk
     * merge ganti template (id item antar-template tidak bisa dicocokkan).
     */
    protected function structureItemsByPath(array $structure): Collection
    {
        return collect($structure['categories'] ?? [])->flatMap(function ($cat) {
            return collect($cat['subCategories'] ?? [])->flatMap(function ($sc) use ($cat) {
                return collect($sc['itemGroups'] ?? [])->flatMap(function ($ig) use ($cat, $sc) {
                    return collect($ig['items'] ?? [])->mapWithKeys(fn ($item) => [
                        implode('›', array_map(fn ($v) => $this->normalizeNodeName($v), [
                            $cat['label'] ?? '', $sc['name'] ?? '', $ig['name'] ?? '', $item['name'] ?? '',
                        ])) => $item,
                    ]);
                });
            });
        });
    }

    /**
     * Kumpulkan grup item snapshot sebagai map path => atribut.
     */
    protected function structureGroupsByPath(array $structure): Collection
    {
        return collect($structure['categories'] ?? [])->flatMap(function ($cat) {
            return collect($cat['subCategories'] ?? [])->flatMap(function ($sc) use ($cat) {
                return collect($sc['itemGroups'] ?? [])->mapWithKeys(fn ($ig) => [
                    implode('›', array_map(fn ($v) => $this->normalizeNodeName($v), [
                        $cat['label'] ?? '', $sc['name'] ?? '', $ig['name'] ?? '',
                    ])) => $ig,
                ]);
            });
        });
    }

    /**
     * Kumpulkan item snapshot sebagai map id => atribut (merge by id).
     */
    protected function structureItemsById(array $structure): Collection
    {
        return collect($structure['categories'] ?? [])
            ->flatMap(fn ($cat) => $cat['subCategories'] ?? [])
            ->flatMap(fn ($sc) => $sc['itemGroups'] ?? [])
            ->flatMap(fn ($ig) => $ig['items'] ?? [])
            ->keyBy('id');
    }

    /**
     * Id grup item dalam snapshot — referensi survey_group_notes.
     */
    protected function structureItemGroupIds(array $structure): Collection
    {
        return collect($structure['categories'] ?? [])
            ->flatMap(fn ($cat) => $cat['subCategories'] ?? [])
            ->flatMap(fn ($sc) => $sc['itemGroups'] ?? [])
            ->pluck('id');
    }

    /**
     * Item dianggap berubah bila nama/tipe/label skor/flag tanggal beda
     * (order_num diabaikan — reorder tidak mengubah data jawaban).
     */
    protected function structureItemChanged(array $old, array $new): bool
    {
        return ($old['name'] ?? '') !== ($new['name'] ?? '')
            || ($old['item_type'] ?? null) !== ($new['item_type'] ?? null)
            || ($old['score_labels'] ?? ['C', 'V']) !== ($new['score_labels'] ?? ['C', 'V'])
            || (bool) ($old['has_date_fields'] ?? false) !== (bool) ($new['has_date_fields'] ?? false);
    }

    public function initResponses(Survey $survey): void
    {
        // Id item diambil dari snapshot — selalu konsisten dengan structure.
        $itemIds = collect($survey->structure['categories'] ?? [])
            ->flatMap(fn ($cat) => $cat['subCategories'] ?? [])
            ->flatMap(fn ($sc) => $sc['itemGroups'] ?? [])
            ->flatMap(fn ($ig) => collect($ig['items'] ?? [])->pluck('id'));
        $rows = $itemIds->map(fn ($id) => [
            'survey_id' => $survey->id,
            'survey_item_id' => $id,
            'scores' => null,
            'avg_score' => null,
            'date_issued' => null,
            'date_expired' => null,
        ])->toArray();

        // Chunk to avoid huge inserts
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('survey_responses')->insert($chunk);
        }
    }

    /**
     * Duplikasi survey TANPA value respon: header disalin, struktur
     * memakai snapshot milik survey sumber (ikut editan per-survey),
     * respon dibuat kosong via pipeline create() yang sama.
     */
    public function duplicateWithoutValues(Survey $source, ?SurveyFolder $folder): Survey
    {
        return $this->create([
            'ship_id' => $source->ship_id,
            'survey_template_id' => $source->survey_template_id,
            'survey_folder_id' => $folder?->id,
            'structure' => $source->structure,
            'survey_date' => $source->survey_date,
            'surveyor' => $source->surveyor,
            'location' => $source->location,
            'notes' => $source->notes,
        ]);
    }

    public function update(Survey $survey, array $data): Survey
    {
        DB::transaction(function () use ($survey, $data) {
            $survey->update($data);
        });

        return $survey->fresh();
    }

    /**
     * Simpan survey (create/update + responses + notes) SEKALIGUS menimpa
     * master data kapal dari ship_snapshot — satu transaksi atomic, dipakai
     * saat status completed dan user mengonfirmasi modal sinkron. Bila
     * sinkron kapal gagal, survey ikut rollback (tidak tersimpan setengah).
     */
    public function saveWithShipSync(?Survey $survey, array $data, array $responses, array $groupNotes = []): Survey
    {
        return DB::transaction(function () use ($survey, $data, $responses, $groupNotes) {
            $survey = $survey ? $this->update($survey, $data) : $this->create($data);

            $this->saveResponses($survey->id, $responses, $groupNotes);
            app(ShipService::class)->applySnapshotFromSurvey($survey->fresh());

            return $survey->fresh();
        });
    }

    public function delete(Survey $survey): void
    {
        $survey->delete();
    }

    /**
     * Ajukan permintaan akses edit ke pemilik survey. Re-request setelah
     * ditolak me-reset record ke pending (unik per survey-user).
     */
    public function requestEditAccess(Survey $survey, User $requester): SurveyAccessRequest
    {
        $request = DB::transaction(function () use ($survey, $requester) {
            return SurveyAccessRequest::updateOrCreate(
                ['survey_id' => $survey->id, 'user_id' => $requester->id],
                [
                    'status' => SurveyAccessStatus::Pending,
                    'decided_by' => null,
                    'decided_at' => null,
                ]
            );
        });

        if ($survey->created_by) {
            NotificationService::send(
                $survey->created_by,
                'Permintaan Akses Edit Survey',
                "{$requester->name} meminta akses edit untuk survey {$survey->survey_number}.",
                'warning',
                null,
                route('surveys.show', $survey)
            );
        }

        return $request;
    }

    /**
     * Setujui/tolak permintaan akses. Dipanggil setelah authorize 'manageAccess'.
     */
    public function decideAccessRequest(SurveyAccessRequest $request, bool $approve, User $decider): void
    {
        DB::transaction(function () use ($request, $approve, $decider) {
            $request->update([
                'status' => $approve ? SurveyAccessStatus::Approved : SurveyAccessStatus::Rejected,
                'decided_by' => $decider->id,
                'decided_at' => now(),
            ]);
        });

        $survey = $request->survey;
        NotificationService::send(
            $request->user_id,
            'Permintaan Akses Edit '.($approve ? 'Disetujui' : 'Ditolak'),
            $approve
                ? "Anda kini dapat mengedit survey {$survey->survey_number}."
                : "Permintaan akses edit untuk survey {$survey->survey_number} ditolak oleh pemilik.",
            $approve ? 'success' : 'danger',
            null,
            $approve ? route('surveys.show', $survey) : null
        );
    }

    /**
     * Pembatalan permintaan akses oleh pemohon sendiri saat masih pending.
     * Pemilik mendapat notifikasi realtime (sama seperti saat pengajuan).
     */
    public function cancelEditAccess(SurveyAccessRequest $request, User $requester): void
    {
        DB::transaction(fn () => $request->delete());

        $survey = $request->survey;
        if ($survey->created_by) {
            NotificationService::send(
                $survey->created_by,
                'Permintaan Akses Edit Dibatalkan',
                "{$requester->name} membatalkan permintaan akses edit untuk survey {$survey->survey_number}.",
                'info',
                null,
                route('surveys.show', $survey)
            );
        }
    }

    /**
     * Cabut akses kolaborator yang sudah disetujui. Dipanggil setelah
     * authorize 'manageAccess'.
     */
    public function revokeAccess(SurveyAccessRequest $request): void
    {
        DB::transaction(fn () => $request->delete());

        $survey = $request->survey;
        NotificationService::send(
            $request->user_id,
            'Akses Edit Survey Dicabut',
            "Akses edit Anda untuk survey {$survey->survey_number} telah dicabut oleh pemilik.",
            'warning',
            null,
            route('surveys.show', $survey)
        );
    }

    public function saveResponse(int $surveyId, int $itemId, array $data): void
    {
        $scores = $data['scores'] ?? [];
        $avgScore = $scores ? $this->calculateItemAvg($scores) : null;

        SurveyResponse::updateOrCreate(
            ['survey_id' => $surveyId, 'survey_item_id' => $itemId],
            [
                'scores' => $scores ?: null,
                'avg_score' => $avgScore,
                'date_issued' => ($data['date_issued'] ?? null) ?: null,
                'date_expired' => ($data['date_expired'] ?? null) ?: null,
                'qty' => isset($data['qty']) && $data['qty'] !== '' ? (int) $data['qty'] : null,
                'specification' => ($data['specification'] ?? null) ?: null,
            ]
        );
    }

    public function saveResponses(int $surveyId, array $responses, array $groupNotes = []): void
    {
        DB::transaction(function () use ($surveyId, $responses, $groupNotes) {
            $this->pruneOrphanedData($surveyId);
            foreach ($responses as $itemId => $data) {
                $this->saveResponse($surveyId, (int) $itemId, $data);
            }
            $this->saveGroupNotes($surveyId, $groupNotes);
            $this->recalculateOverall($surveyId);
        });
    }

    /**
     * Hapus responses & group notes yang merujuk node di luar structure
     * tersimpan (mis. setelah node struktur dihapus pada edit survey).
     */
    protected function pruneOrphanedData(int $surveyId): void
    {
        $structure = Survey::findOrFail($surveyId)->structure ?? [];

        $itemIds = [];
        $groupIds = [];
        foreach ($structure['categories'] ?? [] as $cat) {
            foreach ($cat['subCategories'] ?? [] as $sc) {
                foreach ($sc['itemGroups'] ?? [] as $ig) {
                    $groupIds[] = $ig['id'];
                    foreach ($ig['items'] ?? [] as $item) {
                        $itemIds[] = $item['id'];
                    }
                }
            }
        }

        SurveyResponse::where('survey_id', $surveyId)->whereNotIn('survey_item_id', $itemIds)->delete();
        SurveyGroupNote::where('survey_id', $surveyId)->whereNotIn('survey_item_group_id', $groupIds)->delete();
    }

    /**
     * Save notes attached to item groups (dynamic list per item group).
     * Rows are anonymous — delete + re-insert keeps order_num consistent.
     * Empty notes are skipped so no dead rows remain.
     */
    public function saveGroupNotes(int $surveyId, array $groupNotes): void
    {
        foreach ($groupNotes as $itemGroupId => $notes) {
            $itemGroupId = (int) $itemGroupId;

            SurveyGroupNote::where('survey_id', $surveyId)
                ->where('survey_item_group_id', $itemGroupId)
                ->delete();

            $orderNum = 0;
            foreach ((array) $notes as $note) {
                $note = trim((string) $note);
                if ($note === '') {
                    continue;
                }

                SurveyGroupNote::create([
                    'survey_id' => $surveyId,
                    'survey_item_group_id' => $itemGroupId,
                    'note' => $note,
                    'order_num' => $orderNum++,
                ]);
            }
        }
    }

    /**
     * Rata-rata dari daftar nilai (null di-skip). Null jika list kosong.
     */
    protected function avgOfList(array $avgs): ?float
    {
        $avgs = array_values(array_filter($avgs, fn ($v) => $v !== null));

        return $avgs !== [] ? round(array_sum($avgs) / count($avgs), 2) : null;
    }

    /**
     * Item group average dari responses ter-keyed by survey_item_id.
     * Dipakai bersama oleh SurveyShow (UI) dan report builder (DOCX).
     */
    public function itemGroupAvg(object $itemGroup, Collection $responses): ?float
    {
        $itemAvgs = [];
        foreach ($itemGroup->items as $item) {
            $avg = $responses->get($item->id)?->avg_score;
            if ($avg !== null) {
                $itemAvgs[] = (float) $avg;
            }
        }

        return $this->avgOfList($itemAvgs);
    }

    /**
     * Sub-category average (average of item group averages).
     */
    public function subCategoryAvg(object $subCat, Collection $responses): ?float
    {
        return $this->avgOfList(
            $subCat->itemGroups->map(fn ($ig) => $this->itemGroupAvg($ig, $responses))->all()
        );
    }

    /**
     * Category average (average of sub-category averages).
     */
    public function categoryAvg(object $cat, Collection $responses): ?float
    {
        return $this->avgOfList(
            $cat->subCategories->map(fn ($sc) => $this->subCategoryAvg($sc, $responses))->all()
        );
    }

    /**
     * Overall average (average of category averages).
     */
    public function overallAvg(Collection $categories, Collection $responses): ?float
    {
        return $this->avgOfList(
            $categories->map(fn ($cat) => $this->categoryAvg($cat, $responses))->all()
        );
    }

    /**
     * Ringkasan CAP per template form untuk export executive summary.
     * Satu grup per template (sheet); kolom = union kategori/sub-kategori
     * dari seluruh snapshot survey dalam grup (dedup by id, urutan mengikuti
     * survey terbaru dulu); tiap baris = survey terbaru per kapal dengan
     * avg sub-kategori + total kategori (null => tampil '-').
     */
    public function capSummaryGroups(Collection $surveys): array
    {
        // Survey terbaru per kapal (survey_date desc, id desc sebagai tie-break).
        // Identitas kapal = ship_id; survey "Kapal Baru" (ship_id null) di-dedup
        // per nama di ship_snapshot — jangan collapse semuanya jadi satu baris.
        $latest = $surveys
            ->sortByDesc(fn ($s) => [optional($s->survey_date)->timestamp ?? 0, $s->id])
            ->unique(fn ($s) => $s->ship_id ?? 'snap:'.mb_strtolower(trim((string) $s->shipSnapshotValue('name', ''))))
            ->values();

        // Responses semua survey sekaligus (hindari N+1).
        $responsesBySurvey = SurveyResponse::whereIn('survey_id', $latest->pluck('id'))
            ->get()
            ->groupBy('survey_id')
            ->map(fn ($rows) => $rows->keyBy('survey_item_id'));

        $categoriesCache = $latest->mapWithKeys(fn ($s) => [$s->id => $this->hydrateStructure($s->structure)]);

        $latestFirst = fn ($s) => [optional($s->survey_date)->timestamp ?? 0, $s->id];

        return $latest
            ->groupBy(fn ($s) => $s->template?->name ?? 'Tanpa Template')
            ->sortKeys()
            ->map(function ($group) use ($categoriesCache, $responsesBySurvey, $latestFirst) {
                // Union kategori & sub-kategori lintas snapshot, keyed by id
                // agar node yang sama tidak dobel; label/order_num dari
                // survey terbaru, lalu diurutkan ulang by order_num.
                $merged = [];
                foreach ($group->sortByDesc($latestFirst) as $survey) {
                    foreach ($categoriesCache->get($survey->id) ?? collect() as $cat) {
                        if (! isset($merged[$cat->id])) {
                            $merged[$cat->id] = [
                                'id' => $cat->id,
                                'label' => $cat->label,
                                'order_num' => $cat->order_num ?? 0,
                                'subs' => [],
                            ];
                        }
                        foreach ($cat->subCategories as $sc) {
                            $merged[$cat->id]['subs'][$sc->id] ??= [
                                'id' => $sc->id,
                                'name' => $sc->name,
                                'order_num' => $sc->order_num ?? 0,
                            ];
                        }
                    }
                }

                $columns = collect($merged)
                    ->sortBy('order_num')
                    ->values()
                    ->map(fn ($cat, $i) => [
                        'id' => $cat['id'],
                        'label' => to_roman($i + 1).'. '.strtoupper((string) $cat['label']),
                        'subIds' => collect($cat['subs'])->sortBy('order_num')->pluck('id')->all(),
                        'subs' => collect($cat['subs'])
                            ->sortBy('order_num')
                            ->values()
                            ->map(fn ($sc, $j) => ($j + 1).'. '.$sc['name'])
                            ->push('Total')
                            ->all(),
                    ])
                    ->all();

                $rows = $group
                    ->sortBy(fn ($s) => mb_strtolower($s->ship_display_name ?? ''))
                    ->values()
                    ->map(function ($survey) use ($categoriesCache, $responsesBySurvey, $columns) {
                        $catsById = ($categoriesCache->get($survey->id) ?? collect())->keyBy('id');
                        $responses = $responsesBySurvey->get($survey->id) ?? collect();

                        $values = [];
                        foreach ($columns as $catCol) {
                            $cat = $catsById->get($catCol['id']);
                            $scById = $cat?->subCategories->keyBy('id') ?? collect();
                            foreach ($catCol['subIds'] as $scId) {
                                $sc = $scById->get($scId);
                                $values[] = $sc ? $this->subCategoryAvg($sc, $responses) : null;
                            }
                            $values[] = $cat ? $this->categoryAvg($cat, $responses) : null;
                        }

                        return [
                            'ship_name' => $survey->ship_display_name ?? '-',
                            'ship_type' => $survey->shipSnapshotValue('ship_type') ?? '-',
                            'survey_date' => $survey->survey_date?->format('d/m/Y') ?? '-',
                            'status' => $survey->status->label(),
                            'ship_attrs' => self::shipSnapshotAttrs($survey),
                            'values' => $values,
                        ];
                    })
                    ->all();

                return ['columns' => $columns, 'rows' => $rows];
            })
            ->all();
    }

    /**
     * Particulars kapal dari snapshot survey (fallback relasi ship) untuk
     * kolom "Data Kapal" export CAP — enum di-resolve ke label-nya.
     */
    protected static function shipSnapshotAttrs(Survey $survey): array
    {
        $attrs = [];
        foreach (ShipService::SNAPSHOT_FIELDS as $field) {
            $v = $survey->shipSnapshotValue($field);
            $attrs[$field] = $v instanceof \BackedEnum
                ? (method_exists($v, 'label') ? $v->label() : $v->value)
                : $v;
        }

        return $attrs;
    }

    /**
     * Calculate item average from scores (mirrors Excel =AVERAGE(E:F))
     * Only count numeric scores, ignore null/empty/"-".
     */
    public function calculateItemAvg(?array $scores): ?float
    {
        if (! $scores) {
            return null;
        }
        $values = array_filter($scores, fn ($v) => is_numeric($v) && $v !== '' && $v !== '-');
        if (empty($values)) {
            return null;
        }

        return round(array_sum($values) / count($values), 2);
    }

    /**
     * Recalculate overall CAP score for a survey (mirrors Excel AVERAGE hierarchy).
     * Item avg -> ItemGroup avg -> SubCategory avg -> Category avg -> Overall
     */
    public function recalculateOverall(int $surveyId): ?float
    {
        $survey = Survey::findOrFail($surveyId);
        $structure = $survey->structure ?? [];

        // Rata-rata per item dari responses (id item merujuk snapshot, bukan tabel template)
        $itemAvgs = SurveyResponse::where('survey_id', $surveyId)
            ->whereNotNull('avg_score')
            ->pluck('avg_score', 'survey_item_id');

        if ($itemAvgs->isEmpty() || empty($structure['categories'])) {
            Survey::where('id', $surveyId)->update(['overall_cap_score' => null]);

            return null;
        }

        $catAvgs = [];
        foreach ($structure['categories'] as $cat) {
            $scAvgs = [];
            foreach ($cat['subCategories'] ?? [] as $sc) {
                $igAvgs = [];
                foreach ($sc['itemGroups'] ?? [] as $ig) {
                    $avgs = collect($ig['items'] ?? [])
                        ->map(fn ($item) => $itemAvgs->get($item['id']))
                        ->filter(fn ($v) => $v !== null)
                        ->map(fn ($v) => (float) $v)
                        ->all();
                    if ($avgs !== []) {
                        $igAvgs[] = round(array_sum($avgs) / count($avgs), 2);
                    }
                }
                if ($igAvgs !== []) {
                    $scAvgs[] = round(array_sum($igAvgs) / count($igAvgs), 2);
                }
            }
            if ($scAvgs !== []) {
                $catAvgs[] = round(array_sum($scAvgs) / count($scAvgs), 2);
            }
        }

        // Overall = average of category averages
        $overall = $catAvgs !== [] ? round(array_sum($catAvgs) / count($catAvgs), 2) : null;

        Survey::where('id', $surveyId)->update(['overall_cap_score' => $overall]);

        return $overall;
    }
}
