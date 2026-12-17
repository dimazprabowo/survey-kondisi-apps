<?php

namespace App\Exports;

use App\Models\Survey;
use App\Services\ShipService;
use App\Services\SurveyService;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Executive summary CAP per tipe kapal/template form: satu sheet per
 * template berisi survey terbaru tiap kapal dengan rata-rata skor per
 * sub-kategori dan total per kategori. Mengikuti filter + scope folder
 * halaman, pola argumen sama dengan SurveysExport.
 */
class SurveysCapSummaryExport implements Export, WithMultipleSheets
{
    use Exportable;

    public function __construct(
        protected ?string $search = null,
        protected ?string $statusFilter = null,
        protected ?int $templateId = null,
        protected ?int $shipId = null,
        protected array $selectedIds = [],
        protected int|false|null $folderId = null,
    ) {}

    public function sheets(): array
    {
        $service = app(SurveyService::class);
        $query = Survey::with(['ship', 'template:id,name']);
        $service->applyFilters($query, $this->search, $this->statusFilter, $this->templateId, $this->shipId);

        if ($this->folderId === false) {
            $query->whereNull('survey_folder_id');
        } elseif (is_int($this->folderId)) {
            $query->where('survey_folder_id', $this->folderId);
        }
        if ($this->selectedIds !== []) {
            $query->whereIn('id', $this->selectedIds);
        }

        $groups = $service->capSummaryGroups($query->get());

        // Kolom Data Kapal dari snapshot — nama & jenis kapal diskip karena
        // sudah ada di kolom meta.
        $shipFields = array_diff_key(ShipService::fieldLabels(), array_flip(['name', 'ship_type']));

        if ($groups === []) {
            return [self::makeSheet('CAP', $shipFields, [], [])];
        }

        $sheets = [];
        foreach ($groups as $templateName => $group) {
            $sheets[] = self::makeSheet(self::sheetTitle($templateName, array_keys($sheets)), $shipFields, $group['columns'], $group['rows']);
        }

        return $sheets;
    }

    /**
     * Title sheet "CAP {nama template}" — max 31 char (limit Excel), unik.
     */
    protected static function sheetTitle(string $templateName, array $used): string
    {
        $title = 'CAP '.Str::upper($templateName);
        $title = Str::limit($title, 31, '');

        if (in_array($title, $used, true)) {
            $title = Str::limit($title.' '.(count($used) + 1), 31, '');
        }

        return $title;
    }

    protected static function makeSheet(string $title, array $shipFields, array $columns, array $rows): object
    {
        $meta = ['No', 'Nama Kapal', 'Tipe Kapal', 'Tanggal Survey', 'Status'];
        $shipCount = count($shipFields);
        $columnCount = count($meta) + $shipCount + array_sum(array_map(fn ($c) => count($c['subs']), $columns));

        // Baris 1: meta (merge 1:3) + "Data Kapal" (merge 1:2) + judul
        // "CAP Item Pemeriksaan" hanya di atas kolom kategori.
        // Baris 2: label kategori; baris 3: field kapal + sub-kategori.
        $head1 = array_merge(
            $meta,
            ['Data Kapal'], array_fill(0, $shipCount - 1, ''),
            ['CAP Item Pemeriksaan'], array_fill(0, max(0, $columnCount - count($meta) - $shipCount - 1), '')
        );
        $head2 = array_fill(0, count($meta) + $shipCount, '');
        $head3 = array_merge(array_fill(0, count($meta), ''), array_values($shipFields));
        foreach ($columns as $cat) {
            $head2 = array_merge($head2, [$cat['label']], array_fill(0, count($cat['subs']) - 1, ''));
            $head3 = array_merge($head3, $cat['subs']);
        }

        $body = [];
        foreach ($rows as $i => $row) {
            $body[] = array_merge(
                [$i + 1, $row['ship_name'], $row['ship_type'], $row['survey_date'], $row['status']],
                array_map(fn ($f) => ($row['ship_attrs'][$f] ?? null) ?: '-', array_keys($shipFields)),
                array_map(fn ($v) => $v === null ? '-' : round((float) $v, 2), $row['values'])
            );
        }

        $merges = [];
        foreach (array_keys($meta) as $mi) {
            $col = Coordinate::stringFromColumnIndex($mi + 1);
            $merges[] = $col.'1:'.$col.'3';
        }
        if ($shipCount > 0) {
            $merges[] = Coordinate::stringFromColumnIndex(count($meta) + 1).'1:'.Coordinate::stringFromColumnIndex(count($meta) + $shipCount).'2';
        }
        $scoreStart = count($meta) + $shipCount + 1;
        if ($columnCount >= $scoreStart) {
            $merges[] = Coordinate::stringFromColumnIndex($scoreStart).'1:'.Coordinate::stringFromColumnIndex($columnCount).'1';
        }
        $colIndex = $scoreStart;
        foreach ($columns as $cat) {
            $end = $colIndex + count($cat['subs']) - 1;
            $merges[] = Coordinate::stringFromColumnIndex($colIndex).'2:'.Coordinate::stringFromColumnIndex($end).'2';
            $colIndex = $end + 1;
        }

        $rowCount = 3 + count($body);
        $shipHeaderRange = $shipCount > 0
            ? Coordinate::stringFromColumnIndex(count($meta) + 1).'1:'.Coordinate::stringFromColumnIndex(count($meta) + $shipCount).'3'
            : null;

        return new class($title, array_merge([$head1, $head2, $head3], $body), $merges, $columnCount, $rowCount, $shipHeaderRange) implements FromArray, ShouldAutoSize, WithEvents, WithTitle
        {
            public function __construct(
                protected string $title,
                protected array $rows,
                protected array $merges,
                protected int $columnCount,
                protected int $rowCount,
                protected ?string $shipHeaderRange,
            ) {}

            public function title(): string
            {
                return $this->title;
            }

            public function array(): array
            {
                return $this->rows;
            }

            public function registerEvents(): array
            {
                return [
                    AfterSheet::class => function (AfterSheet $e) {
                        $sheet = $e->sheet->getDelegate();
                        $lastCol = Coordinate::stringFromColumnIndex(max(1, $this->columnCount));

                        foreach ($this->merges as $merge) {
                            $sheet->mergeCells($merge);
                        }

                        $sheet->getStyle("A1:{$lastCol}{$this->rowCount}")
                            ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

                        $sheet->getStyle("A1:{$lastCol}3")->applyFromArray([
                            'font' => ['bold' => true],
                            'alignment' => [
                                'horizontal' => Alignment::HORIZONTAL_CENTER,
                                'vertical' => Alignment::VERTICAL_CENTER,
                                'wrapText' => true,
                            ],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFD9E1F2']],
                        ]);

                        // Blok header Data Kapal dibedakan warnanya (hijau lembut).
                        if ($this->shipHeaderRange) {
                            $sheet->getStyle($this->shipHeaderRange)->getFill()
                                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setArgb('FFE2EFDA');
                        }

                        $sheet->getStyle('A1')->getFont()->setSize(12);
                    },
                ];
            }
        };
    }
}
