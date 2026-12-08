<?php

namespace App\Services;

use App\Enums\CapRating;
use App\Enums\SurveyStatus;
use App\Models\Company;
use App\Models\Survey;
use App\Models\SurveyFolder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

class DashboardService
{
    private function datePartExpression(string $part): string
    {
        [$unit, $format] = match ($part) {
            'year' => ['YEAR', '%Y'],
            'month' => ['MONTH', '%m'],
        };

        return match (Survey::query()->getConnection()->getDriverName()) {
            'sqlite' => "CAST(strftime('{$format}', survey_date) AS INTEGER)",
            'sqlsrv' => "DATEPART({$unit}, survey_date)",
            default => "EXTRACT({$unit} FROM survey_date)",
        };
    }

    public function administrationCounts(): array
    {
        Gate::authorize('viewStats');
        $counts = [];
        foreach (['users_view' => [User::class, 'totalUsers'], 'companies_view' => [Company::class, 'totalCompanies'], 'roles_view' => [Role::class, 'totalRoles']] as $permission => [$model, $key]) {
            if (Gate::allows($permission)) {
                $counts[$key] = $model::count();
            }
        }

        return $counts;
    }

    public function surveyYears(): array
    {
        Gate::authorize('viewStats');
        Gate::authorize('viewAny', Survey::class);

        return Survey::query()->selectRaw($this->datePartExpression('year').' as year')
            ->distinct()->toBase()->pluck('year')->push((string) now()->year)
            ->filter()->unique()->sortDesc()->values()
            ->map(fn ($year) => ['value' => (string) $year, 'label' => (string) $year])->all();
    }

    public function surveyAnalytics(int $year): array
    {
        Gate::authorize('viewStats');
        Gate::authorize('viewAny', Survey::class);

        $query = Survey::query()->where('survey_date', '>=', sprintf('%04d-01-01', $year))
            ->where('survey_date', '<', sprintf('%04d-01-01', $year + 1));
        $monthExpression = $this->datePartExpression('month');
        $groups = (clone $query)->selectRaw($monthExpression.' as month, status, COUNT(*) as total')
            ->groupByRaw($monthExpression.', status')->toBase()->get();
        $total = (int) $groups->sum('total');
        $statusCounts = $groups->groupBy('status')->map(fn ($rows) => (int) $rows->sum('total'));
        $completed = $statusCounts->get(SurveyStatus::Completed->value, 0);
        $months = [];
        foreach (['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'] as $index => $label) {
            $count = (int) $groups->where('month', $index + 1)->sum('total');
            $months[] = ['label' => $label, 'count' => $count];
        }
        $axisMax = max(4, (int) (ceil(max(array_column($months, 'count')) / 4) * 4));
        foreach ($months as $index => &$month) {
            $month['x'] = 52 + $index * 56;
            $month['height'] = round($month['count'] / $axisMax * 192, 2);
            $month['y'] = 220 - $month['height'];
        }
        unset($month);

        $statuses = array_map(fn (SurveyStatus $status) => [
            'label' => $status->label(),
            'class' => $status->badgeClass(),
            'hex' => $status->hex(),
            'count' => $count = $statusCounts->get($status->value, 0),
            'percentage' => $total ? round($count / $total * 100, 1) : 0,
        ], SurveyStatus::cases());

        $scoreGroups = (clone $query)->where('status', SurveyStatus::Completed)
            ->whereNotNull('overall_cap_score')->selectRaw('overall_cap_score, COUNT(*) as total')
            ->groupBy('overall_cap_score')->toBase()->get();
        $rated = (int) $scoreGroups->sum('total');
        $ratingCounts = array_fill_keys(array_column(CapRating::cases(), 'value'), 0);
        $scoreSum = 0;
        foreach ($scoreGroups as $group) {
            $score = (float) $group->overall_cap_score;
            $ratingCounts[CapRating::fromScore($score)->value] += (int) $group->total;
            $scoreSum += $score * (int) $group->total;
        }
        $ratings = array_map(fn (CapRating $rating) => [
            'label' => $rating->label(),
            'description' => $rating->description(),
            'class' => $rating->badgeClass(),
            'hex' => $rating->hex(),
            'count' => $count = $ratingCounts[$rating->value],
            'percentage' => $rated ? round($count / $rated * 100, 1) : 0,
        ], CapRating::cases());

        return [
            'total' => $total,
            'completed' => $completed,
            'completionRate' => $total ? round($completed / $total * 100, 1) : 0,
            'rated' => $rated,
            'unrated' => $completed - $rated,
            'averageScore' => $rated ? round($scoreSum / $rated, 2) : null,
            'months' => $months,
            'axisMax' => $axisMax,
            'statuses' => $statuses,
            'ratings' => $ratings,
        ];
    }

