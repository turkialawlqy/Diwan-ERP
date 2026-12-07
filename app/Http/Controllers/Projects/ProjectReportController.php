<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Projects\ProjectReports;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/** «تقارير المقاولات»: reports across the projects; their Excel / PDF come from the report catalog (projects-*). */
class ProjectReportController extends Controller
{
    public function index(Request $request, ProjectReports $reports)
    {
        [$type, $from, $to, $filters] = self::params($request);
        [$title, $hint, $period, $columns] = ProjectReports::TYPES[$type];

        return Inertia::render('Projects/Reports/Index', [
            'type' => $type,
            'types' => array_map(fn ($t) => ['title' => $t[0], 'hint' => $t[1], 'period' => $t[2]], ProjectReports::TYPES),
            'columns' => array_map(fn ($c) => ['label' => $c[0], 'kind' => $c[1]], $columns),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'project_id' => $filters['project_id'], 'status' => $filters['status']],
            'report' => $reports->run($type, $from, $to, $filters),
            'projects' => Project::orderBy('code')->limit(2000)->get(['id', 'code', 'name']),
            'statuses' => ProjectReports::STATUSES,
        ]);
    }

    /** @return array{0: string, 1: Carbon, 2: Carbon, 3: array{project_id: int|null, status: string|null}} */
    public static function params(Request $request, ?string $type = null): array
    {
        $v = $request->validate([
            'type' => 'nullable|in:'.implode(',', array_keys(ProjectReports::TYPES)),
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'project_id' => 'nullable|tenant_exists:projects,id',
            'status' => 'nullable|in:'.implode(',', array_keys(ProjectReports::STATUSES)),
        ]);
        $from = Carbon::parse($v['from'] ?? now()->startOfYear()->toDateString())->startOfDay();
        $to = Carbon::parse($v['to'] ?? now()->toDateString())->startOfDay();

        return [$type ?? ($v['type'] ?? 'portfolio'), $from, $to, ['project_id' => isset($v['project_id']) ? (int) $v['project_id'] : null, 'status' => $v['status'] ?? null]];
    }
}
