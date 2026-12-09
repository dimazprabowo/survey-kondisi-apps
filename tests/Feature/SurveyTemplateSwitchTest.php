<?php

namespace Tests\Feature;

use App\Enums\FileStatus;
use App\Livewire\Surveys\SurveyForm;
use App\Models\Ship;
use App\Models\Survey;
use App\Models\SurveyCategory;
use App\Models\SurveyGroupNote;
use App\Models\SurveyItem;
use App\Models\SurveyItemGroup;
use App\Models\SurveyReport;
use App\Models\SurveyReportDocumentation;
use App\Models\SurveyReportSection;
use App\Models\SurveyResponse;
use App\Models\SurveySubCategory;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Services\SurveyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ganti template form: item dicocokkan by PATH (kategori › sub › grup ›
 * item), jawaban item yang sama dipertahankan, sisanya dihapus — satu
 * transaksi; sections/dokumentasi laporan di-remap by label kategori.
 */
class SurveyTemplateSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected SurveyTemplate $templateA;

    protected SurveyTemplate $templateB;

    protected SurveyItem $itemA1;

    protected SurveyItem $itemA2;

    protected SurveyItemGroup $groupA;

    protected SurveyCategory $catA;

    protected SurveySubCategory $subA;

    protected SurveyCategory $catAOrphan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->templateA = SurveyTemplate::create([
            'name' => 'Template A', 'code' => 'TPL-A', 'is_active' => true,
        ]);
        $this->catA = SurveyCategory::create([
            'survey_template_id' => $this->templateA->id, 'label' => 'Kondisi Umum', 'order_num' => 1,
        ]);
        $this->subA = SurveySubCategory::create([
            'survey_category_id' => $this->catA->id, 'name' => 'Lambung', 'order_num' => 1,
        ]);
        $this->groupA = SurveyItemGroup::create([
            'survey_sub_category_id' => $this->subA->id, 'name' => 'Plat', 'order_num' => 1,
        ]);
        $this->itemA1 = SurveyItem::create([
            'survey_item_group_id' => $this->groupA->id, 'name' => 'Plat sisi',
            'item_type' => 'score', 'score_labels' => ['C', 'V'], 'order_num' => 1,
        ]);
        $this->itemA2 = SurveyItem::create([
            'survey_item_group_id' => $this->groupA->id, 'name' => 'Plat dasar',
            'item_type' => 'score', 'score_labels' => ['C', 'V'], 'order_num' => 2,
        ]);
        // Kategori kedua tanpa pasangan di template B (yatim saat switch).
        $this->catAOrphan = SurveyCategory::create([
            'survey_template_id' => $this->templateA->id, 'label' => 'Kategori Hilang', 'order_num' => 2,
        ]);

        // Template B: path sama untuk "Plat sisi" + item baru "Piping";
        // kategori "Kategori Hilang" dari A tidak punya pasangan di sini.
        $this->templateB = SurveyTemplate::create([
            'name' => 'Template B', 'code' => 'TPL-B', 'is_active' => true,
        ]);
        $catB = SurveyCategory::create([
            'survey_template_id' => $this->templateB->id, 'label' => 'Kondisi Umum', 'order_num' => 1,
        ]);
        $subB = SurveySubCategory::create([
            'survey_category_id' => $catB->id, 'name' => 'Lambung', 'order_num' => 1,
        ]);
        $groupB = SurveyItemGroup::create([
            'survey_sub_category_id' => $subB->id, 'name' => 'Plat', 'order_num' => 1,
        ]);
        SurveyItem::create([
            'survey_item_group_id' => $groupB->id, 'name' => 'Plat sisi',
            'item_type' => 'score', 'score_labels' => ['C', 'V'], 'order_num' => 1,
        ]);
        SurveyItem::create([
            'survey_item_group_id' => $groupB->id, 'name' => 'Piping',
            'item_type' => 'score', 'score_labels' => ['C', 'V'], 'order_num' => 2,
        ]);

        Ship::create(['name' => 'Kapal Test', 'status' => 'active']);
    }

    protected function createSurvey(): Survey
    {
        return (new SurveyService)->create([
            'ship_id' => Ship::first()->id,
            'survey_template_id' => $this->templateA->id,
            'survey_date' => now()->format('Y-m-d'),
            'status' => 'draft',
        ]);
    }

    public function test_preview_menghitung_match_dan_kehilangan(): void
    {
        $survey = $this->createSurvey();
        SurveyResponse::where('survey_id', $survey->id)
            ->where('survey_item_id', $this->itemA1->id)
            ->update(['avg_score' => 4, 'scores' => ['C' => '4', 'V' => '4']]);
        SurveyResponse::where('survey_id', $survey->id)
            ->where('survey_item_id', $this->itemA2->id)
            ->update(['avg_score' => 2, 'scores' => ['C' => '2', 'V' => '2']]);
        SurveyGroupNote::create([
            'survey_id' => $survey->id, 'survey_item_group_id' => $this->groupA->id,
            'note' => 'Catatan grup', 'order_num' => 1,
        ]);

        $preview = (new SurveyService)->previewTemplateSwitch($survey, $this->templateB->id);

        $this->assertSame('Template A', $preview['from_template']);
        $this->assertSame('Template B', $preview['to_template']);
        $this->assertSame(1, $preview['matched']);
        $this->assertSame(['Piping'], $preview['added']);
        $this->assertSame(['Plat dasar'], $preview['removed']);
        $this->assertSame(1, $preview['responses_lost']);
        // Grup "Plat" cocok by path → catatan tidak hilang.
        $this->assertSame(0, $preview['notes_lost']);
    }

    public function test_switch_mempertahankan_jawaban_item_path_sama(): void
    {
        $survey = $this->createSurvey();
        SurveyResponse::where('survey_id', $survey->id)
            ->where('survey_item_id', $this->itemA1->id)
            ->update(['avg_score' => 4, 'scores' => ['C' => '4', 'V' => '4']]);
        SurveyResponse::where('survey_id', $survey->id)
            ->where('survey_item_id', $this->itemA2->id)
            ->update(['avg_score' => 2, 'scores' => ['C' => '2', 'V' => '2']]);
        SurveyGroupNote::create([
            'survey_id' => $survey->id, 'survey_item_group_id' => $this->groupA->id,
            'note' => 'Catatan grup', 'order_num' => 1,
        ]);

        (new SurveyService)->switchTemplate($survey, $this->templateB->id);
        $survey = $survey->fresh();

        $this->assertSame($this->templateB->id, $survey->survey_template_id);
        $this->assertSame($this->templateB->id, $survey->structure['template_id']);

        // Item baru "Plat sisi" (path cocok) mewarisi jawaban itemA1;
        // "Piping" kosong; "Plat dasar" beserta jawabannya hilang.
        $structureItems = collect($survey->structure['categories'])
            ->flatMap(fn ($c) => $c['subCategories'])
            ->flatMap(fn ($sc) => $sc['itemGroups'])
            ->flatMap(fn ($ig) => $ig['items']);
        $newPlatSisi = $structureItems->firstWhere('name', 'Plat sisi');
        $newPiping = $structureItems->firstWhere('name', 'Piping');

        $responses = SurveyResponse::where('survey_id', $survey->id)->get()->keyBy('survey_item_id');
        $this->assertCount(2, $responses);
        $this->assertSame(4.0, (float) $responses->get($newPlatSisi['id'])->avg_score);
        $this->assertNull($responses->get($newPiping['id'])->avg_score);

        // Catatan grup pindah ke id grup template B.
        $newGroupId = collect($survey->structure['categories'])
            ->flatMap(fn ($c) => $c['subCategories'])
            ->flatMap(fn ($sc) => $sc['itemGroups'])
            ->firstWhere('name', 'Plat')['id'];
        $this->assertSame($newGroupId, SurveyGroupNote::where('survey_id', $survey->id)->value('survey_item_group_id'));

        // CAP dihitung ulang — hanya "Plat sisi" yang terisi.
        $this->assertSame(4.0, (float) $survey->overall_cap_score);
    }

    public function test_switch_remap_section_dan_dokumentasi_by_label_kategori(): void
    {
        $survey = $this->createSurvey();
        $report = SurveyReport::create([
            'survey_id' => $survey->id,
            'file_path' => 'reports/x.docx',
            'file_status' => FileStatus::Completed,
            'file_processed_at' => now()->subDay(),
        ]);
        SurveyReportSection::create(['survey_report_id' => $report->id, 'key' => 'memoranda', 'content' => 'Memo', 'order_num' => 1]);
        SurveyReportSection::create(['survey_report_id' => $report->id, 'key' => 'finding_'.$this->catA->id, 'content' => 'Temuan', 'order_num' => 2]);
        SurveyReportSection::create(['survey_report_id' => $report->id, 'key' => 'saran_'.$this->catAOrphan->id, 'content' => 'Saran yatim', 'order_num' => 3]);
        SurveyReportDocumentation::create([
            'survey_report_id' => $report->id, 'survey_category_id' => $this->catA->id,
            'file_path' => 'docs/a.jpg', 'file_status' => FileStatus::Completed,
        ]);
        SurveyReportDocumentation::create([
            'survey_report_id' => $report->id, 'survey_category_id' => $this->catAOrphan->id,
            'file_path' => 'docs/b.jpg', 'file_status' => FileStatus::Completed,
        ]);

        (new SurveyService)->switchTemplate($survey, $this->templateB->id);

        $newCatId = $survey->fresh()->structure['categories'][0]['id'];
        $keys = SurveyReportSection::where('survey_report_id', $report->id)->pluck('key', 'key');

        // Section statis tetap; finding_ di-remap ke id kategori B;
        // saran_ pada kategori yatim terhapus.
        $this->assertArrayHasKey('memoranda', $keys);
        $this->assertArrayHasKey('finding_'.$newCatId, $keys);
        $this->assertCount(2, $keys);

        $docs = SurveyReportDocumentation::where('survey_report_id', $report->id)->pluck('survey_category_id');
        $this->assertSame([$newCatId], $docs->all());

        // Report hasil generate ditandai basi.
        $report = $report->fresh();
        $this->assertNull($report->file_status);
    }

    public function test_livewire_preview_dan_konfirmasi_ganti_template(): void
    {
        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey->fresh()])
            ->set('switchTemplateId', (string) $this->templateB->id)
            ->call('previewTemplateSwitch')
            ->assertDispatched('open-modal')
            ->assertSet('switchPreview.matched', 1)
            ->assertSet('switchPreview.removed', ['Plat dasar']);

        $component->call('confirmTemplateSwitch')
            ->assertDispatched('close-modal');

        $survey = $survey->fresh();
        $this->assertSame($this->templateB->id, $survey->survey_template_id);
        // Properti komponen ikut terupdate agar save berikutnya tidak
        // menulis balik id template lama.
        $this->assertSame($this->templateB->id, (int) $component->get('survey_template_id'));
    }

    public function test_pilih_template_yang_sama_membuka_modal_snapshot(): void
    {
        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey->fresh()])
            ->set('switchTemplateId', (string) $this->templateA->id)
            ->call('previewTemplateSwitch')
            ->assertDispatched('open-modal')
            ->assertSet('switchPreview', null);

        // Alihkan ke alur snapshot — diff struktur yang terisi.
        $this->assertNotNull($component->get('structureDiff'));
    }
}
