<?php

namespace Tests\Feature;

use App\Events\SurveyContentUpdated;
use App\Livewire\Surveys\SurveyForm;
use App\Models\Ship;
use App\Models\Survey;
use App\Models\SurveyCategory;
use App\Models\SurveyItem;
use App\Models\SurveyItemGroup;
use App\Models\SurveySubCategory;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Services\SurveyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Kolaborasi realtime SurveyForm: cek versi konten (loadedVersion) agar
 * simpan tidak menimpa perubahan editor lain secara diam-diam, reload
 * state saat remote save, dan broadcast posisi tab.
 */
class SurveyCollaborationTest extends TestCase
{
    use RefreshDatabase;

    protected Survey $survey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        Gate::before(fn () => true);

        $template = SurveyTemplate::create([
            'name' => 'Template Test',
            'code' => 'TPL-COLLAB',
            'is_active' => true,
            'is_default' => true,
        ]);
        $category = SurveyCategory::create([
            'survey_template_id' => $template->id,
            'label' => 'Kategori Test',
            'order_num' => 1,
        ]);
        $subCategory = SurveySubCategory::create([
            'survey_category_id' => $category->id,
            'name' => 'Sub Test',
            'order_num' => 1,
        ]);
        $group = SurveyItemGroup::create([
            'survey_sub_category_id' => $subCategory->id,
            'name' => 'Grup Test',
            'order_num' => 1,
        ]);
        SurveyItem::create([
            'survey_item_group_id' => $group->id,
            'name' => 'Item Test',
            'item_type' => 'score',
            'score_labels' => ['C', 'V'],
            'order_num' => 1,
        ]);

        $ship = Ship::create([
            'name' => 'Kapal Utama',
            'call_sign' => 'CS-UTAMA',
            'status' => 'active',
        ]);

