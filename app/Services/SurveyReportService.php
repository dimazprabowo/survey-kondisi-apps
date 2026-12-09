<?php

namespace App\Services;

use App\Enums\FileStatus;
use App\Jobs\ProcessSurveyReport;
use App\Jobs\ProcessSurveyReportDocumentation;
use App\Models\Survey;
use App\Models\SurveyFolder;
use App\Models\SurveyGroupNote;
use App\Models\SurveyReport;
use App\Models\SurveyReportDocumentation;
use App\Models\SurveyResponse;
use App\Models\SurveyTemplate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SurveyReportService
{
    public const GENERATOR_VERSION = '2026-10-report-v39';

    public function __construct(protected SurveyService $surveyService) {}

    /**
     * Ambil report untuk survey; buat otomatis (lazy) dengan konten default
     * bila belum ada — report selalu 1:1 dengan survey.
     */
    public function getOrCreate(Survey $survey): SurveyReport
    {
        return DB::transaction(function () use ($survey) {
            $report = SurveyReport::firstOrCreate(
                ['survey_id' => $survey->id],
                [
                    'report_number' => $this->generateReportNumber(),
                    'report_title' => 'JASA KONSULTAN INDEPENDENT SURVEY KONDISI',
                ]
            );

            if ($report->wasRecentlyCreated) {
                $this->seedDefaultSections($report, $survey);
            } else {
                // Backfill section ber-key tetap yang belum ada (mis. bab1_intro
                // untuk report yang dibuat sebelum section ini ada). Konten hasil
                // edit user tidak disentuh — hanya key yang benar-benar absen.
                $existingKeys = $report->sections()->pluck('key');
                $order = (int) $report->sections()->max('order_num') + 1;
                foreach ($this->fixedSectionDefaults($survey) as $key => $content) {
                    if (! $existingKeys->contains($key)) {
                        $report->sections()->create(compact('key', 'content', 'order'));
                        $order++;
                    }
                }

                if ($report->file_status === FileStatus::Completed
                    && $report->generator_version !== self::GENERATOR_VERSION) {
                    $this->markGeneratedFileOutdated($report);
                    $report->save();
                }
            }

            return $report;
        });
    }

    public function updateMeta(SurveyReport $report, array $data): SurveyReport
    {
        $report->fill($data);
        if ($report->isDirty()) {
            $this->markGeneratedFileOutdated($report);
        }
        $report->save();

        return $report;
    }

    /**
     * Upsert konten narasi per section (key => content).
     */
    public function saveSections(SurveyReport $report, array $sections): void
    {
        DB::transaction(function () use ($report, $sections) {
            $changed = false;
            foreach ($sections as $key => $content) {
                $section = $report->sections()->firstOrNew(['key' => $key]);
                $section->content = $content;
                if ($section->isDirty()) {
                    $section->save();
                    $changed = true;
                }
            }

            if ($changed) {
                $this->markGeneratedFileOutdated($report);
                $report->save();
            }
        });
    }

    /**
     * Tandai report sedang diproses lalu dispatch job generate DOCX.
     */
    public function requestGenerate(SurveyReport $report, ?int $userId = null, bool $applyNewTemplate = false): SurveyReport
    {
        $report->update([
            'file_status' => FileStatus::Processing,
            'file_error' => null,
        ]);

        ProcessSurveyReport::dispatch($report->id, $userId, $applyNewTemplate);

        return $report;
    }

    public function requestDocumentationUpload(
        SurveyReport $report,
        int $categoryId,
        UploadedFile $photo,
        array $cropData
    ): SurveyReportDocumentation {
        $storage = app(FileStorageService::class);
        $temp = $storage->storeTemp($photo, 'survey-report-documentations');

        try {
            $documentation = DB::transaction(function () use ($report, $categoryId, $cropData) {
                $documentation = $report->documentations()->updateOrCreate(
                    ['survey_category_id' => $categoryId],
                    [
                        'file_status' => FileStatus::Processing,
                        'file_error' => null,
                        'crop_data' => $cropData,
                    ]
                );
                $this->markGeneratedFileOutdated($report);
                $report->save();

                return $documentation;
            });

            ProcessSurveyReportDocumentation::dispatch($documentation->id, $temp['path'], $cropData);

            return $documentation;
        } catch (\Throwable $e) {
            $storage->deleteTemp($temp['path']);
            throw $e;
        }
    }

    public function deleteDocumentation(SurveyReportDocumentation $documentation): void
    {
        DB::transaction(function () use ($documentation) {
            $report = $documentation->report;
            app(FileStorageService::class)->delete($documentation->file_path);
            $documentation->delete();
            $this->markGeneratedFileOutdated($report);
            $report->save();
        });
    }

    /**
     * Timestamp template laporan efektif (folder → template form) yang lebih
     * baru dari file hasil generate — null bila file masih baru. Template
     * default tidak ikut dicek: perubahannya ditandai via generator_version.
     */
    public function staleReportTemplateAt(SurveyReport $report): ?Carbon
    {
        if ($report->file_status !== FileStatus::Completed || ! $report->file_processed_at) {
            return null;
        }

        $processedAt = $this->effectiveReportTemplateOwner($report->survey)?->report_template_processed_at;
        // Basis perbandingan = kapan snapshot template disematkan ke report,
        // bukan file_processed_at — regenerate biasa (tanpa Terapkan) tetap
        // menampilkan banner karena template baru belum diterapkan.
        $appliedAt = $report->report_template_applied_at ?? $report->file_processed_at;

        return $processedAt && $processedAt->gt($appliedAt) ? $processedAt : null;
    }

    /**
     * Owner template laporan efektif — prioritas sama dengan resolusi
     * DocxBuilder: folder custom > template form custom > null (default).
     */
    protected function effectiveReportTemplateOwner(?Survey $survey): SurveyFolder|SurveyTemplate|null
    {
        $folder = $survey?->folder;
        if ($folder?->hasReportTemplate()) {
            return $folder;
        }

        $template = $survey?->template;

        return $template?->hasReportTemplate() ? $template : null;
    }

    /**
     * Info template laporan yang akan dipakai generate untuk survey ini —
     * nama file + label sumber (untuk tampilan di form/editor).
     */
    public function effectiveReportTemplateInfo(Survey $survey): array
    {
        $owner = $this->effectiveReportTemplateOwner($survey);

        if ($owner instanceof SurveyFolder) {
            return ['name' => $owner->report_template_name ?? '-', 'source' => 'Folder: '.$owner->name];
        }

        if ($owner) {
            return ['name' => $owner->report_template_name ?? '-', 'source' => 'Template Form'];
        }

        return ['name' => 'Bawaan sistem', 'source' => 'Default'];
    }

    /**
     * Tandai file hasil generate basi (dipanggil juga dari SurveyService
     * saat snapshot struktur survey diterapkan ulang).
     */
    public function markGeneratedFileOutdated(SurveyReport $report): void
    {
        $report->file_status = null;
        $report->file_error = null;
        $report->file_processed_at = null;
        $report->generator_version = null;
    }

    public function activeFilePath(SurveyReport $report): ?string
    {
        return $report->edited_file_path ?: $report->file_path;
    }

    public function activeFileName(SurveyReport $report): ?string
    {
        return $report->edited_file_name ?: $report->file_name;
    }

    public function download(SurveyReport $report)
    {
        return app(FileStorageService::class)->download(
            $this->activeFilePath($report),
            $this->activeFileName($report)
        );
    }

    // ------------------------------------------------------------------
    // Grafik benchmark (umur kapal vs CAP rating)
    // ------------------------------------------------------------------

    /**
     * Render grafik benchmark dari data survey terkini lalu simpan sebagai
     * file permanen report — menggantikan file lama. Karena isi dokumen
     * berubah, DOCX hasil generate lama ditandai outdated.
     */
    public function generateBenchmarkChart(SurveyReport $report): SurveyReport
    {
        $png = app(SurveyReportDocxBuilder::class)->renderBenchmarkChartPng(
            $this->benchmarkData($report->survey)
        );

        if ($png === null) {
            throw new \RuntimeException('Grafik benchmark tidak dapat dibuat (ekstensi GD tidak tersedia).');
        }

        $storage = app(FileStorageService::class);
        $shipName = $report->survey?->shipSnapshotValue('name') ?? 'kapal';
        $stored = $storage->storeContent(
            $png,
            'survey-report-benchmark',
            [$shipName],
            'benchmark-'.Str::slug($shipName).'.png'
        );

        $oldPath = $report->benchmark_chart_path;
        $report->fill([
            'benchmark_chart_path' => $stored['path'],
            'benchmark_chart_name' => $stored['name'],
            'benchmark_chart_size' => $stored['size'],
            'benchmark_chart_generated_at' => now(),
        ]);
        $this->markGeneratedFileOutdated($report);
        $report->save();

        if ($oldPath && $oldPath !== $stored['path']) {
            $storage->delete($oldPath);
        }

        return $report;
    }

    /**
     * Ubah preferensi apakah grafik benchmark disertakan di dokumen Word.
     * Perubahan preferensi membuat DOCX hasil generate lama outdated.
     */
    public function setBenchmarkChartIncluded(SurveyReport $report, bool $included): void
    {
        if ($report->include_benchmark_chart === $included) {
            return;
        }

        $report->include_benchmark_chart = $included;
        $this->markGeneratedFileOutdated($report);
        $report->save();
    }

    /**
     * Response download untuk file grafik benchmark tersimpan.
     * Null bila grafik belum pernah digenerate / file hilang.
     */
    public function downloadBenchmarkChart(SurveyReport $report)
    {
        $storage = app(FileStorageService::class);

        if (! $storage->exists($report->benchmark_chart_path)) {
            return null;
        }

        return $storage->download(
            $report->benchmark_chart_path,
            $report->benchmark_chart_name ?: 'benchmark-chart.png'
        );
    }

    /**
     * Path lokal file grafik tersimpan — untuk pemakaian builder DOCX.
     * Disk remote (S3) disalin ke file temp; caller meng-unlink bila
     * is_temp true. Null bila belum ada file / file hilang.
     *
     * @return array{path: string, is_temp: bool}|null
     */
    public function benchmarkChartLocalPath(SurveyReport $report): ?array
    {
        $path = $report->benchmark_chart_path;
        if (! $path) {
            return null;
        }

        $disk = file_disk();
        if (! Storage::disk($disk)->exists($path)) {
            return null;
        }

        if (in_array($disk, ['local', 'public'], true)) {
            return ['path' => Storage::disk($disk)->path($path), 'is_temp' => false];
        }

        $tmp = tempnam(sys_get_temp_dir(), 'bench_chart_').'.png';
        file_put_contents($tmp, Storage::disk($disk)->get($path));

        return ['path' => $tmp, 'is_temp' => true];
    }

    public function generateReportNumber(): string
    {
        $year = now()->format('Y');
        $prefix = 'LAP-'.$year.'-';
        $last = SurveyReport::where('report_number', 'like', $prefix.'%')
            ->orderByRaw('CAST(SUBSTRING(report_number, '.(strlen($prefix) + 1).') AS INTEGER) DESC')
            ->first();
        $next = $last ? ((int) substr($last->report_number, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function capReference(): array
    {
        return [
            'introduction' => 'CAP adalah program penilaian kondisi kapal, baik lambung, permesinan maupun sistem operasinya dimana hasil penilaian dari kondisi kapal tersebut akan disajikan dalam bentuk peringkat (CAP rating). Pemberian rating didasarkan pada pemeriksaan sertifikat dan dokumen kapal, dan juga inspeksi fisik/visual konstruksi, permesinan, sistem kelistrikan, perlengkapan, dan alat keselamatan kapal. Inspeksi visual yang dilakukan bukan hanya melihat kondisi fisik dari peralatan namun juga kondisi support/dudukan. Item yang diperiksa (tergantung pada jenis unit) dengan bukti belum terpasang, kerusakan, deformasi, retakan, kebocoran, korosi, pitting, dan lainnya.',
            'standards' => ['BKI – CAP', 'ABS – CAP', 'BV – CAP', 'PM 62 (SPM)'],
            'categories' => [
                [
                    'code' => 'C',
                    'criteria' => [[
                        'name' => 'Kondisi Pelapisan/Cat pada Konstruksi, Plat, Perpipaan dan Peralatan deck lainnya',
                        'scores' => [
                            'Tidak terdapat lapisan pelindung',
                            'Lapisan pelindung tidak terawat',
                            'Lapisan pelindung terawat',
                            'Lapisan pelindung dalam kondisi baru',
                        ],
                    ]],
                ],
                [
                    'code' => 'V',
                    'criteria' => [
                        [
                            'name' => 'Kondisi Retak/Crack dan Deformasi pada Konstruksi, Perpipaan, Plat dan Peralatan deck lainnya',
                            'scores' => [
                                'Terdapat kerusakan peralatan,perpipaan, crack dan deformasi yang signifikan',
                                'Terdapat spot crack, deformasi serta kerusakan peralatan dan perpipaan',
                                'Terdapat area crack, deformasi dan kerusakan peralatan, perpipaan tingkat rendah',
                                'Tidak terdapat kerusakan peralatan, perpipaan ataupun crack dan deformasi pada spot area sesuai dengan kondisi baru',
                            ],
                        ],
                        [
                            'name' => 'Kondisi Ruang-ruangan Kapal',
                            'scores' => ['', '', '', ''],
                        ],
                        [
                            'name' => 'Kondisi Sistim Permesinan Kapal & Permesinan Geladak',
                            'scores' => [
                                'Terdapat kerusakan secara signifikan',
                                'Terdapat spot kerusakan pada item dan komponen',
                                'Terdapat kerusakan pada item dan komponen tingkat rendah',
                                'Tidak terdapat kerusakan item dan komponen serta dalam kondisi baru',
                            ],
                        ],
                        [
                            'name' => 'Kondisi Alat Navigasi dan Komunikasi',
                            'scores' => [
                                'Terdapat kerusakan fisik secara signifikan',
                                'Terdapat kerusakan fisik dan komponen peralatan',
                                'Tidak terdapat kerusakan fisik dan terawat',
                                'Kondisi fisik baik dan dalam kondisi baru',
                            ],
                        ],
                        [
                            'name' => 'Kondisi Life-Saving Appliances (LSA) & Fire-Fighting Appliances (FFA)',
                            'scores' => [
                                'Terdapat kerusakan secara signifikan',
                                'Terdapat spot kerusakan fisik dan komponen peralatan',
                                'Tidak terdapat kerusakan dan terawat',
                                'Kondisi fisik baik dan dalam kondisi baru',
                            ],
                        ],
                    ],
                ],
                [
                    'code' => 'F',
                    'criteria' => [
                        [
                            'name' => 'Sistim Permesinan Kapal dan Permesinan Geladak',
                            'scores' => [
                                'Terdapat kerusakan komponen secara signifikan dan tidak berfungsi',
                                'Terdapat spot kerusakan pada komponen permesinan',
                                'Terdapat penurunan peforma pada komponen permesinan dan berfungsi',
                                'Berfungsi dengan baik sesuai dengan kondisi baru',
                            ],
                        ],
                        [
                            'name' => 'Sistim Kumpa-Kumpa (Pompa)',
                            'scores' => [
                                'Terdapat kerusakan pada item dan komponen secara signifikan dan tidak berfungsi',
                                'Terdapat kerusakan pada item dan komponen',
                                'Berfungsi dan terdapat penurunan peforma',
                                'Berfungsi dengan baik sesuai dengan kondisi baru',
                            ],
                        ],
                        [
                            'name' => 'Alat Navigasi dan Komunikasi',
                            'scores' => [
                                'Tidak berfungsi dan terdapat kerusakan secara signifikan',
                                'Tidak berfungsi secara optimal dan terdapat kerusakan komponen peralatan',
                                'Berfungsi secara optimal dan terdapat penurunan peforma',
                                'Berfungsi dengan baik sesuai dengan kondisi baru',
                            ],
                        ],
                    ],
                ],
                [
                    'code' => 'M',
                    'criteria' => [
                        [
                            'name' => 'Dokumen Kapal',
                            'scores' => [
                                'Sertifikat telah melewati masa berlaku',
                                'Masa berlaku sertifikat sisa 1 bulan mendekati tanggal masa berlaku',
                                'Masa berlaku sertifikat sisa 3 bulan mendekati tanggal masa berlaku',
                                'Masa berlaku sertifikat masih aktif',
                            ],
                            // Baris kedua "Dokumen Kapal" di master (vMerge):
                            // score 1 teks sendiri, score 2-4 digabung satu sel (colspan 3).
                            'extra_rows' => [
                                [
                                    'Semua sertifikat fisik dan dokumen dalam bentuk hard copy / soft copy tidak ada.',
                                    ['text' => 'Semua sertifikat fisik dan dokumen dalam hard / soft copy wajib ada di atas kapal', 'colspan' => 3],
                                ],
                            ],
                        ],
                        [
                            'name' => 'Life-Saving Appliances (LSA) & Fire-Fighting Appliances (FFA)',
                            'scores' => [
                                'Memiliki masa berlaku sudah expired',
                                'Memiliki masa berlaku mendekati 1 bulan dari tanggal expired',
                                'Memiliki masa berlaku mendekati 3 bulan dari tanggal expired',
                                'Memiliki masa berlaku lebih dari 3 bulan dari tanggal expired',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    // -----------------------------------------------------------------
    //  Data aggregation untuk builder DOCX
    // -----------------------------------------------------------------

    /**
     * Kumpulkan seluruh data yang dibutuhkan WordReportBuilder.
     * Semua query eager-loaded di sini (tanpa query di loop builder).
     */
    public function buildReportData(SurveyReport $report): array
    {
        $survey = $report->survey()->with(['ship.certificates', 'template'])->firstOrFail();
        $categories = $this->surveyService->hydrateStructure($survey->structure);

        $responses = SurveyResponse::where('survey_id', $survey->id)
            ->get()
            ->keyBy('survey_item_id');

        $groupNotes = SurveyGroupNote::where('survey_id', $survey->id)
            ->orderBy('order_num')
            ->get()
            ->groupBy('survey_item_group_id');

        $sections = $report->sections->keyBy('key');

        // Report yang di-seed dengan format narasi lama dinormalisasi ke
        // format master — hanya di memori (konten hasil edit user tidak tersentuh).
        $execSection = $sections->get('executive_summary');
        if ($execSection && trim((string) $execSection->content) === $this->executiveSummaryLegacyDefault($survey)) {
            $execSection->content = $this->executiveSummaryDefault($survey);
        }

        $documentations = $report->documentations()
            ->where('file_status', FileStatus::Completed)
            ->get()
            ->keyBy('survey_category_id');

        // Overall CAP: pakai kolom tersimpan (di-recalc saat saveResponses),
        // fallback hitung ulang dari responses bila kosong.
        $overall = $survey->overall_cap_score !== null
            ? (float) $survey->overall_cap_score
            : $this->surveyService->overallAvg($categories, $responses);

        // Laporan membaca snapshot data kapal yang tersimpan di survey —
        // perubahan master kapal setelah survey tidak mengubah laporan lama.
        // Survey lama tanpa snapshot jatuh kembali ke relasi ship.
        $ship = app(ShipService::class)->hydrateFromSnapshot(
            $survey->ship_snapshot ?? [],
            $survey->ship
        );

        return [
            'report' => $report,
            'survey' => $survey,
            'ship' => $ship,
            'categories' => $categories,
            'responses' => $responses,
            'groupNotes' => $groupNotes,
            'sections' => $sections,
            'documentations' => $documentations,
            'overallCap' => $overall,
            'benchmark' => $this->benchmarkData($survey),
        ];
    }

    /**
     * Titik-titik grafik benchmark: umur kapal vs overall CAP rating
     * dari seluruh survey completed (populasi) + posisi survey ini.
     *
     * @return array{points: array<array{x: float, y: float}>, current: ?array{x: float, y: float}}
     */
    public function benchmarkData(Survey $survey): array
    {
        $points = Survey::completed()
            ->whereNotNull('overall_cap_score')
            ->where('id', '!=', $survey->id)
            ->with('ship:id,year_built')
            ->get()
            ->map(function ($s) {
                $yearBuilt = $s->shipSnapshotValue('year_built');
                if (! $yearBuilt || ! $s->survey_date) {
                    return null;
                }

                return [
                    'x' => (float) ($s->survey_date->format('Y') - $yearBuilt),
                    'y' => (float) $s->overall_cap_score,
                ];
            })
            ->filter()
            ->values()
            ->all();

        $current = null;
        if ($survey->overall_cap_score !== null && $survey->shipSnapshotValue('year_built') && $survey->survey_date) {
            $current = [
                'x' => (float) ($survey->survey_date->format('Y') - $survey->shipSnapshotValue('year_built')),
                'y' => (float) $survey->overall_cap_score,
            ];
        }

        return ['points' => $points, 'current' => $current];
    }

    /**
     * Narasi executive summary sesuai template Word master ASDP.
     */
    protected function executiveSummaryDefault(Survey $survey): string
    {
        $shipName = $survey->shipSnapshotValue('name') ?? 'kapal';
        $dateStr = $survey->survey_date?->translatedFormat('d F Y') ?? '-';
        $location = $survey->location;

        return implode("\n", [
            "Pemeriksaan dan penilaian pada kapal {$shipName} dilaksanakan pada tanggal {$dateStr}".($location ? " di {$location}" : '').' dengan kondisi kapal operasional. Survei kondisi ini dilaksanakan untuk mengevaluasi aspek legalitas, konstruksi, sistem permesinan, navigasi dan komunikasi, serta sistem keselamatan kapal. Hasil survei disusun dalam satu laporan yang akan dijadikan sebagai bahan pertimbangan teknis bagi PT ASDP Indonesia Ferry.',
            'Penilaian kondisi kapal dilakukan menggunakan metodologi Condition Assessment Program (CAP) dengan parameter mengacu pada standar CAP milik BKI (Biro Klasifikasi Indonesia). Hasil penilaian disajikan dalam bentuk peringkat kondisi (CAP rating) dengan skala 1 hingga 4, di mana nilai 1 menunjukkan kondisi terendah dan nilai 4 menunjukkan kondisi tertinggi. Cakupan pemeriksaan dalam survei ini meliputi tujuh kelompok besar, yaitu:',
        ]);
    }

    /**
     * Format narasi lama — dipakai hanya untuk mendeteksi section yang masih
     * berisi default lama agar dinormalisasi saat generate DOCX.
     */
    protected function executiveSummaryLegacyDefault(Survey $survey): string
    {
        $shipName = $survey->shipSnapshotValue('name') ?? 'kapal';
        $dateStr = $survey->survey_date?->translatedFormat('d F Y');
        $location = $survey->location;

        return implode("\n", array_filter([
            "Pemeriksaan dan penilaian pada kapal {$shipName} dilaksanakan pada tanggal {$dateStr}".($location ? " di {$location}" : '').'. Survei kondisi ini dilaksanakan untuk mengevaluasi aspek legalitas, konstruksi, sistem permesinan, navigasi dan komunikasi, serta sistem keselamatan kapal. Hasil survei disusun dalam satu laporan yang akan dijadikan sebagai bahan pertimbangan teknis.',
            'Penilaian kondisi kapal dilakukan menggunakan metodologi Condition Assessment Program (CAP) dengan parameter mengacu pada standar CAP milik BKI (Biro Klasifikasi Indonesia). Hasil penilaian disajikan dalam bentuk peringkat kondisi (CAP rating) dengan skala 1 hingga 4, di mana nilai 1 menunjukkan kondisi terendah dan nilai 4 menunjukkan kondisi tertinggi.',
        ]));
    }

    /**
     * Daftar standar CAP BAB I — satu item per baris dengan nomor,
     * sesuai tampilan list bernomor di template Word master.
     */
    protected function capStandardsDefault(): string
    {
        return collect($this->capReference()['standards'])
            ->map(fn ($standard, $i) => ($i + 1).'. '.$standard)
            ->implode("\n");
    }

    /**
     * Narasi pembuka BAB I — verbatim dari 3 paragraf master Word
     * (referensi kontrak, tujuan survey, pengantar CAP). Satu baris =
     * satu paragraf pada dokumen hasil generate.
     */
    protected function bab1IntroDefault(): string
    {
        return implode("\n", [
            'Sesuai dengan Surat Perjanjian Nomor. Sperj.338/UM.301/ASDP-2025 tanggal 30 April 2025; dan Surat Penunjukan Pelaksana Pekerjaan Nomor.1051/SP3/PBJ/III/ASDP-2025 tanggal 11 Maret 2025 kepada PT. Biro Klasifikasi Indonesia (Persero) – SBU Marine Services Jakarta tentang Pekerjaan Jasa Konsultansi Assessment Kondisi Teknis Kapal PT. ASDP Indonesia Ferry (Persero).',
            'Tujuan dari dilaksanakan survey kondisi ini adalah melakukan kegiatan Survey kondisi mencakup aspek legalitas kapal, konstruksi kapal, sistim kapal, navigasi komunikasi kapal dan sistim keselamatan kapal. Hasil dari survey akan dijadikan menjadi satu laporan yang akan dijadikan sebagai pertimbangan teknis bagi pihak PT ASDP Indonesia Ferry.',
            $this->capReference()['introduction'],
        ]);
    }

    /**
     * Kalimat pembuka tabel Overall CAP Rating Breakdown — token
     * {nama_kapal}/{overall_cap}/{cap_kategori}/{cap_deskripsi}/
     * {cap_kesimpulan} di-resolve oleh DOCX builder saat generate.
     */
    protected function capBreakdownIntroDefault(): string
    {
        return 'Tabel berikut menyajikan rincian Overall CAP Rating hasil survei kondisi kapal {nama_kapal}, '
            .'yang diperoleh dari rata-rata penilaian pada komponen pemeriksaan utama.{cap_kesimpulan}';
    }

    /**
     * Narasi pembuka grafik benchmark (verbatim master, token dinamis).
     */
    protected function benchmarkIntroDefault(): string
    {
        return 'Sebagai bahan pembanding, dilakukan analisis benchmarking terhadap database kapal {tipe_kapal} '
            .'yang telah diinspeksi oleh PT. Biro Klasifikasi Indonesia sepanjang tahun 2025, dengan memetakan '
            .'hubungan antara umur kapal dan overall CAP rating. Grafik berikut menunjukkan posisi {nama_kapal} '
            .'(titik merah) dibandingkan dengan sebaran data kapal-kapal sejenis (titik biru), sebagai acuan '
            .'untuk menilai kewajaran kondisi kapal relatif terhadap populasi kapal dengan rentang umur yang sama.';
    }

    /**
     * Narasi penutup di bawah grafik benchmark (verbatim master).
     */
    protected function benchmarkClosingDefault(): string
    {
        return 'Grafik diatas menunjukan posisi {nama_kapal} terhadap data kapal pembanding yang telah '
            .'diinspeksi oleh PT. Biro Klasifikasi Indonesia pada tahun 2025, dengan membandingan '
            .'overall rating CAP dengan umur kapal.';
    }

    /**
     * Narasi pembuka tabel ringkasan temuan (verbatim master).
     */
    protected function temuanIntroDefault(): string
    {
        return 'Tabel berikut menyajikan ringkasan hasil temuan inspeksi visual pada masing-masing item '
            .'pemeriksaan sesuai kategori CAP beserta dokumentasi foto sebagai terhadap temuan utama. '
            .'Uraian keterangan pada setiap item menggambarkan kondisi umum yang ditemukan di lapangan '
            .'dan indikasi kerusakan.';
    }

    /**
     * Section ber-key tetap beserta konten defaultnya — dipakai saat
     * seed report baru maupun backfill report lama di getOrCreate().
     */
    protected function fixedSectionDefaults(Survey $survey): array
    {
        return [
            'executive_summary' => $this->executiveSummaryDefault($survey),
            'bab1_intro' => $this->bab1IntroDefault(),
            'cap_standards' => $this->capStandardsDefault(),
            'memoranda' => 'N/A',
            'cap_breakdown_intro' => $this->capBreakdownIntroDefault(),
            'benchmark_intro' => $this->benchmarkIntroDefault(),
            'benchmark_closing' => $this->benchmarkClosingDefault(),
            'temuan_intro' => $this->temuanIntroDefault(),
        ];
    }

    /**
     * Konten default per section saat report pertama dibuat.
     * finding_{catId} diisi gabungan group notes kategori tsb sebagai draf awal.
     */
    protected function seedDefaultSections(SurveyReport $report, Survey $survey): void
    {
        $categories = $this->surveyService->hydrateStructure($survey->structure);
        $groupNotes = SurveyGroupNote::where('survey_id', $survey->id)
            ->orderBy('order_num')
            ->get()
            ->groupBy('survey_item_group_id');

        $defaults = $this->fixedSectionDefaults($survey);

        $order = 0;
        foreach ($defaults as $key => $content) {
            $report->sections()->create(['key' => $key, 'content' => $content, 'order_num' => $order++]);
        }

        foreach ($categories as $cat) {
            // Draf keterangan temuan = gabungan catatan item group pada kategori
            $findingLines = $cat->subCategories
                ->flatMap(fn ($sc) => $sc->itemGroups)
                ->flatMap(fn ($ig) => $groupNotes->get($ig->id)?->pluck('note') ?? collect())
                ->filter()
                ->values();

            $report->sections()->create([
                'key' => 'finding_'.$cat->id,
                'content' => $findingLines->isNotEmpty()
                    ? $findingLines->map(fn ($n) => '- '.$n)->implode("\n")
                    : null,
                'order_num' => $order++,
            ]);

            $report->sections()->create([
                'key' => 'saran_'.$cat->id,
                'content' => null,
                'order_num' => $order++,
            ]);
        }
    }
}
