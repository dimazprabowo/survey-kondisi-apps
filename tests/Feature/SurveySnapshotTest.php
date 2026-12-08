<?php

namespace Tests\Feature;

use App\Enums\SurveyItemType;
use App\Livewire\Surveys\SurveyForm;
use App\Models\Ship;
use App\Models\Survey;
use App\Models\SurveyCategory;
use App\Models\SurveyGroupNote;
use App\Models\SurveyItem;
use App\Models\SurveyItemGroup;
use App\Models\SurveyResponse;
use App\Models\SurveySubCategory;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Services\SurveyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class SurveySnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected SurveyTemplate $template;

    protected SurveyItem $item;

    protected SurveyItemGroup $itemGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->template = SurveyTemplate::create([
            'name' => 'Template Test',
            'code' => 'TPL-TEST',
            'is_active' => true,
            'is_default' => true,
        ]);
        $category = SurveyCategory::create([
            'survey_template_id' => $this->template->id,
            'label' => 'Kategori Test',
            'order_num' => 1,
        ]);
        $subCategory = SurveySubCategory::create([
            'survey_category_id' => $category->id,
            'name' => 'Sub Test',
            'order_num' => 1,
        ]);
        $this->itemGroup = SurveyItemGroup::create([
            'survey_sub_category_id' => $subCategory->id,
            'name' => 'Grup Test',
            'order_num' => 1,
        ]);
        $this->item = SurveyItem::create([
            'survey_item_group_id' => $this->itemGroup->id,
            'name' => 'Item Test',
            'item_type' => 'score',
            'score_labels' => ['C', 'V'],
            'order_num' => 1,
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

    public function test_survey_create_snapshots_template_structure(): void
    {
        $survey = $this->createSurvey();

        $this->assertNotNull($survey->structure);
        $this->assertSame('Template Test', $survey->structure['template_name']);

        $cat = $survey->structure['categories'][0];
        $this->assertSame('Kategori Test', $cat['label']);

        $item = $cat['subCategories'][0]['itemGroups'][0]['items'][0];
        $this->assertSame($this->item->id, $item['id']);
        $this->assertSame('Item Test', $item['name']);
        $this->assertSame(['C', 'V'], $item['score_labels']);
    }

    public function test_template_changes_do_not_affect_existing_survey(): void
    {
        $survey = $this->createSurvey();
        $originalItemName = $survey->structure['categories'][0]['subCategories'][0]['itemGroups'][0]['items'][0]['name'];

        // Simulasi edit + tambah struktur di master template
        $this->item->update(['name' => 'Item Diganti', 'score_labels' => ['X', 'Y', 'Z']]);
        $this->itemGroup->update(['name' => 'Grup Diganti']);

        $survey->refresh();
        $item = $survey->structure['categories'][0]['subCategories'][0]['itemGroups'][0]['items'][0];

        $this->assertSame($originalItemName, $item['name']);
        $this->assertSame(['C', 'V'], $item['score_labels']);
        $this->assertSame(
            'Grup Test',
            $survey->structure['categories'][0]['subCategories'][0]['itemGroups'][0]['name']
        );
    }

    public function test_responses_and_cap_survive_template_item_deletion(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyService;

        $service->saveResponses($survey->id, [
            $this->item->id => ['scores' => ['C' => '3', 'V' => '4']],
        ]);
        $this->assertSame(3.5, (float) $survey->fresh()->overall_cap_score);

        // Hapus item di master template — response & struktur survey harus utuh
        $this->item->delete();

        $this->assertDatabaseHas('survey_responses', [
            'survey_id' => $survey->id,
            'survey_item_id' => $this->item->id,
        ]);

        $service->recalculateOverall($survey->id);
        $this->assertSame(3.5, (float) $survey->fresh()->overall_cap_score);
    }

    public function test_hydrate_structure_restores_shape_and_enums(): void
    {
        $survey = $this->createSurvey();
        $categories = (new SurveyService)->hydrateStructure($survey->structure);

        $item = $categories->first()->subCategories->first()->itemGroups->first()->items->first();

        $this->assertSame($this->item->id, $item->id);
        $this->assertSame(SurveyItemType::Score, $item->item_type);
        $this->assertSame(['C', 'V'], $item->score_labels);
    }

    public function test_new_survey_uses_updated_template(): void
    {
        $this->item->update(['name' => 'Item Versi Baru']);

        $survey = $this->createSurvey();
        $item = $survey->structure['categories'][0]['subCategories'][0]['itemGroups'][0]['items'][0];

        $this->assertSame('Item Versi Baru', $item['name']);
    }

    public function test_removing_structure_node_prunes_responses_and_notes(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyService;

        $service->saveResponses($survey->id, [
            $this->item->id => ['scores' => ['C' => '4', 'V' => '4']],
        ], [$this->itemGroup->id => ['catatan']]);

        // Simulasi pemangkasan struktur oleh komponen (grup item dihapus)
        $structure = $survey->structure;
        $structure['categories'][0]['subCategories'][0]['itemGroups'] = [];
        $service->update($survey->fresh(), ['structure' => $structure]);

        $service->saveResponses($survey->id, []);

        $this->assertSame(0, SurveyResponse::where('survey_id', $survey->id)->count());
        $this->assertSame(0, SurveyGroupNote::where('survey_id', $survey->id)->count());
        $this->assertNull($survey->fresh()->overall_cap_score);
    }

    public function test_component_remove_structure_node_requires_edit_mode_toggle(): void
    {
        $survey = $this->createSurvey();
        $user = User::factory()->create();
        $this->actingAs($user);
        Gate::before(fn () => true);

        // Toggle off: penghapusan ditolak
        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('removeStructureNode', 'item', $this->item->id);
        $items = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'];
        $this->assertCount(1, $items);

        // Toggle on: item terhapus dari working copy + responses ikut bersih
        $component->call('toggleEditStructure')
            ->call('removeStructureNode', 'item', $this->item->id);
        $items = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'];
        $this->assertCount(0, $items);
        $this->assertArrayNotHasKey($this->item->id, $component->get('responses'));
    }

    public function test_order_num_resequenced_after_node_removal(): void
    {
        // Tambah item & grup kedua agar ada yang di-renumber
        $item2 = SurveyItem::create([
            'survey_item_group_id' => $this->itemGroup->id,
            'name' => 'Item Kedua',
            'item_type' => 'score',
            'score_labels' => ['C', 'V'],
            'order_num' => 2,
        ]);
        $group2 = SurveyItemGroup::create([
            'survey_sub_category_id' => $this->itemGroup->survey_sub_category_id,
            'name' => 'Grup Kedua',
            'order_num' => 2,
        ]);

        $survey = $this->createSurvey();
        $user = User::factory()->create();
        $this->actingAs($user);
        Gate::before(fn () => true);

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('toggleEditStructure')
            ->call('removeStructureNode', 'item', $this->item->id)
            ->call('removeStructureNode', 'item_group', $this->itemGroup->id);

        $sub = $component->get('structureTree')['categories'][0]['subCategories'][0];

        // Item kedua menempati posisi 1; grup kedua jadi grup 1
        $this->assertSame(1, $sub['itemGroups'][0]['order_num']);
        $this->assertSame($group2->id, $sub['itemGroups'][0]['id']);
    }

    public function test_move_structure_node_reorders_per_level_and_resequences(): void
    {
        // Item & kategori kedua agar ada pasangan swap di tiap level
        $item2 = SurveyItem::create([
            'survey_item_group_id' => $this->itemGroup->id,
            'name' => 'Item Kedua',
            'item_type' => 'score',
            'score_labels' => ['C', 'V'],
            'order_num' => 2,
        ]);
        $cat2 = SurveyCategory::create([
            'survey_template_id' => $this->template->id,
            'label' => 'Kategori Kedua',
            'order_num' => 2,
        ]);

        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        // Tanpa edit mode: ditolak
        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('moveStructureNode', 'item', $item2->id, 'up');
        $items = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'];
        $this->assertSame($item2->id, $items[1]['id']);

        $component->call('toggleEditStructure');

        // Item kedua naik ke posisi 1, order_num di-resequence
        $component->call('moveStructureNode', 'item', $item2->id, 'up');
        $items = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'];
        $this->assertSame($item2->id, $items[0]['id']);
        $this->assertSame($this->item->id, $items[1]['id']);
        $this->assertSame(1, $items[0]['order_num']);
        $this->assertSame(2, $items[1]['order_num']);

        // Batas atas: no-op, tidak error
        $component->call('moveStructureNode', 'item', $item2->id, 'up');
        $items = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'];
        $this->assertSame($item2->id, $items[0]['id']);

        // Kategori kedua naik ke posisi pertama
        $component->call('moveStructureNode', 'category', $cat2->id, 'up');
        $cats = $component->get('structureTree')['categories'];
        $this->assertSame($cat2->id, $cats[0]['id']);
        $this->assertSame(1, $cats[0]['order_num']);
        $this->assertSame(2, $cats[1]['order_num']);
    }

    public function test_add_structure_node_requires_edit_mode_toggle(): void
    {
        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('openAddNode', 'item', $this->itemGroup->id)
            ->set('nodeName', 'Item Baru')
            ->call('saveNode');

        $items = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'];
        $this->assertCount(1, $items);
    }

    public function test_add_item_to_group_creates_node_and_empty_response(): void
    {
        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('toggleEditStructure')
            ->call('openAddNode', 'item', $this->itemGroup->id);

        // Grup sudah berisi item skor -> tipe terkunci mengikuti grup
        $this->assertTrue($component->get('nodeTypeLocked'));
        $this->assertSame('score', $component->get('nodeItemType'));

        $component->set('nodeName', 'Item Tambahan')->call('saveNode');

        $items = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'];
        $this->assertCount(2, $items);

        $newItem = $items[1];
        $this->assertSame('Item Tambahan', $newItem['name']);
        $this->assertSame('score', $newItem['item_type']);
        $this->assertGreaterThan($this->item->id, $newItem['id']);

        // Response kosong untuk item baru sudah di-init
        $this->assertArrayHasKey($newItem['id'], $component->get('responses'));
    }

    public function test_edit_node_renames_label_and_name(): void
    {
        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $catId = $survey->structure['categories'][0]['id'];

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('toggleEditStructure')
            ->call('openEditNode', 'category', $catId);

        $this->assertSame('Kategori Test', $component->get('nodeName'));

        $component->set('nodeName', 'Kategori Diganti')->call('saveNode');
        $this->assertSame('Kategori Diganti', $component->get('structureTree')['categories'][0]['label']);

        $component->call('openEditNode', 'item', $this->item->id)
            ->set('nodeName', 'Item Diganti')
            ->call('saveNode');

        $item = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'][0];
        $this->assertSame('Item Diganti', $item['name']);
    }

    public function test_item_type_change_realigns_response_shape(): void
    {
        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('toggleEditStructure')
            ->call('openEditNode', 'item', $this->item->id);

        // Item tunggal di grup -> tipe bebas diubah
        $this->assertFalse($component->get('nodeTypeLocked'));

        $component->set('nodeItemType', 'inventory')->call('saveNode');

        $item = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'][0];
        $this->assertSame('inventory', $item['item_type']);

        $response = $component->get('responses')[$this->item->id];
        $this->assertArrayHasKey('qty', $response);
        $this->assertArrayNotHasKey('scores', $response);
    }

    public function test_locked_item_score_labels_propagate_to_group(): void
    {
        // Item kedua segrup -> tipe terkunci, tapi label skor tetap bisa
        // diedit dan berlaku ke semua item skor dalam grup (kolom per grup).
        $item2 = SurveyItem::create([
            'survey_item_group_id' => $this->itemGroup->id,
            'name' => 'Item Kedua',
            'item_type' => 'score',
            'score_labels' => ['C', 'V'],
            'order_num' => 2,
        ]);

        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('toggleEditStructure')
            ->call('openEditNode', 'item', $this->item->id);

        $this->assertTrue($component->get('nodeTypeLocked'));
        $this->assertSame('C, V', $component->get('nodeScoreLabels'));

        $component->set('nodeScoreLabels', 'X, Y, Z')->call('saveNode');

        $items = $component->get('structureTree')['categories'][0]['subCategories'][0]['itemGroups'][0]['items'];
        $this->assertSame(['X', 'Y', 'Z'], $items[0]['score_labels']);
        $this->assertSame(['X', 'Y', 'Z'], $items[1]['score_labels']);

        // Response tiap item di-realign ke label baru
        $responses = $component->get('responses');
        $this->assertSame(['X' => '', 'Y' => '', 'Z' => ''], $responses[$this->item->id]['scores']);
        $this->assertSame(['X' => '', 'Y' => '', 'Z' => ''], $responses[$item2->id]['scores']);
    }

    public function test_add_category_and_sub_category_to_empty_structure(): void
    {
        $survey = $this->createSurvey();
        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $component = Livewire::test(SurveyForm::class, ['survey' => $survey])
            ->call('toggleEditStructure')
            ->call('openAddNode', 'category')
            ->set('nodeName', 'Kategori Custom')
            ->call('saveNode');

        $cats = $component->get('structureTree')['categories'];
        $this->assertCount(2, $cats);
        $newCat = $cats[1];
        $this->assertSame('Kategori Custom', $newCat['label']);

        // Tab aktif pindah ke kategori baru
        $this->assertSame($newCat['id'], $component->get('activeCategory'));

        $component->call('openAddNode', 'sub_category', $newCat['id'])
            ->set('nodeName', 'Sub Custom')
            ->call('saveNode');

        $subs = $component->get('structureTree')['categories'][1]['subCategories'];
        $this->assertCount(1, $subs);
        $this->assertSame('Sub Custom', $subs[0]['name']);
        $this->assertSame($subs[0]['id'], $component->get('activeSubCategory'));
    }
}
