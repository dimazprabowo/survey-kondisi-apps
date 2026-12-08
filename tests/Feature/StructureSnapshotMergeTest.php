<?php

namespace Tests\Feature;

use App\Enums\FileStatus;
use App\Livewire\Surveys\SurveyForm;
use App\Models\Ship;
use App\Models\Survey;
use App\Models\SurveyCategory;
use App\Models\SurveyFolder;
use App\Models\SurveyGroupNote;
use App\Models\SurveyItem;
use App\Models\SurveyItemGroup;
use App\Models\SurveyReport;
use App\Models\SurveyResponse;
use App\Models\SurveySubCategory;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Services\SurveyReportService;
use App\Services\SurveyService;
use App\Services\SurveyTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class StructureSnapshotMergeTest extends TestCase
{
    use RefreshDatabase;

    protected SurveyTemplate $template;

    protected SurveyItem $itemA;

    protected SurveyItem $itemB;

    protected SurveyItemGroup $itemGroup;

    protected SurveyCategory $category;

    protected SurveySubCategory $subCategory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->template = SurveyTemplate::create([
            'name' => 'Template Test',
            'code' => 'TPL-TEST',
            'is_active' => true,
            'is_default' => true,
        ]);
        $this->category = SurveyCategory::create([
            'survey_template_id' => $this->template->id,
            'label' => 'Kategori Test',
            'order_num' => 1,
        ]);
        $this->subCategory = SurveySubCategory::create([
            'survey_category_id' => $this->category->id,
            'name' => 'Sub Test',
            'order_num' => 1,
        ]);
        $this->itemGroup = SurveyItemGroup::create([
            'survey_sub_category_id' => $this->subCategory->id,
            'name' => 'Grup Test',
            'order_num' => 1,
        ]);
        $this->itemA = SurveyItem::create([
            'survey_item_group_id' => $this->itemGroup->id,
            'name' => 'Item A',
            'item_type' => 'score',
            'score_labels' => ['C', 'V'],
            'order_num' => 1,
        ]);
        $this->itemB = SurveyItem::create([
            'survey_item_group_id' => $this->itemGroup->id,
            'name' => 'Item B',
            'item_type' => 'score',
            'score_labels' => ['C', 'V'],
            'order_num' => 2,
        ]);

        Ship::create(['name' => 'Kapal Test', 'status' => 'active']);
    }

    protected function createSurvey(): Survey
    {
        return (new SurveyService)->create([
            'ship_id' => Ship::first()->id,
            'survey_template_id' => $this->template->id,
            'survey_date' => now()->format('Y-m-d'),
            'status' => 'draft',
        ]);
    }

    /**
     * Payload saveStructure: ig1 tetap (item A diubah nama, item B dihapus,
     * item baru tanpa id ditambahkan).
     */
    protected function structurePayloadAfterEdit(): array
    {
        return [[
            'id' => $this->category->id,
            'label' => 'Kategori Test',
            'order_num' => 1,
            'sub_categories' => [[
                'id' => $this->subCategory->id,
                'name' => 'Sub Test',
                'order_num' => 1,
                'item_groups' => [[
                    'id' => $this->itemGroup->id,
                    'name' => 'Grup Test',
                    'order_num' => 1,
                    'items' => [
                        ['id' => $this->itemA->id, 'name' => 'Item A (Revisi)', 'item_type' => 'score', 'score_labels' => ['C', 'V'], 'has_date_fields' => false, 'order_num' => 1],
                        ['id' => null, 'name' => 'Item C Baru', 'item_type' => 'score', 'score_labels' => ['C', 'V'], 'has_date_fields' => false, 'order_num' => 2],
                    ],
                ]],
            ]],
        ]];
    }

    public function test_save_structure_bumps_structure_updated_at(): void
    {
        $this->assertNull($this->template->structure_updated_at);

        (new SurveyTemplateService)->saveStructure($this->template, $this->structurePayloadAfterEdit());

        $this->assertNotNull($this->template->fresh()->structure_updated_at);
    }

    public function test_stale_check_abaikan_survey_tanpa_perubahan_struktur(): void
    {
        $survey = $this->createSurvey();

        $this->assertNull((new SurveyService)->structureSnapshotOutdatedAt($survey));
    }

    public function test_stale_check_terdeteksi_setelah_struktur_berubah(): void
    {
        $survey = $this->createSurvey();

        // Presisi timestamp SQLite = detik — majukan waktu agar pasti lebih
        // baru dari snapshot_at survey.
        $this->travel(1)->minutes();
        (new SurveyTemplateService)->saveStructure($this->template, $this->structurePayloadAfterEdit());

        $this->assertNotNull((new SurveyService)->structureSnapshotOutdatedAt($survey->fresh()));
    }

    public function test_diff_menghitung_added_changed_removed_dan_jawaban_hilang(): void
    {
        $survey = $this->createSurvey();
        SurveyResponse::where('survey_id', $survey->id)
            ->where('survey_item_id', $this->itemB->id)
            ->update(['avg_score' => 3, 'scores' => ['C' => '3', 'V' => '3']]);

        (new SurveyTemplateService)->saveStructure($this->template, $this->structurePayloadAfterEdit());

        $diff = (new SurveyService)->diffStructureSnapshot($survey->fresh());

        $this->assertSame(['Item C Baru'], $diff['added']);
        $this->assertSame(['Item A (Revisi)'], $diff['changed']);
        $this->assertSame(['Item B'], $diff['removed']);
        $this->assertSame(1, $diff['responses_lost']);
        $this->assertSame(0, $diff['notes_lost']);
    }

    public function test_diff_menghitung_catatan_grup_yang_yatim(): void
    {
        $survey = $this->createSurvey();
        SurveyGroupNote::create([
            'survey_id' => $survey->id,
            'survey_item_group_id' => $this->itemGroup->id,
            'note' => 'Catatan grup',
            'order_num' => 1,
        ]);

        // Ganti grup lama dengan grup baru — item lama ikut hilang semua.
        (new SurveyTemplateService)->saveStructure($this->template, [[
            'id' => $this->category->id,
            'label' => 'Kategori Test',
            'order_num' => 1,
            'sub_categories' => [[
                'id' => $this->subCategory->id,
                'name' => 'Sub Test',
                'order_num' => 1,
                'item_groups' => [[
                    'id' => null,
                    'name' => 'Grup Baru',
                    'order_num' => 1,
                    'items' => [
                        ['id' => null, 'name' => 'Item Pengganti', 'item_type' => 'score', 'score_labels' => ['C', 'V'], 'order_num' => 1],
                    ],
                ]],
            ]],
        ]]);

        $diff = (new SurveyService)->diffStructureSnapshot($survey->fresh());

        $this->assertCount(2, $diff['removed']);
        $this->assertCount(1, $diff['added']);
        $this->assertSame(1, $diff['notes_lost']);
    }

    public function test_apply_merge_menjaga_jawaban_item_tetap(): void
    {
        $survey = $this->createSurvey();
        SurveyResponse::where('survey_id', $survey->id)
            ->where('survey_item_id', $this->itemA->id)
            ->update(['avg_score' => 4, 'scores' => ['C' => '4', 'V' => '4']]);
        SurveyResponse::where('survey_id', $survey->id)
            ->where('survey_item_id', $this->itemB->id)
            ->update(['avg_score' => 2, 'scores' => ['C' => '2', 'V' => '2']]);

        (new SurveyTemplateService)->saveStructure($this->template, $this->structurePayloadAfterEdit());

        $service = new SurveyService;
        $service->applyStructureSnapshot($survey);

        $responses = SurveyResponse::where('survey_id', $survey->id)
            ->get()
            ->keyBy('survey_item_id');

        // Item A tetap + jawabannya utuh; item B hilang; item C baru kosong.
        $this->assertSame(4.0, (float) $responses->get($this->itemA->id)->avg_score);
        $this->assertNull($responses->get($this->itemB->id));
        $newItemId = $responses->keys()->diff([$this->itemA->id, $this->itemB->id])->first();
        $this->assertNotNull($newItemId);
        $this->assertNull($responses->get($newItemId)->avg_score);

        $survey = $survey->fresh();
        $this->assertNull($service->structureSnapshotOutdatedAt($survey));
        // CAP dihitung ulang terhadap set item baru — hanya item A terisi.
        $this->assertSame(4.0, (float) $survey->overall_cap_score);
    }

    public function test_apply_menandai_report_hasil_generate_basi(): void
    {
        $survey = $this->createSurvey();
        SurveyReport::create([
            'survey_id' => $survey->id,
            'report_number' => 'RPT-001',
            'report_title' => 'Laporan',
            'file_path' => 'reports/x.docx',
            'file_status' => FileStatus::Completed,
            'file_processed_at' => now()->subDay(),
        ]);

        (new SurveyTemplateService)->saveStructure($this->template, $this->structurePayloadAfterEdit());
        (new SurveyService)->applyStructureSnapshot($survey);

        $report = $survey->fresh()->report;
        $this->assertNull($report->file_status);
        $this->assertNull($report->file_processed_at);
    }

    public function test_stale_report_template_memakai_owner_efektif(): void
    {
        $survey = $this->createSurvey();
        $report = SurveyReport::create([
            'survey_id' => $survey->id,
            'report_number' => 'RPT-002',
            'report_title' => 'Laporan',
            'file_path' => 'reports/y.docx',
            'file_status' => FileStatus::Completed,
            'file_processed_at' => now()->subDay(),
        ]);
        $service = new SurveyReportService(new SurveyService);

        // Tanpa template custom → template default tidak ikut dicek.
        $this->assertNull($service->staleReportTemplateAt($report));

        // Template form diperbarui setelah generate → basi.
        $this->template->update([
            'report_template_path' => 'templates/custom.docx',
            'report_template_status' => FileStatus::Completed,
            'report_template_processed_at' => now(),
        ]);
        $this->assertNotNull($service->staleReportTemplateAt($report->fresh()));

        // Folder custom (lebih tua dari file) menimpa form → tidak basi.
        $folder = SurveyFolder::create([
            'name' => 'Folder Test',
            'report_template_path' => 'templates/folder.docx',
            'report_template_status' => FileStatus::Completed,
            'report_template_processed_at' => now()->subDays(2),
        ]);
        $survey->update(['survey_folder_id' => $folder->id]);
        $this->assertNull($service->staleReportTemplateAt($report->fresh()));

        // Folder custom lebih baru → basi lagi.
        $folder->update(['report_template_processed_at' => now()]);
        $this->assertNotNull($service->staleReportTemplateAt($report->fresh()));

        // File belum completed → tidak basi.
        $report->update(['file_status' => null, 'file_processed_at' => null]);
        $this->assertNull($service->staleReportTemplateAt($report->fresh()));
    }

    public function test_info_template_laporan_efektif_menampilkan_sumber(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);

        // Default: tidak ada template custom.
        $info = $service->effectiveReportTemplateInfo($survey);
        $this->assertSame('Default', $info['source']);

        // Template form custom → sumber Template Form.
        $this->template->update([
            'report_template_path' => 'templates/custom.docx',
            'report_template_name' => 'template-bki.docx',
            'report_template_status' => FileStatus::Completed,
        ]);
        $info = $service->effectiveReportTemplateInfo($survey->fresh());
        $this->assertSame('Template Form', $info['source']);
        $this->assertSame('template-bki.docx', $info['name']);

        // Folder custom menimpa → sumber Folder.
        $folder = SurveyFolder::create([
            'name' => 'Folder A',
            'report_template_path' => 'templates/folder.docx',
            'report_template_name' => 'template-folder.docx',
            'report_template_status' => FileStatus::Completed,
        ]);
        $survey->update(['survey_folder_id' => $folder->id]);
        $info = $service->effectiveReportTemplateInfo($survey->fresh());
        $this->assertSame('Folder: Folder A', $info['source']);
        $this->assertSame('template-folder.docx', $info['name']);
    }

    public function test_livewire_modal_diff_dan_apply(): void
    {
        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        (new SurveyTemplateService)->saveStructure($this->template, $this->structurePayloadAfterEdit());

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey->fresh()]);

        $component->call('openStructureSnapshotModal')
            ->assertDispatched('open-modal')
            ->assertSet('structureDiff.responses_lost', 0);
        $diff = $component->get('structureDiff');
        $this->assertSame(['Item C Baru'], $diff['added']);
        $this->assertSame(['Item B'], $diff['removed']);

        $component->call('applyStructureSnapshot')
            ->assertDispatched('close-modal');

        $survey = $survey->fresh();
        $itemIds = SurveyResponse::where('survey_id', $survey->id)->pluck('survey_item_id');
        $this->assertTrue($itemIds->contains($this->itemA->id));
        $this->assertFalse($itemIds->contains($this->itemB->id));
    }
}
