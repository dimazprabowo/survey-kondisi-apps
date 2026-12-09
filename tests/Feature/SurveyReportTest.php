<?php

namespace Tests\Feature;

use App\Enums\FileStatus;
use App\Enums\SurveyItemType;
use App\Jobs\ProcessSurveyReport;
use App\Jobs\ProcessSurveyReportDocumentation;
use App\Models\Notification;
use App\Models\Ship;
use App\Models\Survey;
use App\Models\SurveyAccessRequest;
use App\Models\SurveyReport;
use App\Models\SurveyTemplate;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\SurveyReportDocxBuilder;
use App\Services\SurveyReportService;
use App\Services\SurveyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SurveyReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Ship $ship;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'surveys_view', 'surveys_create', 'surveys_update',
            'survey_reports_view', 'survey_reports_update', 'survey_reports_generate',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->user = User::factory()->create();
        $this->ship = Ship::create([
            'name' => 'KMP. TEST',
            'year_built' => 2000,
            'status' => 'active',
        ]);
    }

    protected function createSurvey(): Survey
    {
        $template = SurveyTemplate::create([
            'name' => 'Template Test',
            'code' => 'TPL-TEST',
            'is_active' => true,
        ]);

        return (new SurveyService)->create([
            'ship_id' => $this->ship->id,
            'survey_template_id' => $template->id,
            'survey_date' => now()->format('Y-m-d'),
            'surveyor' => 'Tester',
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_guest_redirected_dari_halaman_laporan(): void
    {
        $survey = $this->createSurvey();

        $this->get(route('surveys.report', $survey))->assertRedirect();
    }

    public function test_user_tanpa_permission_ditolak(): void
    {
        $survey = $this->createSurvey();

        $this->actingAs($this->user)
            ->get(route('surveys.report', $survey))
            ->assertForbidden();
    }

    public function test_user_berpermission_membuka_laporan_dan_report_terbuat(): void
    {
        $this->user->givePermissionTo('survey_reports_view');
        $survey = $this->createSurvey();

        $this->actingAs($this->user)
            ->get(route('surveys.report', $survey))
            ->assertOk();

        $this->assertTrue(SurveyReport::where('survey_id', $survey->id)->exists());
    }

    public function test_referensi_cap_preview_lengkap_sesuai_master(): void
    {
        $reference = (new SurveyReportService(new SurveyService))->capReference();

        $this->assertSame(['BKI – CAP', 'ABS – CAP', 'BV – CAP', 'PM 62 (SPM)'], $reference['standards']);
        $this->assertStringContainsString('support/dudukan', $reference['introduction']);
        $this->assertStringContainsString('korosi, pitting', $reference['introduction']);
        $this->assertSame(['C', 'V', 'F', 'M'], array_column($reference['categories'], 'code'));
        foreach ($reference['categories'] as $category) {
            $this->assertNotEmpty($category['criteria']);
            foreach ($category['criteria'] as $criterion) {
                $this->assertCount(4, $criterion['scores']);
            }
        }
    }

    public function test_service_menyimpan_meta_dan_sections(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);

        $report = $service->getOrCreate($survey);
        $service->updateMeta($report, [
            'report_number' => 'LAP-TEST-001',
            'report_title' => 'Judul Uji',
            'approver_name' => 'Kepala Cabang',
        ]);
        $service->saveSections($report, ['executive_summary' => 'Ringkasan uji']);

        $report->refresh();
        $this->assertSame('LAP-TEST-001', $report->report_number);
        $this->assertSame(
            'Ringkasan uji',
            $report->sections->firstWhere('key', 'executive_summary')->content
        );
    }

    public function test_versi_generator_lama_dinonaktifkan_saat_editor_dibuka(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $report->update([
            'file_status' => FileStatus::Completed,
            'generator_version' => 'versi-lama',
            'file_path' => 'testing/survey-reports/versi-lama.docx',
            'file_processed_at' => now(),
        ]);

        $refreshedReport = $service->getOrCreate($survey);

        $this->assertNull($refreshedReport->file_status);
        $this->assertNull($refreshedReport->generator_version);
    }

    public function test_perubahan_report_menonaktifkan_file_generate_lama(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $report->update([
            'file_status' => FileStatus::Completed,
            'file_path' => 'testing/survey-reports/report-lama.docx',
            'file_processed_at' => now(),
        ]);

        $service->updateMeta($report, ['report_title' => 'Judul Baru']);
        $this->assertNull($report->fresh()->file_status);

        $report->update(['file_status' => FileStatus::Completed, 'file_processed_at' => now()]);
        $service->saveSections($report, ['executive_summary' => 'Ringkasan yang berubah']);
        $this->assertNull($report->fresh()->file_status);
        $this->assertSame('testing/survey-reports/report-lama.docx', $report->fresh()->file_path);
    }

    public function test_benchmark_chart_endpoint_terauthorize_dan_mengembalikan_png(): void
    {
        $survey = $this->createSurvey();
        $url = route('surveys.report.benchmark', $survey);

        $this->actingAs($this->user)->get($url)->assertForbidden();

        $this->user->givePermissionTo('survey_reports_view');
        $response = $this->actingAs($this->user)->get($url);

        if (! extension_loaded('gd')) {
            $response->assertNotFound();

            return;
        }

        $response->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_bab_tiga_mengikuti_hierarki_nomor_template_word(): void
    {
        $item = (object) [
            'id' => 4001,
            'name' => 'Plat Starboard Side',
            'item_type' => SurveyItemType::Score,
            'score_labels' => ['C', 'V'],
            'has_date_fields' => false,
        ];
        $group = (object) [
            'id' => 3001,
            'name' => 'Bottom Top/Side Shell',
            'items' => collect([$item]),
        ];
        $pumpItem = (object) [
            'id' => 4002,
            'name' => 'FO Pump',
            'item_type' => SurveyItemType::Score,
            'score_labels' => ['MOTOR', 'PUMP', 'PANEL'],
            'has_date_fields' => false,
        ];
        $pumpGroup = (object) [
            'id' => 3002,
            'name' => 'Pump Group',
            'items' => collect([$pumpItem]),
        ];
        $subCategory = (object) [
            'id' => 2001,
            'name' => 'Hull',
            'itemGroups' => collect([$group, $pumpGroup]),
        ];
        $category = (object) [
            'id' => 1001,
            'label' => 'Hull and Construction',
            'subCategories' => collect([$subCategory]),
        ];

        $builder = app(SurveyReportDocxBuilder::class);
        $method = new \ReflectionMethod($builder, 'buildBab3');
        $xml = $method->invoke($builder, [
            'categories' => collect([$category]),
            'responses' => collect(),
            'groupNotes' => collect(),
        ]);
        $text = html_entity_decode(strip_tags($xml));

        $this->assertSame(1, substr_count($xml, '<w:tbl>'));
        $this->assertSame(8, substr_count($xml, '<w:gridCol'));
        $this->assertStringContainsString('<w:shd w:val="clear" w:color="auto" w:fill="4285F4"/>', $xml);
        $this->assertStringContainsString('<w:trHeight w:val="660"/><w:tblHeader/>', $xml);
        $this->assertStringContainsString('<w:trHeight w:val="405"/>', $xml);
        $this->assertStringContainsString('<w:trHeight w:val="300"/>', $xml);
        $this->assertStringContainsString('HULL AND CONSTRUCTION', $text);
        $firstGroupStart = strpos($xml, 'BOTTOM TOP/SIDE SHELL');
        $secondGroupStart = strpos($xml, 'PUMP GROUP');
        $firstGroupXml = substr($xml, $firstGroupStart, $secondGroupStart - $firstGroupStart);
        $this->assertStringContainsString('>C</w:t>', $firstGroupXml);
        $this->assertStringContainsString('>V</w:t>', $firstGroupXml);
        $this->assertStringNotContainsString('MOTOR', $firstGroupXml);
        $this->assertStringContainsString('MOTOR', substr($xml, $secondGroupStart));
        $romanPosition = strpos($xml, '>I</w:t>');
        $subCategoryPosition = strpos($xml, '>1</w:t>');
        $groupPosition = strpos($xml, '>1.1</w:t>');
        $itemPosition = strpos($xml, '>a</w:t>');

        $this->assertNotFalse($romanPosition);
        $this->assertNotFalse($subCategoryPosition);
        $this->assertNotFalse($groupPosition);
        $this->assertNotFalse($itemPosition);
        $this->assertTrue(
            $romanPosition < $subCategoryPosition
            && $subCategoryPosition < $groupPosition
            && $groupPosition < $itemPosition
        );
    }

    public function test_legenda_bab_tiga_mengikuti_deskripsi_label_kustom(): void
    {
        $item = (object) [
            'id' => 4001,
            'name' => 'Plat Starboard Side',
            'item_type' => SurveyItemType::Score,
            'score_labels' => ['V=Visual', 'M=Maintenance', 'Z=Zindex'],
            'has_date_fields' => false,
        ];
        $bareItem = (object) [
            'id' => 4002,
            'name' => 'FO Pump',
            'item_type' => SurveyItemType::Score,
            'score_labels' => ['C', 'X'],
            'has_date_fields' => false,
        ];
        $category = (object) [
            'id' => 1001,
            'label' => 'Hull and Construction',
            'subCategories' => collect([(object) [
                'id' => 2001,
                'name' => 'Hull',
                'itemGroups' => collect([
                    (object) ['id' => 3001, 'name' => 'Shell', 'items' => collect([$item])],
                    (object) ['id' => 3002, 'name' => 'Pump', 'items' => collect([$bareItem])],
                ]),
            ]]),
        ];

        $builder = app(SurveyReportDocxBuilder::class);
        $xml = (new \ReflectionMethod($builder, 'buildBab3'))->invoke($builder, [
            'categories' => collect([$category]),
            'responses' => collect(),
            'groupNotes' => collect(),
        ]);
        $text = html_entity_decode(strip_tags($xml));

        // Explicit descs win; bare C falls back to the built-in map; unknown
        // bare X falls back to the key itself.
        $this->assertStringContainsString('V= Visual', $text);
        $this->assertStringContainsString('M= Maintenance', $text);
        $this->assertStringContainsString('Z= Zindex', $text);
        $this->assertStringContainsString('C= Coating', $text);
        $this->assertStringContainsString('X= X', $text);

        // Headers and score cells keep using the key only — the desc appears
        // only inside the "K= Desc" legend text.
        $this->assertStringContainsString('>Z</w:t>', $xml);
        $this->assertStringNotContainsString('>Zindex</w:t>', $xml);

        // Parser normalisation: spacing tolerated, dedupes by key.
        $this->assertSame(['V=Visual', 'M'], score_labels_parse(' V = Visual , M '));
        $this->assertSame(['V=Video', 'Z'], score_labels_parse('V=Visual, V=Video, Z'));
        $this->assertSame(['C', 'V'], score_labels_parse(''));
    }

    public function test_note_grup_item_hanya_dirender_bila_ada_catatan(): void
    {
        $item = (object) [
            'id' => 4001,
            'name' => 'Plat Starboard Side',
            'item_type' => SurveyItemType::Score,
            'score_labels' => ['C', 'V'],
            'has_date_fields' => false,
        ];
        $groupWithNote = (object) [
            'id' => 3001,
            'name' => 'Bottom Top/Side Shell',
            'items' => collect([$item]),
        ];
        $groupWithoutNote = (object) [
            'id' => 3002,
            'name' => 'Pump Group',
            'items' => collect([$item]),
        ];
        $subCategory = (object) [
            'id' => 2001,
            'name' => 'Hull',
            'itemGroups' => collect([$groupWithNote, $groupWithoutNote]),
        ];
        $category = (object) [
            'id' => 1001,
            'label' => 'Hull and Construction',
            'subCategories' => collect([$subCategory]),
        ];

        $builder = app(SurveyReportDocxBuilder::class);
        $method = new \ReflectionMethod($builder, 'buildBab3');
        $xml = $method->invoke($builder, [
            'categories' => collect([$category]),
            'responses' => collect(),
            'groupNotes' => collect([
                3001 => collect([(object) ['note' => 'Catatan pertama']]),
            ]),
        ]);

        $this->assertSame(1, substr_count($xml, '>Note:</w:t>'));
        $this->assertStringContainsString('Catatan pertama', $xml);
    }

    public function test_cap_breakdown_menomori_tujuh_kategori_secara_berurutan(): void
    {
        $categories = collect(range(1, 7))->map(fn ($number) => (object) [
            'id' => $number,
            'label' => 'Category '.$number,
            'subCategories' => collect(),
        ]);
        $builder = app(SurveyReportDocxBuilder::class);
        $method = new \ReflectionMethod($builder, 'buildCapBreakdown');
        $xml = $method->invoke($builder, [
            'categories' => $categories,
            'responses' => collect(),
            'ship' => (object) ['name' => 'KMP TEST'],
            'overallCap' => 3.5,
        ]);

        // Header 9 kolom + wrapper 3 kolom berisi 2 tabel nested @4 kolom
        $this->assertSame(4, substr_count($xml, '<w:tbl>'));
        $this->assertSame(20, substr_count($xml, '<w:gridCol'));
        foreach (range(1, 7) as $number) {
            $this->assertStringContainsString('>'.$number.'. Category '.$number.'</w:t>', $xml);
        }
        $this->assertStringNotContainsString('>9. Category', $xml);
        $this->assertStringNotContainsString('>10. Category', $xml);
        $this->assertStringNotContainsString('>11. Category', $xml);
    }

    public function test_upload_dokumentasi_disimpan_temp_dan_diproses_async(): void
    {
        Storage::fake('local');
        Queue::fake();
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        $documentation = $service->requestDocumentationUpload(
            $report,
            1001,
            UploadedFile::fake()->image('temuan.png', 1200, 800),
            ['x' => 0, 'y' => 0, 'width' => 1200, 'height' => 800]
        );

        $this->assertSame(FileStatus::Processing, $documentation->file_status);
        $this->assertDatabaseHas('survey_report_documentations', [
            'survey_report_id' => $report->id,
            'survey_category_id' => 1001,
            'file_status' => FileStatus::Processing->value,
        ]);
        Queue::assertPushed(ProcessSurveyReportDocumentation::class, function ($job) {
            Storage::disk('local')->assertExists($job->tempPath);

            return true;
        });

        $tempPath = Storage::disk('local')->allFiles('temp/survey-report-documentations')[0];
        (new ProcessSurveyReportDocumentation(
            $documentation->id,
            $tempPath,
            ['x' => 0, 'y' => 0, 'width' => 1200, 'height' => 800]
        ))->handle(app(FileStorageService::class));

        $documentation->refresh();
        $this->assertSame(FileStatus::Completed, $documentation->file_status);
        Storage::disk('local')->assertExists($documentation->file_path);
        $imageSize = getimagesize(Storage::disk('local')->path($documentation->file_path));
        $this->assertSame(1200, $imageSize[0]);
        $this->assertSame(800, $imageSize[1]);
        $this->assertSame('image/jpeg', $imageSize['mime']);
    }

    public function test_dokumentasi_menggunakan_filesystem_disk_s3_untuk_file_final(): void
    {
        Storage::fake('local');
        Storage::fake('s3');
        Queue::fake();
        config(['filesystems.default' => 's3']);

        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $cropData = ['x' => 0, 'y' => 0, 'width' => 900, 'height' => 600];
        $documentation = $service->requestDocumentationUpload(
            $report,
            1001,
            UploadedFile::fake()->image('temuan-s3.png', 900, 600),
            $cropData
        );
        $tempPath = Storage::disk('local')->allFiles('temp/survey-report-documentations')[0];

        (new ProcessSurveyReportDocumentation($documentation->id, $tempPath, $cropData))
            ->handle(app(FileStorageService::class));

        $documentation->refresh();
        $this->assertSame(FileStatus::Completed, $documentation->file_status);
        Storage::disk('s3')->assertExists($documentation->file_path);
        Storage::disk('local')->assertMissing($tempPath);
        $this->assertStringStartsWith('testing/survey-report-documentations/', $documentation->file_path);
    }

    public function test_xml_gambar_dokumentasi_mendeklarasikan_namespace_drawingml(): void
    {
        $builder = app(SurveyReportDocxBuilder::class);
        $method = new \ReflectionMethod($builder, 'imageDrawing');
        $drawing = $method->invoke($builder, 'rId999', 1001);
        $xml = '<root '
            .'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            .'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .$drawing.'</root>';

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $document = new \DOMDocument;
        $this->assertTrue($document->loadXML($xml));
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->assertSame([], $errors);
        $this->assertStringContainsString('xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"', $drawing);
        $this->assertStringContainsString('xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"', $drawing);
    }

    public function test_docx_hasil_generate_lengkap_dan_tanpa_placeholder_tersisa(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $path = app(SurveyReportDocxBuilder::class)->build($report);

        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true);
            $xml = $zip->getFromName('word/document.xml');
            $settings = $zip->getFromName('word/settings.xml');
            $zip->close();

            $this->assertIsString($xml);
            $this->assertStringContainsString('<w:updateFields w:val="true"/>', $settings);
            $this->assertDoesNotMatchRegularExpression('/\$\{[^}]+\}/', $xml);
            foreach ([
                'LAPORAN AKHIR',
                'LEMBAR PENGESAHAN',
                'EXECUTIVE SUMMARY',
                'DAFTAR ISI',
                'BAB I.',
                'BAB II.',
                'BAB III.',
                'BAB IV',
                'LAMPIRAN',
            ] as $heading) {
                $this->assertStringContainsString($heading, $xml);
            }
            $this->assertStringContainsString('CATEGORY', $xml);
            $this->assertStringContainsString('CAP SCORE', $xml);
            $this->assertStringContainsString('Item Pemeriksaan', $xml);
            $this->assertStringContainsString('Keterangan', $xml);
            $this->assertStringContainsString('Dokumentasi', $xml);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_cap_breakdown_intro_terseed_backfill_dan_resolve_token(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        // Section terseed dengan default bertoken dinamis.
        $section = $report->sections->firstWhere('key', 'cap_breakdown_intro');
        $this->assertNotNull($section);
        $this->assertStringContainsString('{nama_kapal}', $section->content);
        $this->assertStringContainsString('{cap_kesimpulan}', $section->content);

        // Report lama tanpa key → backfill di getOrCreate berikutnya.
        $report->sections()->where('key', 'cap_breakdown_intro')->delete();
        $report = $service->getOrCreate($survey);
        $this->assertNotNull($report->sections->firstWhere('key', 'cap_breakdown_intro'));

        // Default ter-resolve saat generate: token hilang, nama kapal muncul.
        $path = app(SurveyReportDocxBuilder::class)->build($report);
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();

            $this->assertIsString($xml);
            $this->assertStringNotContainsString('{nama_kapal}', $xml);
            $this->assertStringNotContainsString('{cap_kesimpulan}', $xml);
            $this->assertStringContainsString('KMP. TEST', $xml);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_cap_breakdown_intro_kustom_dipakai_apa_adanya_di_docx(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        $service->saveSections($report->fresh(), [
            'cap_breakdown_intro' => 'Kalimat pembuka kustom XYZ tanpa token.',
        ]);
        $path = app(SurveyReportDocxBuilder::class)->build($report->fresh());

        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();

            $this->assertIsString($xml);
            $this->assertStringContainsString('Kalimat pembuka kustom XYZ tanpa token.', $xml);
            // Kalimat kesimpulan default tidak lagi dirender.
            $this->assertStringNotContainsString('Adapun rincian penilaian sebagai berikut', $xml);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_narasi_benchmark_dan_temuan_terseed_backfill_dan_resolve_token(): void
    {
        $this->ship->update(['ship_type' => 'Ro-Ro Passenger']);
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        foreach (['benchmark_intro', 'benchmark_closing', 'temuan_intro'] as $key) {
            $section = $report->sections->firstWhere('key', $key);
            $this->assertNotNull($section, "Section {$key} tidak terseed");
        }
        $this->assertStringContainsString('{nama_kapal}', $report->sections->firstWhere('key', 'benchmark_intro')->content);
        $this->assertStringContainsString('{tipe_kapal}', $report->sections->firstWhere('key', 'benchmark_intro')->content);

        // Report lama tanpa key → backfill di getOrCreate berikutnya.
        $report->sections()->whereIn('key', ['benchmark_intro', 'benchmark_closing', 'temuan_intro'])->delete();
        $report = $service->getOrCreate($survey);
        foreach (['benchmark_intro', 'benchmark_closing', 'temuan_intro'] as $key) {
            $this->assertNotNull($report->sections->firstWhere('key', $key), "Section {$key} tidak di-backfill");
        }

        // Default ter-resolve saat generate: token hilang, marker terganti.
        $path = app(SurveyReportDocxBuilder::class)->build($report);
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();

            $this->assertIsString($xml);
            foreach (['benchmark_intro', 'benchmark_closing', 'temuan_intro'] as $marker) {
                $this->assertStringNotContainsString('${'.$marker.'}', $xml);
            }
            $this->assertStringNotContainsString('{nama_kapal}', $xml);
            $this->assertStringNotContainsString('{tipe_kapal}', $xml);
            $this->assertStringNotContainsString('{jumlah_pembanding}', $xml);
            $this->assertStringContainsString('KMP. TEST', $xml);
            // Tipe kapal dari token, bukan hardcode master.
            $this->assertStringContainsString('database kapal '.$this->ship->ship_type, $xml);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_narasi_temuan_intro_kustom_dipakai_apa_adanya_di_docx(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        $service->saveSections($report->fresh(), [
            'temuan_intro' => 'Pengantar temuan kustom ABC.',
            'benchmark_closing' => 'Penutup grafik kustom DEF.',
        ]);
        $path = app(SurveyReportDocxBuilder::class)->build($report->fresh());

        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();

            $this->assertIsString($xml);
            $this->assertStringContainsString('Pengantar temuan kustom ABC.', $xml);
            $this->assertStringContainsString('Penutup grafik kustom DEF.', $xml);
            // Narasi default tidak lagi dirender.
            $this->assertStringNotContainsString('Grafik diatas menunjukan posisi', $xml);
            $this->assertStringNotContainsString('Tabel berikut menyajikan ringkasan hasil temuan inspeksi', $xml);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_template_menyimpan_daftar_isi_master_dan_update_fields(): void
    {
        // Template wajib hasil build_report_template.php dari master. Bila
        // template dibuka lalu disimpan ulang di Word/OnlyOffice, field TOC
        // di-rebuild saat BAB III masih marker ${bab3} -> entri kategori
        // hilang dari daftar isi dan updateFields terhapus.
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(storage_path('app/private/templates/report-charter-condition.docx')) === true);
        $document = $zip->getFromName('word/document.xml');
        $settings = $zip->getFromName('word/settings.xml');
        $zip->close();

        $this->assertStringContainsString('<w:updateFields w:val="true"/>', $settings);
        $this->assertSame(7, substr_count($document, '<w:pStyle w:val="TOC2"/>'));
        foreach (['HULL AND CONSTRUCTION', 'ENGINE ROOM AND MACHINERY', 'SHIP SAFETY AND OPERATION'] as $category) {
            $this->assertStringContainsString($category, $document);
        }
    }

    public function test_nilai_skalar_dengan_karakter_xml_di_escape_saat_generate(): void
    {
        $this->ship->update([
            'name' => 'KMP. A & B',
            'main_engine' => 'MAN B&W 9L27/38',
            'builder' => 'PT. Dock <Shipyard>',
            'loa' => '54.67 m',
        ]);
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $path = app(SurveyReportDocxBuilder::class)->build($report);

        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path) === true);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();

            $this->assertIsString($xml);
            $previous = libxml_use_internal_errors(true);
            libxml_clear_errors();
            $document = new \DOMDocument;
            $this->assertTrue($document->loadXML($xml));
            $this->assertSame([], libxml_get_errors());
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $this->assertStringContainsString('MAN B&amp;W 9L27/38', $xml);
            $this->assertStringNotContainsString('MAN B&W 9L27/38', $xml);
            $this->assertStringContainsString('>54.67</w:t>', $xml);
            $this->assertStringNotContainsString('>54.67 m</w:t>', $xml);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_judul_kategori_bab3_memakai_numbering_tersendiri_agar_konsisten_di_onlyoffice(): void
    {
        $survey = $this->createSurvey();
        $survey->update(['structure' => [
            'categories' => [
                ['id' => 1, 'label' => 'Hull & Construction', 'order_num' => 1, 'subCategories' => []],
                ['id' => 2, 'label' => 'Engine Room', 'order_num' => 2, 'subCategories' => []],
            ],
        ]]);
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $path = app(SurveyReportDocxBuilder::class)->build($report);

        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true);
            $document = $zip->getFromName('word/document.xml');
            $numbering = $zip->getFromName('word/numbering.xml');
            $zip->close();

            // List desimal satu level khusus judul kategori didaftarkan — bukan
            // warisan "%1%2" Heading2 yang dirender "11, 12" oleh OnlyOffice.
            preg_match_all('/<w:num w:numId="(\d+)"/', $numbering, $nums);
            preg_match_all('/w:abstractNumId="(\d+)"/', $numbering, $abstracts);
            $newNumId = max(array_map('intval', $nums[1]));
            $newAbstractId = max(array_map('intval', $abstracts[1]));
            $this->assertStringContainsString(
                '<w:num w:numId="'.$newNumId.'"><w:abstractNumId w:val="'.$newAbstractId.'"/></w:num>',
                $numbering
            );
            $this->assertMatchesRegularExpression(
                '/<w:abstractNum w:abstractNumId="'.$newAbstractId.'">.*?<w:numFmt w:val="decimal"\/>.*?<w:lvlText w:val="%1"\/>/s',
                $numbering
            );

            // Semua judul kategori Heading2 membawa numPr eksplisit ke numId baru.
            preg_match_all('/<w:p\b.*?<\/w:p>/s', $document, $paragraphs);
            $heading2 = array_filter(
                $paragraphs[0],
                fn ($paragraph) => str_contains($paragraph, 'w:pStyle w:val="Heading2"')
            );
            $this->assertNotEmpty($heading2);
            foreach ($heading2 as $paragraph) {
                $this->assertStringContainsString('<w:numId w:val="'.$newNumId.'"/>', $paragraph);
            }
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_generate_sukses_menghapus_revisi_edit_lama(): void
    {
        Storage::fake('local');
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $editedPath = 'testing/survey-reports/kmp-test/edited.docx';
        Storage::disk('local')->put($editedPath, 'EDITED-OLD');
        $report->update([
            'edited_file_path' => $editedPath,
            'edited_file_name' => 'edited.docx',
            'edited_file_size' => 10,
            'edited_at' => now(),
            'edited_by' => $this->user->id,
        ]);

        (new ProcessSurveyReport($report->id))->handle(
            app(SurveyReportDocxBuilder::class),
            app(FileStorageService::class),
        );

        $report->refresh();
        $this->assertSame(FileStatus::Completed, $report->file_status);
        $this->assertNull($report->edited_file_path);
        $this->assertNull($report->edited_at);
        Storage::disk('local')->assertMissing($editedPath);
        Storage::disk('local')->assertExists($report->file_path);
    }

    public function test_generate_menandai_processing_dan_dispatch_job(): void
    {
        Queue::fake();
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        $service->requestGenerate($report);

        $report->refresh();
        $this->assertSame(FileStatus::Processing, $report->file_status);
        Queue::assertPushed(ProcessSurveyReport::class);
    }

    public function test_generate_notifikasi_owner_dan_generator_bukan_kolaborator(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $generator = User::factory()->create();
        $collaborator = User::factory()->create();
        $survey = $this->createSurvey();
        $survey->update(['created_by' => $owner->id]);
        SurveyAccessRequest::create([
            'survey_id' => $survey->id,
            'user_id' => $collaborator->id,
            'status' => 'approved',
        ]);

        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        (new ProcessSurveyReport($report->id, $generator->id))->handle(
            app(SurveyReportDocxBuilder::class),
            app(FileStorageService::class),
        );

        $this->assertDatabaseHas('notifications', [
            'user_id' => $generator->id,
            'title' => 'Laporan Survey Selesai',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'title' => 'Laporan Survey Selesai',
        ]);
        // Kolaborator akses edit tidak ikut dinotifikasi
        $this->assertDatabaseMissing('notifications', ['user_id' => $collaborator->id]);
    }

    public function test_generate_oleh_owner_hanya_notifikasi_sekali(): void
    {
        Storage::fake('local');
        $survey = $this->createSurvey(); // created_by = $this->user

        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        (new ProcessSurveyReport($report->id, $this->user->id))->handle(
            app(SurveyReportDocxBuilder::class),
            app(FileStorageService::class),
        );

        $this->assertSame(1, Notification::where('user_id', $this->user->id)
            ->where('title', 'Laporan Survey Selesai')->count());
    }

    public function test_generate_benchmark_chart_menyimpan_file_dan_menandai_docx_outdated(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('Ekstensi GD tidak tersedia.');
        }

        Storage::fake('local');
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $report->update(['file_status' => FileStatus::Completed, 'file_processed_at' => now()]);

        $service->generateBenchmarkChart($report);
        $report->refresh();

        $this->assertNotNull($report->benchmark_chart_path);
        $this->assertSame('benchmark-kmp-test.png', $report->benchmark_chart_name);
        $this->assertNotNull($report->benchmark_chart_size);
        $this->assertNotNull($report->benchmark_chart_generated_at);
        Storage::disk('local')->assertExists($report->benchmark_chart_path);
        $this->assertStringStartsWith('PNG', substr(Storage::disk('local')->get($report->benchmark_chart_path), 1));
        // Isi dokumen berubah -> file generate lama ditandai outdated
        $this->assertNull($report->file_status);
    }

    public function test_generate_benchmark_chart_ulang_menggantikan_file_lama(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('Ekstensi GD tidak tersedia.');
        }

        Storage::fake('local');
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        $service->generateBenchmarkChart($report);
        $report->refresh();
        $oldPath = $report->benchmark_chart_path;

        $this->travel(2)->seconds();
        $service->generateBenchmarkChart($report);
        $report->refresh();

        $this->assertNotSame($oldPath, $report->benchmark_chart_path);
        Storage::disk('local')->assertExists($report->benchmark_chart_path);
        Storage::disk('local')->assertMissing($oldPath);
    }

    public function test_toggle_include_benchmark_chart_memperbarui_flag_dan_outdated(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);
        $report->update(['file_status' => FileStatus::Completed, 'file_processed_at' => now()]);

        $this->assertTrue($report->fresh()->include_benchmark_chart);

        $service->setBenchmarkChartIncluded($report, false);
        $report->refresh();
        $this->assertFalse($report->include_benchmark_chart);
        $this->assertNull($report->file_status);

        // Nilai yang sama tidak menimbulkan perubahan
        $report->update(['file_status' => FileStatus::Completed, 'file_processed_at' => now()]);
        $service->setBenchmarkChartIncluded($report, false);
        $this->assertSame(FileStatus::Completed, $report->fresh()->file_status);
    }

    public function test_download_benchmark_chart_null_tanpa_file_dan_route_menyajikan_file_tersimpan(): void
    {
        Storage::fake('local');
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        $this->assertNull($service->downloadBenchmarkChart($report));

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        Storage::disk('local')->put('testing/benchmark/tersimpan.png', $png);
        $report->update(['benchmark_chart_path' => 'testing/benchmark/tersimpan.png']);

        $this->assertNotNull($service->downloadBenchmarkChart($report));

        // Preview route menyajikan file tersimpan (bukan render live)
        $this->user->givePermissionTo('survey_reports_view');
        $this->actingAs($this->user)->get(route('surveys.report.benchmark', $survey))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->assertSame($png, $this->app->call(fn () => Storage::disk('local')->get('testing/benchmark/tersimpan.png')));
    }

    public function test_builder_memakai_file_grafik_tersimpan_di_docx(): void
    {
        Storage::fake('local');
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        Storage::disk('local')->put('testing/benchmark/tersimpan.png', $png);
        $report->update(['benchmark_chart_path' => 'testing/benchmark/tersimpan.png']);

        $path = app(SurveyReportDocxBuilder::class)->build($report);

        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path) === true);
            $found = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (str_starts_with($zip->getNameIndex($i), 'word/media/')
                    && $zip->getFromIndex($i) === $png) {
                    $found = true;
                    break;
                }
            }
            $zip->close();

            $this->assertTrue($found, 'File grafik tersimpan tidak disematkan ke DOCX.');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_builder_mengosongkan_placeholder_saat_grafik_tidak_disertakan(): void
    {
        $survey = $this->createSurvey();
        $service = new SurveyReportService(new SurveyService);
        $report = $service->getOrCreate($survey);

        // setImageValue PhpWord menyisipkan <w:pict> (VML), bukan <w:drawing>
        $countPicts = function (SurveyReport $r): array {
            $path = app(SurveyReportDocxBuilder::class)->build($r);
            $zip = new \ZipArchive;
            $zip->open($path);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            unlink($path);

            return [$xml, substr_count($xml, '<w:pict>')];
        };

        [$xmlOn, $pictsOn] = $countPicts($report);
        $this->assertStringNotContainsString('benchmark_chart', $xmlOn);

        $report->update(['include_benchmark_chart' => false]);
        [$xmlOff, $pictsOff] = $countPicts($report->fresh());
        $this->assertStringNotContainsString('benchmark_chart', $xmlOff);

        if (extension_loaded('gd')) {
            // Grafik disertakan -> satu <w:pict> tambahan dari setImageValue
            $this->assertSame($pictsOff + 1, $pictsOn);
        } else {
            $this->assertSame($pictsOff, $pictsOn);
        }
    }
}
