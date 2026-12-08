<?php

namespace App\Exports;

use App\Models\Survey;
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
        protected ?int $shipId = null,
        protected array $selectedIds = [],
        protected int|false|null $folderId = null,
    ) {}

    public function sheets(): array
    {
        $service = app(SurveyService::class);
        $query = Survey::with(['ship:id,name,ship_type', 'template:id,name']);
        $service->applyFilters($query, $this->search, $this->statusFilter, $this->shipId);

        if ($this->folderId === false) {
            $query->whereNull('survey_folder_id');
        } elseif (is_int($this->folderId)) {
            $query->where('survey_folder_id', $this->folderId);
        }
        if ($this->selectedIds !== []) {
            $query->whereIn('id', $this->selectedIds);
        }

        $groups = $service->capSummaryGroups($query->get());

        if ($groups === []) {
            return [self::makeSheet('CAP', [], [])];
        }

        $sheets = [];
        foreach ($groups as $templateName => $group) {
            $sheets[] = self::makeSheet(self::sheetTitle($templateName, array_keys($sheets)), $group['columns'], $group['rows']);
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

    protected static function makeSheet(string $title, array $columns, array $rows): object
    {
        $meta = ['No', 'Nama Kapal', 'Tipe Kapal', 'Tanggal Survey', 'Status'];
        $columnCount = count($meta) + array_sum(array_map(fn ($c) => count($c['subs']), $columns));

        // Baris 1: judul; baris 2: header meta + label kategori; baris 3: sub-kolom.
        $head1 = array_merge(['CAP Item Pemeriksaan'], array_fill(0, max(0, $columnCount - 1), ''));
        $head2 = $meta;
        $head3 = array_fill(0, count($meta), '');
        foreach ($columns as $cat) {
            $head2 = array_merge($head2, [$cat['label']], array_fill(0, count($cat['subs']) - 1, ''));
            $head3 = array_merge($head3, $cat['subs']);
        }

        $body = [];
        foreach ($rows as $i => $row) {
            $body[] = array_merge(
                [$i + 1, $row['ship_name'], $row['ship_type'], $row['survey_date'], $row['status']],
                array_map(fn ($v) => $v === null ? '-' : round((float) $v, 2), $row['values'])
            );
        }

        $merges = [];
        $merges[] = 'A1:'.Coordinate::stringFromColumnIndex(max(1, $columnCount)).'1';
        foreach (array_keys($meta) as $mi) {
            $col = Coordinate::stringFromColumnIndex($mi + 1);
            $merges[] = $col.'2:'.$col.'3';
        }
        $colIndex = count($meta) + 1;
        foreach ($columns as $cat) {
            $end = $colIndex + count($cat['subs']) - 1;
            $merges[] = Coordinate::stringFromColumnIndex($colIndex).'2:'.Coordinate::stringFromColumnIndex($end).'2';
            $colIndex = $end + 1;
        }

        $rowCount = 3 + count($body);

        return new class($title, array_merge([$head1, $head2, $head3], $body), $merges, $columnCount, $rowCount) implements FromArray, ShouldAutoSize, WithEvents, WithTitle
        {
            public function __construct(
                protected string $title,
                protected array $rows,
                protected array $merges,
                protected int $columnCount,
                protected int $rowCount,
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

                        $sheet->getStyle('A1')->getFont()->setSize(12);
                    },
                ];
            }
        };
    }
}
