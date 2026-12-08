<?php

namespace Tests\Feature;

use App\Enums\FileStatus;
use App\Events\ReportTemplateProcessed;
use App\Livewire\Surveys\SurveyManagement;
use App\Models\Survey;
use App\Models\SurveyFolder;
use App\Models\SurveyReport;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Services\SurveyFolderService;
use App\Services\SurveyReportDocxBuilder;
use App\Services\SurveyTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class FolderReportTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected SurveyFolder $folder;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['surveys_view', 'survey_folders_create', 'survey_folders_update', 'survey_folders_delete'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->folder = SurveyFolder::create([
            'name' => 'Folder Uji',
            'created_by' => $this->user->id,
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

    public function test_upload_modal_folder_ditolak_tanpa_izin(): void
    {
        $this->user->givePermissionTo('surveys_view');

        Livewire::test(SurveyManagement::class)
            ->call('openFolderReportTemplateModal', $this->folder->id)
            ->assertNotDispatched('open-modal');
    }

    public function test_upload_template_folder_tersimpan_via_job(): void
    {
        $this->user->givePermissionTo(['surveys_view', 'survey_folders_update']);

        Livewire::test(SurveyManagement::class)
            ->call('openFolderReportTemplateModal', $this->folder->id)
            ->assertDispatched('open-modal')
            ->set('folderReportTemplateFile', $this->fakeDocx('tpl-folder.docx'))
            ->call('uploadFolderReportTemplate');

        $folder = $this->folder->fresh();
        $this->assertSame(FileStatus::Completed, $folder->report_template_status);
        $this->assertSame('tpl-folder.docx', $folder->report_template_name);
        $this->assertNotNull($folder->report_template_processed_at);
        $this->assertTrue($folder->hasReportTemplate());
        Storage::disk('local')->assertExists($folder->report_template_path);
        $this->assertStringContainsString('report-templates', $folder->report_template_path);
    }

    public function test_upload_template_folder_menolak_non_docx(): void
    {
        $this->user->givePermissionTo(['surveys_view', 'survey_folders_update']);

        Livewire::test(SurveyManagement::class)
            ->call('openFolderReportTemplateModal', $this->folder->id)
            ->set('folderReportTemplateFile', UploadedFile::fake()->create('dokumen.pdf', 100, 'application/pdf'))
            ->call('uploadFolderReportTemplate')
            ->assertHasErrors(['folderReportTemplateFile']);

        $this->assertNull($this->folder->fresh()->report_template_path);
    }

    public function test_hapus_template_folder(): void
    {
        $this->allowAll();

        Livewire::test(SurveyManagement::class)
            ->call('openFolderReportTemplateModal', $this->folder->id)
            ->set('folderReportTemplateFile', $this->fakeDocx())
            ->call('uploadFolderReportTemplate');

        $path = $this->folder->fresh()->report_template_path;

        Livewire::test(SurveyManagement::class)
            ->call('confirmDeleteFolderReportTemplate', $this->folder->id)
            ->assertSet('showDeleteFolderTemplateModal', true)
            ->call('deleteFolderReportTemplate')
            ->assertSet('showDeleteFolderTemplateModal', false);

        $folder = $this->folder->fresh();
        $this->assertNull($folder->report_template_path);
        $this->assertNull($folder->report_template_status);
        $this->assertFalse($folder->hasReportTemplate());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_unduh_template_folder(): void
    {
        $this->user->givePermissionTo(['surveys_view', 'survey_folders_update']);

        $this->folder->update([
            'report_template_path' => 'testing/report-templates/folder-uji/tpl.docx',
            'report_template_name' => 'tpl.docx',
            'report_template_status' => FileStatus::Completed,
        ]);
        Storage::disk('local')->put('testing/report-templates/folder-uji/tpl.docx', 'DOCX');

        Livewire::test(SurveyManagement::class)
            ->call('downloadFolderReportTemplate', $this->folder->id)
            ->assertFileDownloaded('template-laporan-folder-folder-uji.docx');
    }

    public function test_download_template_folder_tanpa_izin_ditolak(): void
    {
        $user = User::factory()->create(); // tanpa permission sama sekali

        $this->assertFalse(Gate::forUser($user)->allows('downloadTemplate', $this->folder));
        $this->assertFalse(Gate::forUser($user)->allows('uploadTemplate', $this->folder));
    }

    public function test_builder_prioritas_folder_di_atas_form_template(): void
    {
        Storage::disk('local')->put('testing/report-templates/folder-uji/tpl-folder.docx', 'DOCX-FOLDER');
        Storage::disk('local')->put('testing/report-templates/tpl-form/tpl-form.docx', 'DOCX-FORM');

        $this->folder->update([
            'report_template_path' => 'testing/report-templates/folder-uji/tpl-folder.docx',
            'report_template_name' => 'tpl-folder.docx',
            'report_template_status' => FileStatus::Completed,
        ]);
        $formTemplate = SurveyTemplate::create([
            'name' => 'Template Form',
            'code' => 'TPL-FORM',
            'is_active' => true,
            'report_template_path' => 'testing/report-templates/tpl-form/tpl-form.docx',
            'report_template_name' => 'tpl-form.docx',
            'report_template_status' => FileStatus::Completed,
        ]);

        $survey = Survey::create([
            'survey_number' => 'SVY-FLD',
            'ship_id' => null,
            'survey_template_id' => $formTemplate->id,
            'survey_folder_id' => $this->folder->id,
            'survey_date' => '2026-01-01',
            'status' => 'draft',
        ]);
        $report = new SurveyReport;
        $report->setRelation('survey', $survey);

        $builder = app(SurveyReportDocxBuilder::class);
        $method = new \ReflectionMethod($builder, 'resolveTemplatePath');

        // Folder custom menang atas template form.
        $resolved = $method->invoke($builder, $report);
        $this->assertStringContainsString('tpl-folder.docx', $resolved['path']);

        // Folder tanpa template valid -> jatuh ke template form.
        $this->folder->update(['report_template_status' => FileStatus::Failed]);
        $survey->unsetRelation('folder');
        $resolved = $method->invoke($builder, $report);
        $this->assertStringContainsString('tpl-form.docx', $resolved['path']);

        // Keduanya kosong -> default.
        $formTemplate->update(['report_template_status' => FileStatus::Failed]);
        $survey->unsetRelation('template');
        $resolved = $method->invoke($builder, $report);
        $this->assertSame(storage_path(SurveyReportDocxBuilder::TEMPLATE_PATH), $resolved['path']);
    }

    public function test_hapus_folder_juga_menghapus_file_template(): void
    {
        $this->allowAll();
        Storage::disk('local')->put('testing/report-templates/folder-uji/tpl.docx', 'DOCX');
        $this->folder->update([
            'report_template_path' => 'testing/report-templates/folder-uji/tpl.docx',
            'report_template_name' => 'tpl.docx',
            'report_template_status' => FileStatus::Completed,
        ]);

        app(SurveyFolderService::class)->delete($this->folder);

        $this->assertNull(SurveyFolder::find($this->folder->id));
        Storage::disk('local')->assertMissing('testing/report-templates/folder-uji/tpl.docx');
    }

    public function test_upload_selesai_memicu_broadcast_status(): void
    {
        $this->user->givePermissionTo(['surveys_view', 'survey_folders_update']);
        Event::fake([ReportTemplateProcessed::class]);

        Livewire::test(SurveyManagement::class)
            ->call('openFolderReportTemplateModal', $this->folder->id)
            ->set('folderReportTemplateFile', $this->fakeDocx())
            ->call('uploadFolderReportTemplate');

        Event::assertDispatched(
            ReportTemplateProcessed::class,
            fn ($e) => $e->ownerId === $this->folder->id
                && $e->ownerClass === SurveyFolder::class
                && $e->status === FileStatus::Completed->value
                && $e->userId === $this->user->id
        );
    }

    public function test_upload_processing_basi_ditandai_gagal(): void
    {
        // Upload folder & form template yang macet >10 menit -> Failed.
        \DB::table('survey_folders')->where('id', $this->folder->id)->update([
            'report_template_status' => 'processing',
            'report_template_name' => 'stuck.docx',
            'updated_at' => now()->subMinutes(30),
        ]);
        $template = SurveyTemplate::create(['name' => 'Tpl Stuck', 'code' => 'TPL-STUCK']);
        \DB::table('survey_templates')->where('id', $template->id)->update([
            'report_template_status' => 'processing',
            'updated_at' => now()->subMinutes(30),
        ]);

        // Upload baru (baru saja processing) TIDAK boleh ikut ditandai.
        $folderBaru = SurveyFolder::create(['name' => 'Folder Baru', 'created_by' => $this->user->id]);
        $folderBaru->update(['report_template_status' => FileStatus::Processing]);

        app(SurveyFolderService::class)->failStaleReportTemplateUploads();
        app(SurveyTemplateService::class)->failStaleReportTemplateUploads();

        $this->assertSame(FileStatus::Failed, $this->folder->fresh()->report_template_status);
        $this->assertSame('Proses upload terputus — silakan upload ulang.', $this->folder->fresh()->report_template_error);
        $this->assertSame(FileStatus::Failed, $template->fresh()->report_template_status);
        $this->assertSame(FileStatus::Processing, $folderBaru->fresh()->report_template_status);
    }
}