        $this->survey = (new SurveyService)->create([
            'ship_id' => $ship->id,
            'survey_template_id' => $template->id,
            'survey_date' => now()->format('Y-m-d'),
            'status' => 'draft',
            'notes' => 'catatan awal',
        ]);
    }

    /**
     * Simulasi simpan oleh editor lain — updated_at lebih baru dari
     * loadedVersion dan updated_by menunjuk user berbeda.
     */
    protected function remoteSave(): User
    {
        $other = User::factory()->create();
        Survey::whereKey($this->survey->id)->update([
            'notes' => 'diubah editor lain',
            'updated_by' => $other->id,
            'updated_at' => now()->addSecond(),
        ]);

        return $other;
    }

    public function test_save_intercepted_when_remote_editor_saved_first(): void
    {
        $this->remoteSave();

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('notes', 'isian saya')
            ->call('save')
            ->assertDispatched('confirm-overwrite-survey');

        // Perubahan remote belum tertimpa — persist menunggu konfirmasi.
        $this->assertSame('diubah editor lain', $this->survey->fresh()->notes);
    }

    public function test_confirm_overwrite_save_persists_after_confirmation(): void
    {
        $this->remoteSave();

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('notes', 'isian saya')
            ->call('save')
            ->assertDispatched('confirm-overwrite-survey')
            ->call('confirmOverwriteSave');

        $this->assertSame('isian saya', $this->survey->fresh()->notes);
    }

    public function test_save_without_remote_change_proceeds_normally(): void
    {
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('notes', 'isian saya')
            ->call('save')
            ->assertNotDispatched('confirm-overwrite-survey');

        $this->assertSame('isian saya', $this->survey->fresh()->notes);
    }

    public function test_own_save_does_not_trigger_conflict(): void
    {
        // Remote save tapi updated_by = user yang sama (mis. tab lain miliknya)
        Survey::whereKey($this->survey->id)->update([
            'updated_by' => auth()->id(),
            'updated_at' => now()->addSecond(),
        ]);

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('notes', 'isian saya')
            ->call('save')
            ->assertNotDispatched('confirm-overwrite-survey');
    }

    public function test_refresh_collaborative_state_reloads_remote_changes(): void
    {
        $this->remoteSave();

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->assertSet('notes', 'catatan awal')
            ->call('refreshCollaborativeState', 'Editor Lain')
            ->assertSet('notes', 'diubah editor lain');
    }

    public function test_save_draft_broadcasts_only_changed_fields(): void
    {
        Event::fake([SurveyContentUpdated::class]);
        $item = SurveyItem::first();

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('notes', 'draft kolaboratif')
            ->set("responses.{$item->id}.scores.C", 3)
            ->call('saveDraft');

        Event::assertDispatched(SurveyContentUpdated::class, function ($e) use ($item) {
            return $e->kind === 'draft'
                && ! $e->structureChanged
                && array_keys($e->changes) == ['notes', "responses.{$item->id}.scores.C"]
                && $e->changes['notes'] === 'draft kolaboratif';
        });
    }

    public function test_two_fields_in_same_row_merge_without_overwrite(): void
    {
        Event::fake([SurveyContentUpdated::class]);
        $item = SurveyItem::first();

        // Lokal mengisi skor C; kolaborator mengisi skor V di baris yang sama
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set("responses.{$item->id}.scores.C", 3)
            ->call('applyRemoteChanges', ["responses.{$item->id}.scores.V" => 4])
            ->assertSet("responses.{$item->id}.scores.C", 3)
            ->assertSet("responses.{$item->id}.scores.V", 4)
            ->call('saveDraft');

        // Hanya field lokal yang dikirim — skor V kolaborator tidak terpantul
        Event::assertDispatched(SurveyContentUpdated::class, fn ($e) => $e->changes === ["responses.{$item->id}.scores.C" => 3]);
    }

    public function test_changes_from_multiple_collaborators_merge(): void
    {
        Event::fake([SurveyContentUpdated::class]);
        $item = SurveyItem::first();

        // Dua kolaborator berbeda mengirim field berbeda secara beruntun
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('applyRemoteChanges', ["responses.{$item->id}.scores.C" => 2])
            ->call('applyRemoteChanges', ["responses.{$item->id}.scores.V" => 3, 'surveyor' => 'Kolaborator B'])
            ->assertSet("responses.{$item->id}.scores.C", 2)
            ->assertSet("responses.{$item->id}.scores.V", 3)
            ->assertSet('surveyor', 'Kolaborator B')
            ->call('saveDraft');

        // Tidak ada yang dipantulkan balik ke para kolaborator
        Event::assertNotDispatched(SurveyContentUpdated::class);
    }

    public function test_adding_group_note_sends_whole_note_list(): void
    {
        Event::fake([SurveyContentUpdated::class]);
        $groupId = SurveyItemGroup::first()->id;

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('addGroupNote', $groupId)
            ->set("groupNotes.{$groupId}.0", 'catatan baru')
            ->call('saveDraft');

        Event::assertDispatched(SurveyContentUpdated::class, fn ($e) => $e->changes === ["groupNotes.{$groupId}" => ['catatan baru']]);
    }

    public function test_save_draft_syncs_even_when_auto_save_disabled(): void
    {
        Event::fake([SurveyContentUpdated::class]);

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('autoSave', false)
            ->set('notes', 'tanpa autosave')
            ->call('saveDraft');

        Event::assertDispatched(SurveyContentUpdated::class, fn ($e) => $e->changes === ['notes' => 'tanpa autosave']);
    }

    public function test_apply_remote_changes_sets_fields_without_echo(): void
    {
        Event::fake([SurveyContentUpdated::class]);
        $item = SurveyItem::first();

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('applyRemoteChanges', [
                'notes' => 'dari kolaborator',
                "responses.{$item->id}.scores.C" => 2,
            ])
            ->assertSet('notes', 'dari kolaborator')
            ->assertSet("responses.{$item->id}.scores.C", 2)
            // Nilai remote sudah masuk baseline → tidak dipantulkan balik
            ->call('saveDraft');

        Event::assertNotDispatched(SurveyContentUpdated::class);
    }

    public function test_apply_remote_changes_ignores_non_whitelisted_paths(): void
    {
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('applyRemoteChanges', [
                'surveyId' => 999,
                'editMode' => false,
                'structureTree' => ['categories' => []],
                'groupNotes.999999' => ['grup tidak ada'],
            ])
            ->assertSet('surveyId', $this->survey->id)
            ->assertSet('editMode', true);
    }

    public function test_remote_changes_do_not_swallow_local_edits(): void
    {
        Event::fake([SurveyContentUpdated::class]);

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('surveyor', 'isian lokal')
            ->call('applyRemoteChanges', ['notes' => 'dari kolaborator'])
            ->call('saveDraft');

        // Perubahan lokal tetap terkirim; nilai remote tidak ikut terpantul
        Event::assertDispatched(SurveyContentUpdated::class, fn ($e) => $e->changes === ['surveyor' => 'isian lokal']);
    }

    public function test_work_state_survives_session_loss(): void
    {
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('toggleAutoSave')
            ->call('toggleAutoSave')
            ->set('notes', 'draft tahan sesi')
            ->call('saveDraft');

        // Simulasi session ditimpa request paralel (wire:poll) — state
        // form ada di cache per-key, jadi tetap pulih.
        session()->flush();

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->assertSet('autoSave', true)
            ->assertSet('hasDraft', true)
            ->assertSet('notes', 'draft tahan sesi');
    }

    public function test_save_draft_without_changes_does_not_broadcast(): void
    {
        Event::fake([SurveyContentUpdated::class]);

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('saveDraft');

        Event::assertNotDispatched(SurveyContentUpdated::class);
    }

    public function test_apply_remote_draft_loads_collaborator_working_copy(): void
    {
        $item = SurveyItem::first();
        $other = User::factory()->create();

        Cache::put("survey_shared_draft:{$this->survey->id}:{$other->id}", [
            'ship_id' => $this->survey->ship_id,
            'is_new_ship' => false,
            'edit_ship_data' => false,
            'shipData' => [],
            'shipCertificates' => [],
            'survey_date' => now()->format('Y-m-d'),
            'surveyor' => null,
            'location' => null,
            'status' => 'draft',
            'notes' => 'isian remote',
            'responses' => [$item->id => ['scores' => ['C' => 4]]],
            'groupNotes' => [],
            'structure' => null,
            'activeCategory' => null,
            'activeSubCategory' => null,
            'saved_at' => now()->toIso8601String(),
        ], now()->addHour());

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->assertSet('notes', 'catatan awal')
            ->call('applyRemoteDraft', $other->id)
            ->assertSet('notes', 'isian remote')
            ->assertSet('hasDraft', true)
            ->assertSet("responses.{$item->id}.scores.C", 4)
            ->assertDispatched('remote-draft-applied');
    }

    public function test_apply_remote_draft_noop_outside_edit_mode(): void
    {
        Livewire::test(SurveyForm::class)
            ->call('applyRemoteDraft', 1)
            ->assertOk();
    }

    public function test_broadcast_focus_requires_edit_mode(): void
    {
        // Create mode (tanpa survey) — no-op, tidak broadcast
        Livewire::test(SurveyForm::class)
            ->call('broadcastFocus', 1)
            ->assertOk();

        // Edit mode — lolos gate dan jalan tanpa error (broadcast log driver)
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('broadcastFocus', 1)
            ->assertOk();
    }

    public function test_mutasi_tanpa_input_dom_tetap_memicu_event_sinkron(): void
    {
        $group = SurveyItemGroup::first();

        // Mutasi via method (bukan input DOM) wajib dispatch event agar
        // handler klien menjadwalkan saveDraft → syncCollaborators.
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('addShipCertificate')
            ->assertDispatched('ship-data-changed')
            ->call('toggleEditShipData')
            ->assertDispatched('ship-data-changed')
            ->call('addGroupNote', $group->id)
            ->assertDispatched('group-note-added');
    }

    public function test_pindah_urutan_node_memicu_event_sinkron(): void
    {
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('editStructure', true)
            ->call('moveStructureNode', 'category', SurveyCategory::first()->id, 'down')
            ->assertDispatched('structure-node-saved');
    }

    public function test_ganti_template_broadcast_struktur_ke_kolaborator(): void
    {
        $templateB = SurveyTemplate::create([
            'name' => 'Template B', 'code' => 'TPL-B', 'is_active' => true,
        ]);
        $catB = SurveyCategory::create([
            'survey_template_id' => $templateB->id, 'label' => 'Kategori B', 'order_num' => 1,
        ]);
        $subB = SurveySubCategory::create([
            'survey_category_id' => $catB->id, 'name' => 'Sub B', 'order_num' => 1,
        ]);
        SurveyItemGroup::create([
            'survey_sub_category_id' => $subB->id, 'name' => 'Grup B', 'order_num' => 1,
        ]);

        Event::fake([SurveyContentUpdated::class]);

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('switchTemplateId', $templateB->id)
            ->call('confirmTemplateSwitch')
            ->assertSet('survey_template_id', $templateB->id);

        // kind 'saved' + structureChanged → remote wajib reload penuh
        // (isian belum tersimpan mereka sudah basi), bukan adopsi versi.
        Event::assertDispatched(SurveyContentUpdated::class, fn ($e) => $e->kind === 'saved' && $e->structureChanged === true);
    }

    public function test_merge_snapshot_struktur_broadcast_ke_kolaborator(): void
    {
        // Tandai template lebih baru dari snapshot survey → merge tersedia.
        $this->survey->template->update(['structure_updated_at' => now()]);

        Event::fake([SurveyContentUpdated::class]);

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('applyStructureSnapshot')
            ->assertDispatched('close-modal', 'survey-structure-snapshot-modal');

        Event::assertDispatched(SurveyContentUpdated::class, fn ($e) => $e->kind === 'saved' && $e->structureChanged === true);
    }

    public function test_refresh_kolaboratif_hard_reset_buang_draft_dan_flag_timpa(): void
    {
        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('hasDraft', true)
            ->set('allowOverwrite', true)
            ->call('refreshCollaborativeState', 'Editor Lain', true)
            ->assertSet('hasDraft', false)
            ->assertSet('allowOverwrite', false);
    }

    public function test_broadcast_gagal_perubahan_terkirim_ulang(): void
    {
        $item = SurveyItem::first();

        // Simulasi transport broadcast melempar (Reverb down): exception
        // ditelan di syncCollaborators agar UX tidak terganggu — tapi
        // baseline TIDAK boleh maju, jika tidak perubahan hilang permanen.
        Event::listen(SurveyContentUpdated::class, function () {
            throw new \RuntimeException('simulasi broadcast gagal');
        });

        $form = Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set("responses.{$item->id}.scores.C", 4)
            ->call('saveDraft');

        // Transport pulih — diff dihitung dari baseline LAMA, jadi perubahan
        // yang gagal terkirim ikut dikirim ulang pada sinkron berikutnya.
        Event::fake([SurveyContentUpdated::class]);
        $form->call('saveDraft');

        Event::assertDispatched(
            SurveyContentUpdated::class,
            fn ($e) => ($e->changes["responses.{$item->id}.scores.C"] ?? null) === 4
        );
    }

    public function test_update_cepat_beruntun_konvergen_ke_nilai_terakhir(): void
    {
        Event::fake([SurveyContentUpdated::class]);
        $item = SurveyItem::first();

        $sender = Livewire::test(SurveyForm::class, ['survey' => $this->survey]);

        // 20 sinkron beruntun di field yang sama — tiap event wajib membawa
        // nilai terbaru (baseline maju per event, tidak ada yang tertelan).
        foreach (range(1, 20) as $i) {
            $sender->set("responses.{$item->id}.scores.C", $i)
                ->set('notes', "rev-{$i}")
                ->call('saveDraft');
        }

        $events = Event::dispatched(SurveyContentUpdated::class);
        $this->assertCount(20, $events);

        // Penerima menerapkan seluruh batch berurutan → konvergen ke rev-20.
        $receiver = Livewire::test(SurveyForm::class, ['survey' => $this->survey]);
        foreach ($events as [$event]) {
            $receiver->call('applyRemoteChanges', $event->changes);
        }

        $receiver
            ->assertSet("responses.{$item->id}.scores.C", 20)
            ->assertSet('notes', 'rev-20');

        // Baseline penerima selaras — saveDraft-nya tidak memantulkan
        // nilai kolaborator balik.
        $receiver->call('saveDraft');
        Event::assertDispatchedTimes(SurveyContentUpdated::class, 20);
    }

    public function test_payload_besar_selalu_tarik_versi_terbaru(): void
    {
        Event::fake([SurveyContentUpdated::class]);

        // Dua perubahan besar beruntun (>8KB → flag struktur + pull draft) —
        // draft bersama yang ditarik remote wajib versi TERAKHIR.
        $sender = Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->set('notes', str_repeat('a', 9000))
            ->call('saveDraft')
            ->set('notes', str_repeat('b', 9000))
            ->call('saveDraft');

        Event::assertDispatched(SurveyContentUpdated::class, fn ($e) => $e->structureChanged === true);

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('applyRemoteDraft', (int) auth()->id())
            ->assertSet('notes', str_repeat('b', 9000));
    }

    public function test_apply_remote_changes_memberi_tahu_path_yang_diterapkan(): void
    {
        $item = SurveyItem::first();

        Livewire::test(SurveyForm::class, ['survey' => $this->survey])
            ->call('applyRemoteChanges', [
                "responses.{$item->id}.scores.C" => 3,
                'surveyor' => 'Editor B',
                'path.liar' => 'tidak boleh lolos whitelist',
            ])
            ->assertDispatched('remote-changes-applied', function ($event, $data) use ($item) {
                return $data['paths'] === ["responses.{$item->id}.scores.C", 'surveyor'];
            });
    }
}
