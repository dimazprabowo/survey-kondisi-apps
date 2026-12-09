<?php

namespace Tests\Feature;

use App\Exports\SurveysCapSummaryExport;
use App\Models\Ship;
use App\Models\Survey;
use App\Models\SurveyCategory;
use App\Models\SurveyItem;
use App\Models\SurveyItemGroup;
use App\Models\SurveyResponse;
use App\Models\SurveySubCategory;
use App\Models\SurveyTemplate;
use App\Services\SurveyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SurveyCapSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected Ship $shipA;

    protected Ship $shipB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shipA = Ship::create(['name' => 'TB Alpha', 'ship_type' => 'Tug Boat', 'status' => 'active']);
        $this->shipB = Ship::create(['name' => 'BG Beta', 'ship_type' => 'Barge', 'status' => 'active']);
    }

    /**
     * Template "Tug Boat" dengan 2 kategori x 2 sub-kategori x 1 grup x 1 item.
     */
    protected function makeTemplate(string $name, string $code): SurveyTemplate
    {
        $template = SurveyTemplate::create(['name' => $name, 'code' => $code, 'is_active' => true]);

        foreach ([['Hull & Construction', ['Hull', 'Construction']], ['Safety', ['Doc', 'LSA']]] as $i => [$catLabel, $subs]) {
            $cat = SurveyCategory::create(['survey_template_id' => $template->id, 'label' => $catLabel, 'order_num' => $i + 1]);
            foreach ($subs as $j => $subName) {
                $sub = SurveySubCategory::create(['survey_category_id' => $cat->id, 'name' => $subName, 'order_num' => $j + 1]);
                $ig = SurveyItemGroup::create(['survey_sub_category_id' => $sub->id, 'name' => 'IG '.$subName, 'order_num' => 1]);
                SurveyItem::create([
                    'survey_item_group_id' => $ig->id,
                    'name' => 'Item '.$subName,
                    'item_type' => 'score',
                    'score_labels' => ['C', 'V'],
                    'order_num' => 1,
                ]);
            }
        }

        return $template;
    }

    protected function makeSurvey(SurveyTemplate $template, Ship $ship, string $date, string $status = 'completed'): Survey
    {
        return (new SurveyService)->create([
            'ship_id' => $ship->id,
            'survey_template_id' => $template->id,
            'survey_date' => $date,
            'status' => $status,
        ]);
    }

    /**
     * Set avg_score item pada snapshot structure per sub-index dalam cat index.
     */
    protected function scoreItems(Survey $survey, array $avgs): void
    {
        foreach ($avgs as $catIndex => $subAvgs) {
            foreach ($subAvgs as $subIndex => $avg) {
                $item = $survey->structure['categories'][$catIndex]['subCategories'][$subIndex]['itemGroups'][0]['items'][0];
                SurveyResponse::where('survey_id', $survey->id)
                    ->where('survey_item_id', $item['id'])
                    ->update(['scores' => ['C' => $avg, 'V' => $avg], 'avg_score' => $avg]);
            }
        }
    }

    public function test_cap_summary_groups_survey_terbaru_per_kapal_dengan_avg(): void
    {
        $template = $this->makeTemplate('Tug Boat', 'TPL-TB');

        $old = $this->makeSurvey($template, $this->shipA, '2025-01-01');
        $this->scoreItems($old, [[1, 1], [1, 1]]);
        $new = $this->makeSurvey($template, $this->shipA, '2026-01-01');
        $this->scoreItems($new, [[4, 2], [3, 1]]);
        $beta = $this->makeSurvey($template, $this->shipB, '2026-02-01');
        $this->scoreItems($beta, [[2, 2], [2, 2]]);

        $groups = (new SurveyService)->capSummaryGroups(Survey::with('ship', 'template')->get());

        $this->assertSame(['Tug Boat'], array_keys($groups));
        $group = $groups['Tug Boat'];

        // Kolom: 2 kategori x (2 sub + Total)
        $this->assertSame('I. HULL & CONSTRUCTION', $group['columns'][0]['label']);
        $this->assertSame(['1. Hull', '2. Construction', 'Total'], $group['columns'][0]['subs']);
        $this->assertSame('II. SAFETY', $group['columns'][1]['label']);

        // Hanya survey terbaru per kapal -> 2 baris
        $this->assertCount(2, $group['rows']);
        $alpha = collect($group['rows'])->firstWhere('ship_name', 'TB Alpha');
        $this->assertSame('Tug Boat', $alpha['ship_type']);
        $this->assertSame('01/01/2026', $alpha['survey_date']);
        $this->assertSame('Selesai', $alpha['status']);
        $this->assertSame([4.0, 2.0, 3.0, 3.0, 1.0, 2.0], $alpha['values']);
    }

    /**
     * Kapal dengan snapshot berbeda dalam satu template form: kolom = union
     * seluruh kategori; kapal tanpa kategori tsb nilainya null ('-').
     */
    public function test_cap_summary_menggabungkan_kategori_lintas_snapshot(): void
    {
        $template = $this->makeTemplate('Tug Boat', 'TPL-TB');

        $alpha = $this->makeSurvey($template, $this->shipA, '2026-01-01');
        $this->scoreItems($alpha, [[4, 2], [3, 1]]);

        $beta = $this->makeSurvey($template, $this->shipB, '2026-02-01');
        // Snapshot Beta hanya punya kategori ketiga (template diedit lama).
        $beta->update(['structure' => [
            'categories' => [[
                'id' => 900,
                'label' => 'Machinery',
                'order_num' => 3,
                'subCategories' => [[
                    'id' => 901,
                    'name' => 'Engine',
                    'order_num' => 1,
                    'itemGroups' => [[
                        'id' => 902,
                        'name' => 'IG Engine',
                        'order_num' => 1,
                        'items' => [[
                            'id' => 903,
                            'name' => 'Item Engine',
                            'order_num' => 1,
                            'item_type' => 'score',
                            'score_labels' => ['C', 'V'],
                            'has_date_fields' => false,
                        ]],
                    ]],
                ]],
            ]],
        ]]);
        SurveyResponse::create([
            'survey_id' => $beta->id,
            'survey_item_id' => 903,
            'scores' => ['C' => 5, 'V' => 5],
            'avg_score' => 5.0,
        ]);

        $groups = (new SurveyService)->capSummaryGroups(Survey::with('ship', 'template')->get());
        $group = $groups['Tug Boat'];

        // Kolom union: kategori 1 & 2 (snapshot Alpha) + kategori 3 (snapshot Beta)
        $this->assertCount(3, $group['columns']);
        $this->assertSame('III. MACHINERY', $group['columns'][2]['label']);
        $this->assertSame(['1. Engine', 'Total'], $group['columns'][2]['subs']);

        $alphaRow = collect($group['rows'])->firstWhere('ship_name', 'TB Alpha');
        $this->assertSame([4.0, 2.0, 3.0, 3.0, 1.0, 2.0, null, null], $alphaRow['values']);

        $betaRow = collect($group['rows'])->firstWhere('ship_name', 'BG Beta');
        $this->assertSame([null, null, null, null, null, null, 5.0, 5.0], $betaRow['values']);
    }

    public function test_cap_summary_survey_draft_tanpa_respons_tampil_kosong(): void
    {
        $template = $this->makeTemplate('Barge', 'TPL-BG');
        $this->makeSurvey($template, $this->shipA, '2026-01-01', 'draft');

        $groups = (new SurveyService)->capSummaryGroups(Survey::with('ship', 'template')->get());

        $this->assertSame([null, null, null, null, null, null], $groups['Barge']['rows'][0]['values']);
        $this->assertSame('Draft', $groups['Barge']['rows'][0]['status']);
    }

    /**
     * Survey "Kapal Baru" (ship_id null, nama di ship_snapshot) tidak boleh
     * collapse jadi satu baris — dedup per nama snapshot; nama sama ambil
     * survey terbaru.
     */
    public function test_cap_summary_kapal_baru_tanpa_ship_id_tidak_tercollapse(): void
    {
        $template = $this->makeTemplate('Barge', 'TPL-BG');
        $snapshot = fn (string $name) => ['attributes' => ['name' => $name, 'ship_type' => 'Oil Barge']];

        $mk = fn (string $name, string $date) => Survey::create([
            'ship_id' => null,
            'survey_number' => 'SVY-NEW-'.$name.'-'.$date,
            'survey_template_id' => $template->id,
            'survey_date' => $date,
            'status' => 'draft',
            'structure' => (new SurveyService)->buildStructureSnapshot($template->id),
            'ship_snapshot' => $snapshot($name),
        ]);

        $mk('TB Royal 1', '2026-01-01');
        $mk('TB Royal 2', '2026-01-02');
        $mk('TB Royal 1', '2026-01-03'); // nama sama -> kalahkan baris 1

        $groups = (new SurveyService)->capSummaryGroups(Survey::with('ship', 'template')->get());
        $rows = $groups['Barge']['rows'];

        $this->assertCount(2, $rows);
        $royal1 = collect($rows)->firstWhere('ship_name', 'TB Royal 1');
        $this->assertSame('Oil Barge', $royal1['ship_type']);
        $this->assertSame('03/01/2026', $royal1['survey_date']);
        $this->assertNotNull(collect($rows)->firstWhere('ship_name', 'TB Royal 2'));
    }

    public function test_export_excel_membuat_satu_sheet_per_template(): void
    {
        $tug = $this->makeTemplate('Tug Boat', 'TPL-TB');
        $barge = $this->makeTemplate('Barge', 'TPL-BG');
        $this->makeSurvey($tug, $this->shipA, '2026-01-01');
        $this->makeSurvey($barge, $this->shipB, '2026-01-01');

        $sheets = (new SurveysCapSummaryExport)->sheets();

        $this->assertCount(2, $sheets);
        $this->assertSame(['CAP BARGE', 'CAP TUG BOAT'], [$sheets[0]->title(), $sheets[1]->title()]);

        $data = $sheets[0]->array();
        // Baris 1: meta (merge 1:3) + "Data Kapal" + judul hanya di atas kolom skor.
        $this->assertSame('No', $data[0][0]);
        $this->assertSame('Nama Kapal', $data[0][1]);
        $this->assertSame('Data Kapal', $data[0][5]);
        $this->assertSame('CAP Item Pemeriksaan', $data[0][29]);
        // Baris 2: label kategori di atas kolom skor; baris 3: field kapal + sub.
        $this->assertSame('I. HULL & CONSTRUCTION', $data[1][29]);
        $this->assertSame('Tahun Pembuatan', $data[2][5]);
        $this->assertSame('1. Hull', $data[2][29]);
        $this->assertSame('Total', $data[2][31]);
        $this->assertSame('BG Beta', $data[3][1]);
    }

    public function test_export_excel_memuat_data_kapal_dari_snapshot(): void
    {
        $tug = $this->makeTemplate('Tug Boat', 'TPL-TB');
        $this->shipA->update(['imo_number' => '9876543', 'year_built' => 2005, 'gross_tonnage' => '1234.5']);
        $this->makeSurvey($tug, $this->shipA, '2026-01-01');

        $sheets = (new SurveysCapSummaryExport)->sheets();
        $data = $sheets[0]->array(); // CAP TUG BOAT (satu-satunya sheet)

        // Baris data: 5 meta + 24 field kapal + skor.
        $row = $data[3];
        $this->assertSame('TB Alpha', $row[1]);
        $this->assertSame(2005, $row[5]);   // Tahun Pembuatan
        $this->assertSame('9876543', $row[6]); // Nomor IMO
        $this->assertSame('1234.5', $row[8]);  // Gross Tonnage
    }

    public function test_cap_summary_rows_memuat_ship_attrs_dari_snapshot(): void
    {
        $template = $this->makeTemplate('Barge', 'TPL-BG');

        Survey::create([
            'ship_id' => null,
            'survey_number' => 'SVY-SNAP-1',
            'survey_template_id' => $template->id,
            'survey_date' => '2026-01-01',
            'status' => 'draft',
            'structure' => (new SurveyService)->buildStructureSnapshot($template->id),
            'ship_snapshot' => ['attributes' => ['name' => 'TB Snap', 'ship_type' => 'Barge', 'imo_number' => '1112223', 'flag' => 'ID']],
        ]);

        $groups = (new SurveyService)->capSummaryGroups(Survey::with('ship', 'template')->get());
        $row = $groups['Barge']['rows'][0];

        $this->assertSame('1112223', $row['ship_attrs']['imo_number']);
        $this->assertSame('ID', $row['ship_attrs']['flag']);
    }
}