    /**
     * Daftar folder untuk panel "Kinerja per Folder": SEMUA folder,
     * maksimal 10 dengan aktivitas survey terbaru di dalamnya (MAX
     * survey_date). Panel ini TIDAK mengikuti filter tahun — semua
     * metrik all-time: total, rincian per status (dibangun dari
     * SurveyStatus::cases()), rata-rata skor CAP survey selesai, dan
     * tanggal aktivitas terakhir. Survey tanpa folder digabung
     * sebagai "Tanpa Folder".
     */
    public function folderAnalytics(): array
    {
        Gate::authorize('viewStats');
        Gate::authorize('viewAny', Survey::class);

        $statusCases = SurveyStatus::cases();
        $completed = SurveyStatus::Completed->value;
        $byFolder = fn ($row) => (string) ($row->survey_folder_id ?? '');

        // Agregat all-time per folder: total + hitungan tiap status + avg CAP.
        $statusSums = collect($statusCases)
            ->map(fn ($s) => "SUM(CASE WHEN status = '{$s->value}' THEN 1 ELSE 0 END) as status_{$s->value}")
            ->implode(', ');

        $rows = Survey::query()
            ->selectRaw(
                "survey_folder_id, COUNT(*) as total, MAX(survey_date) as latest_at, {$statusSums}, "
                ."AVG(CASE WHEN status = '{$completed}' AND overall_cap_score IS NOT NULL THEN overall_cap_score END) as avg_score"
            )
            ->groupBy('survey_folder_id')
            ->toBase()
            ->get()
            ->keyBy($byFolder);

        $entries = SurveyFolder::query()->get()
            ->map(fn ($folder) => [
                'name' => $folder->name,
                'url' => route('surveys.index', ['folder' => $folder->getRouteKey()]),
                'stats' => $rows->get((string) $folder->id),
            ]);

        if ($rows->has('')) {
            $entries->push([
                'name' => 'Tanpa Folder',
                'url' => route('surveys.index'),
                'stats' => $rows->get(''),
            ]);
        }

        return $entries
            ->sortByDesc(fn ($entry) => $entry['stats']?->latest_at ?? '')
            ->take(10)
            ->values()
            ->map(function ($entry) use ($statusCases, $completed) {
                $stats = $entry['stats'];
                $total = (int) ($stats?->total ?? 0);
                $done = (int) ($stats?->{"status_{$completed}"} ?? 0);
                $avg = $stats?->avg_score !== null ? round((float) $stats->avg_score, 2) : null;
                $rating = CapRating::fromScore($avg);

                return [
                    'name' => $entry['name'],
                    'url' => $entry['url'],
                    'total' => $total,
                    'completed' => $done,
                    'completionRate' => $total ? round($done / $total * 100, 1) : 0,
                    'statuses' => collect($statusCases)
                        ->map(fn ($s) => [
                            'label' => $s->label(),
                            'class' => $s->badgeClass(),
                            'count' => $stats ? (int) ($stats->{"status_{$s->value}"} ?? 0) : 0,
                        ])
                        ->filter(fn ($s) => $s['count'] > 0)
                        ->values()
                        ->all(),
                    'avgScore' => $avg,
                    'ratingLabel' => $rating?->label(),
                    'ratingClass' => $rating?->badgeClass(),
                    'latestAt' => $stats?->latest_at
                        ? Carbon::parse($stats->latest_at)->format('d M Y')
                        : null,
                ];
            })
            ->all();
    }

    /**
     * Survey terbaru lintas waktu untuk panel aktivitas — bukan tahun
     * terpilih agar selalu menampilkan kegiatan paling akhir.
     */
    public function recentSurveys(int $limit = 6): array
    {
        Gate::authorize('viewStats');
        Gate::authorize('viewAny', Survey::class);

        return Survey::with(['ship:id,name', 'folder:id,name'])
            ->orderByDesc('survey_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(function ($survey) {
                $rating = CapRating::fromScore($survey->overall_cap_score !== null ? (float) $survey->overall_cap_score : null);

                return [
                    'ship' => $survey->ship?->name ?? '-',
                    'folder' => $survey->folder?->name ?? 'Tanpa Folder',
                    'date' => $survey->survey_date?->format('d M Y') ?? '-',
                    'statusLabel' => $survey->status->label(),
                    'statusClass' => $survey->status->badgeClass(),
                    'score' => $survey->overall_cap_score !== null ? (float) $survey->overall_cap_score : null,
                    'ratingLabel' => $rating?->label(),
                    'ratingClass' => $rating?->badgeClass(),
                    'url' => route('surveys.show', $survey->getRouteKey()),
                ];
            })
            ->all();
    }
}
