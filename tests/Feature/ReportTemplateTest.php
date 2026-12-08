<?php

namespace Tests\Feature;

use App\Enums\FileStatus;
use App\Livewire\Templates\TemplateManagement;
use App\Models\Survey;
use App\Models\SurveyReport;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Services\RolePermissionService;
use App\Services\SurveyReportDocxBuilder;
use App\Services\SurveyReportService;
use App\Services\SurveyTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReportTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected SurveyTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['survey_templates_view', 'survey_templates_download_template', 'survey_templates_upload_template'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->template = SurveyTemplate::create([
            'name' => 'Template Uji',
            'code' => 'TPL-UJI',
            'is_active' => true,
        ]);
        $this->actingAs($this->user);
    }

    protected function allowAll(): void
    {
        Gate::before(fn () => true);
    }

    /**
     * Konten DOCX valid — pakai template default bawaan agar lolos
     * validasi mimes:docx (deteksi mime dari isi, bukan nama).
     */
    protected function fakeDocx(string $name = 'template.docx'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            file_get_contents(storage_path('app/private/templates/report-charter-condition.docx'))
        );
    }

    public function test_index_menampilkan_kolom_template_dan_tombol_sesuai_izin(): void
    {
        $this->user->givePermissionTo('survey_templates_view');

        Livewire::test(TemplateManagement::class)
            ->assertSee('Template Laporan')
            ->assertSee('Default')
            ->assertDontSee('Unduh template laporan Word default');

        $this->user->givePermissionTo(['survey_templates_download_template', 'survey_templates_upload_template']);

        Livewire::test(TemplateManagement::class)
            ->assertSee('Template Laporan')
            ->assertSee('Unduh template laporan Word default');
    }

    public function test_permission_template_terdaftar_di_grup_template_form(): void
    {
        $groups = app(RolePermissionService::class)->buildPermissionGroups();
        $templateForm = collect($groups['Template Form'])->pluck('name');

        $this->assertContains('survey_templates_download_template', $templateForm);
        $this->assertContains('survey_templates_upload_template', $templateForm);
    }

    public function test_upload_modal_ditolak_tanpa_izin(): void
    {
        $this->user->givePermissionTo('survey_templates_view');

        Livewire::test(TemplateManagement::class)
            ->call('openReportTemplateModal', $this->template->id)
            ->assertNotDispatched('open-modal');
    }

    public function test_upload_template_tersimpan_via_job(): void
    {
        $this->allowAll();

        Livewire::test(TemplateManagement::class)
            ->call('openReportTemplateModal', $this->template->id)
            ->set('reportTemplateFile', $this->fakeDocx('tpl-custom.docx'))
            ->call('uploadReportTemplate');

        $template = $this->template->fresh();
        $this->assertSame(FileStatus::Completed, $template->report_template_status);
        $this->assertSame('tpl-custom.docx', $template->report_template_name);
        $this->assertNotNull($template->report_template_processed_at);
        $this->assertTrue($template->hasReportTemplate());
        Storage::disk('local')->assertExists($template->report_template_path);
        $this->assertStringContainsString('report-templates', $template->report_template_path);
    }

    public function test_upload_template_menolak_non_docx(): void
    {
        $this->allowAll();

        Livewire::test(TemplateManagement::class)
            ->call('openReportTemplateModal', $this->template->id)
            ->set('reportTemplateFile', UploadedFile::fake()->create('dokumen.pdf', 100, 'application/pdf'))
            ->call('uploadReportTemplate')
            ->assertHasErrors(['reportTemplateFile']);

        $this->assertNull($this->template->fresh()->report_template_path);
    }

    public function test_upload_baru_menggantikan_file_lama(): void
    {
        $this->allowAll();

        $component = Livewire::test(TemplateManagement::class)
            ->call('openReportTemplateModal', $this->template->id)
            ->set('reportTemplateFile', $this->fakeDocx('tpl-a.docx'))
            ->call('uploadReportTemplate');

        $oldPath = $this->template->fresh()->report_template_path;
        Storage::disk('local')->assertExists($oldPath);

        // Path tujuan menyertakan timestamp YmdHis — majukan waktu agar
        // upload kedua mendapat path berbeda (tidak menimpa path lama).
        $this->travel(2)->seconds();

        $component->call('openReportTemplateModal', $this->template->id)
            ->set('reportTemplateFile', $this->fakeDocx('tpl-b.docx'))
            ->call('uploadReportTemplate');

        $template = $this->template->fresh();
        $this->assertSame('tpl-b.docx', $template->report_template_name);
        $this->assertNotSame($oldPath, $template->report_template_path);
        Storage::disk('local')->assertExists($template->report_template_path);
        Storage::disk('local')->assertMissing($oldPath);
    }

    public function test_hapus_template_kembali_ke_default(): void
    {
        $this->allowAll();

        Livewire::test(TemplateManagement::class)
            ->call('openReportTemplateModal', $this->template->id)
            ->set('reportTemplateFile', $this->fakeDocx())
            ->call('uploadReportTemplate');

        $path = $this->template->fresh()->report_template_path;

        Livewire::test(TemplateManagement::class)
            ->call('confirmDeleteReportTemplate', $this->template->id)
            ->assertSet('showDeleteReportTemplateModal', true)
            ->call('deleteReportTemplate')
            ->assertSet('showDeleteReportTemplateModal', false);

        $template = $this->template->fresh();
        $this->assertNull($template->report_template_path);
        $this->assertNull($template->report_template_status);
        $this->assertFalse($template->hasReportTemplate());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_unduh_template_default_dan_custom(): void
    {
        $this->user->givePermissionTo(['survey_templates_view', 'survey_templates_download_template', 'survey_templates_upload_template']);

        Livewire::test(TemplateManagement::class)
            ->call('downloadDefaultTemplate')
            ->assertFileDownloaded('template-laporan-survey-kondisi.docx');

        $template = $this->template;
        $template->update([
            'report_template_path' => 'testing/report-templates/template-uji/tpl.docx',
            'report_template_name' => 'tpl.docx',
            'report_template_status' => FileStatus::Completed,
        ]);
        Storage::disk('local')->put('testing/report-templates/template-uji/tpl.docx', 'DOCX');

        Livewire::test(TemplateManagement::class)
            ->call('downloadReportTemplate', $template->id)
            ->assertFileDownloaded('template-laporan-template-uji.docx');
    }

    public function test_download_template_custom_tanpa_izin_ditolak(): void
    {
        $this->user->givePermissionTo('survey_templates_view');

        $this->assertFalse(Gate::forUser($this->user)->allows('downloadTemplate', $this->template));
        $this->assertFalse(Gate::forUser($this->user)->allows('uploadTemplate', $this->template));
    }

    public function test_builder_resolve_template_custom_lalu_fallback_default(): void
    {
        // Tanpa template custom -> path default bawaan sistem.
        Storage::disk('local')->put('testing/report-templates/template-uji/tpl.docx', 'DOCX');
        $this->template->update([
            'report_template_path' => 'testing/report-templates/template-uji/tpl.docx',
            'report_template_name' => 'tpl.docx',
            'report_template_status' => FileStatus::Completed,
        ]);

        $local = app(SurveyTemplateService::class)->reportTemplateLocalPath($this->template);
        $this->assertFalse($local['is_temp']);
        $this->assertTrue(is_file($local['path']));

        // Status non-completed / path kosong -> null -> builder pakai default.
        $this->template->update(['report_template_status' => FileStatus::Failed]);
        $this->assertNull(app(SurveyTemplateService::class)->reportTemplateLocalPath($this->template));

        $builder = app(SurveyReportDocxBuilder::class);
        $method = new \ReflectionMethod($builder, 'resolveTemplatePath');

        // Survey milik template dengan file hilang -> fallback default.
        $survey = Survey::create([
            'survey_number' => 'SVY-TPL',
            'ship_id' => null,
            'survey_template_id' => $this->template->id,
            'survey_date' => '2026-01-01',
            'status' => 'draft',
        ]);
        $report = new SurveyReport;
        $report->setRelation('survey', $survey);

        $resolved = $method->invoke($builder, $report);
        $this->assertSame(storage_path(SurveyReportDocxBuilder::TEMPLATE_PATH), $resolved['path']);
        $this->assertFalse($resolved['is_temp']);

        // Survey tanpa template -> fallback default.
        $reportTanpaTemplate = new SurveyReport;
        $reportTanpaTemplate->setRelation('survey', Survey::create([
            'survey_number' => 'SVY-TPL2',
            'ship_id' => null,
            'survey_template_id' => null,
            'survey_date' => '2026-01-01',
            'status' => 'draft',
        ]));
        $resolved2 = $method->invoke($builder, $reportTanpaTemplate);
        $this->assertSame(storage_path(SurveyReportDocxBuilder::TEMPLATE_PATH), $resolved2['path']);
    }

    public function test_regenerate_memakai_snapshot_dan_terapkan_memperbarui_snapshot(): void
    {
        $survey = Survey::create([
            'survey_number' => 'SVY-SNAP',
            'ship_id' => null,
            'survey_template_id' => $this->template->id,
            'survey_date' => '2026-01-01',
            'status' => 'draft',
        ]);
        $report = app(SurveyReportService::class)->getOrCreate($survey);

        // Template custom v1 -> generate pertama menyalinnya sebagai snapshot.
        Storage::disk('local')->put('testing/report-templates/tpl-v1.docx', 'TEMPLATE-V1');
        $this->template->update([
            'report_template_path' => 'testing/report-templates/tpl-v1.docx',
            'report_template_name' => 'tpl-v1.docx',
            'report_template_status' => FileStatus::Completed,
            'report_template_processed_at' => now(),
        ]);

        $builder = app(SurveyReportDocxBuilder::class);
        $method = new \ReflectionMethod($builder, 'resolveTemplatePath');

        $resolved = $method->invoke($builder, $report->fresh());
        $report->refresh();

        $this->assertNotNull($report->report_template_path);
        $this->assertNotNull($report->report_template_applied_at);
        $this->assertSame('TEMPLATE-V1', Storage::disk('local')->get($report->report_template_path));
        $snapshotV1 = $report->report_template_path;

        // Template diganti v2 -> regenerate biasa TETAP pakai snapshot v1.
        Storage::disk('local')->put('testing/report-templates/tpl-v2.docx', 'TEMPLATE-V2');
        $this->template->update([
            'report_template_path' => 'testing/report-templates/tpl-v2.docx',
            'report_template_name' => 'tpl-v2.docx',
        ]);

        $resolved2 = $method->invoke($builder, $report->fresh());
        $this->assertSame('TEMPLATE-V1', file_get_contents($resolved2['path']));
        $this->assertSame($snapshotV1, $report->fresh()->report_template_path);

        // Terapkan (refresh=true) -> template v2 dipakai + snapshot diganti.
        $resolved3 = $method->invoke($builder, $report->fresh(), true);
        $report->refresh();
        $this->assertSame('TEMPLATE-V2', file_get_contents($resolved3['path']));
        $this->assertSame('TEMPLATE-V2', Storage::disk('local')->get($report->report_template_path));
        $this->assertNotSame($snapshotV1, $report->report_template_path);
        $this->assertFalse(Storage::disk('local')->exists($snapshotV1));
    }

    public function test_banner_basi_mengikuti_applied_at_bukan_file_processed(): void
    {
        $service = app(SurveyReportService::class);
        $survey = Survey::create([
            'survey_number' => 'SVY-STALE',
            'ship_id' => null,
            'survey_template_id' => $this->template->id,
            'survey_date' => '2026-01-01',
            'status' => 'draft',
        ]);
        $report = $service->getOrCreate($survey);
        $report->update([
            'file_status' => FileStatus::Completed,
            'file_processed_at' => now(),
        ]);

        // Template diupload ulang setelah generate -> banner muncul.
        $this->template->update([
            'report_template_path' => 'testing/report-templates/tpl-x.docx',
            'report_template_name' => 'tpl-x.docx',
            'report_template_status' => FileStatus::Completed,
            'report_template_processed_at' => now()->addHour(),
        ]);
        $this->assertNotNull($service->staleReportTemplateAt($report->fresh()));

        // Regenerate biasa menaikkan file_processed_at tapi snapshot lama
        // -> banner harus TETAP muncul (template baru belum diterapkan).
        $report->update([
            'file_processed_at' => now()->addHours(2),
            'report_template_applied_at' => now(),
        ]);
        $this->assertNotNull($service->staleReportTemplateAt($report->fresh()));

        // Setelah Terapkan -> snapshot terbaru -> banner hilang.
        $report->update(['report_template_applied_at' => now()->addHours(3)]);
        $this->assertNull($service->staleReportTemplateAt($report->fresh()));
    }
}
