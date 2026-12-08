<?php

namespace Tests\Feature;

use App\Livewire\Templates\TemplateForm;
use App\Models\SurveyTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class TemplateFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);
    }

    protected function minimalCategories(): array
    {
        return [
            [
                'row_key' => 'k1',
                'label' => 'Kategori 1',
                'order_num' => 1,
                'sub_categories' => [],
            ],
        ];
    }

    public function test_duplicate_code_returns_validation_error(): void
    {
        SurveyTemplate::create(['name' => 'Template A', 'code' => 'SK-A']);

        Livewire::test(TemplateForm::class)
            ->set('name', 'Template B')
            ->set('code', 'SK-A')
            ->set('categories', $this->minimalCategories())
            ->call('save')
            ->assertHasErrors(['code' => 'unique']);
    }

    public function test_duplicate_code_different_case_returns_validation_error(): void
    {
        SurveyTemplate::create(['name' => 'Template A', 'code' => 'SK-A']);

        Livewire::test(TemplateForm::class)
            ->set('name', 'Template B')
            ->set('code', 'sk-a')
            ->set('categories', $this->minimalCategories())
            ->call('save')
            ->assertHasErrors(['code' => 'unique']);
    }

    protected function nestedCategories(): array
    {
        return [[
            'row_key' => 'k1',
            'label' => 'Kategori 1',
            'order_num' => 1,
            'sub_categories' => [[
                'row_key' => 's1',
                'name' => 'Sub 1',
                'order_num' => 1,
                'item_groups' => [[
                    'row_key' => 'g1',
                    'name' => 'Grup 1',
                    'order_num' => 1,
                    'items' => [
                        ['row_key' => 'i1', 'name' => 'Item 1', 'item_type' => 'score', 'score_labels' => ['C', 'V'], 'has_date_fields' => false, 'order_num' => 1],
                        ['row_key' => 'i2', 'name' => 'Item 2', 'item_type' => 'score', 'score_labels' => ['C', 'V'], 'has_date_fields' => false, 'order_num' => 2],
                    ],
                ]],
            ]],
        ]];
    }

    public function test_remove_item_group_lewat_modal_konfirmasi(): void
    {
        $component = Livewire::test(TemplateForm::class)
            ->set('categories', $this->nestedCategories());

        // Konfirmasi membuka modal — node belum terhapus.
        $component->call('confirmRemoveItemGroup', 0, 0, 0)
            ->assertDispatched('confirm-remove-item-group')
            ->assertSet('categories.0.sub_categories.0.item_groups.0.name', 'Grup 1');

        // Aksi modal mengeksekusi hapus.
        $component->call('removeItemGroup', 0, 0, 0)
            ->assertDispatched('confirm-remove-item-group-close');
        $this->assertCount(0, $component->get('categories')[0]['sub_categories'][0]['item_groups']);
    }

    public function test_remove_item_lewat_modal_konfirmasi(): void
    {
        $component = Livewire::test(TemplateForm::class)
            ->set('categories', $this->nestedCategories());

        $component->call('confirmRemoveItem', 0, 0, 0, 0)
            ->assertDispatched('confirm-remove-item')
            ->assertSet('categories.0.sub_categories.0.item_groups.0.items.0.name', 'Item 1');

        $component->call('removeItem', 0, 0, 0, 0)
            ->assertDispatched('confirm-remove-item-close');
        $items = $component->get('categories')[0]['sub_categories'][0]['item_groups'][0]['items'];
        $this->assertCount(1, $items);
        $this->assertSame('Item 2', $items[0]['name']);
    }

    public function test_code_is_saved_uppercase(): void
    {
        Livewire::test(TemplateForm::class)
            ->set('name', 'Template B')
            ->set('code', 'sk-baru')
            ->set('categories', $this->minimalCategories())
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('survey_templates', ['code' => 'SK-BARU']);
    }

    public function test_edit_keeps_own_code(): void
    {
        $template = SurveyTemplate::create(['name' => 'Template A', 'code' => 'SK-A'])->fresh();

        Livewire::test(TemplateForm::class, ['template' => $template])
            ->set('categories', $this->minimalCategories())
            ->call('save')
            ->assertHasNoErrors();
    }
}
