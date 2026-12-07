<?php

namespace App\Services\Manufacturing;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderOperation;
use App\Models\WorkCenter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Load of every work centre against its capacity, week by week. */
class CapacityPlanner
{
    public const WORKING_DAYS = 5;

    /** @return array<int, array{id:int, code:string, name:string, weekly_capacity:float, weeks: array<int, array{start:string, load:float, pct:float}>}> */
    public function load(int $weeks = 8, ?Carbon $from = null): array
    {
        $from = ($from ?? Carbon::today())->copy()->startOfWeek(Carbon::SATURDAY);
        $to = $from->copy()->addWeeks($weeks);

        // Summed by the database per work centre and day; a plant's open operations are never loaded one by one.
        $load = [];
        $open = fn () => ProductionOrderOperation::query()
            ->whereIn('production_order_id', ProductionOrder::whereIn('status', ['released', 'in_progress'])->select('id'))
            ->where('status', '!=', 'done');
        // Operations the finite schedule laid out count on the days they are really worked.
        $scheduled = DB::table('production_schedule_slots as s')->whereIn('s.production_order_operation_id', $open()->select('id'))
            ->where('s.date', '>=', $from->toDateString())->where('s.date', '<', $to->toDateString())
            ->groupBy('s.work_center_id', 's.date')->selectRaw('s.work_center_id, s.date as planned_date, SUM(s.minutes) as minutes')->get();
        // The others (never scheduled) count whole on their planned day, as before.
        $days = $open()->whereNotNull('planned_date')
            ->whereNotIn('id', DB::table('production_schedule_slots')->select('production_order_operation_id'))
            ->where('planned_date', '>=', $from->toDateString())->where('planned_date', '<', $to->toDateString())
            ->groupBy('work_center_id', 'planned_date')
            ->selectRaw('work_center_id, planned_date, SUM(CASE WHEN planned_minutes > actual_minutes THEN planned_minutes - actual_minutes ELSE 0 END) as minutes')
            ->toBase()->get();
        foreach ($scheduled->concat($days) as $day) {
            $week = intdiv((int) $from->diffInDays(Carbon::parse($day->planned_date)->startOfDay()), 7);
            $load[$day->work_center_id][$week] = ($load[$day->work_center_id][$week] ?? 0) + (float) $day->minutes;
        }

        $rows = [];
        foreach (WorkCenter::where('is_active', true)->orderBy('code')->get() as $wc) {
            $weekly = round($wc->dailyMinutes() * self::WORKING_DAYS, 2);
            $buckets = [];
            for ($w = 0; $w < $weeks; $w++) {
                $minutes = $load[$wc->id][$w] ?? 0;
                $buckets[] = ['start' => $from->copy()->addWeeks($w)->toDateString(), 'load' => round($minutes, 2), 'pct' => $weekly > 0 ? round($minutes / $weekly * 100, 1) : 0];
            }
            $rows[] = ['id' => $wc->id, 'code' => $wc->code, 'name' => $wc->name, 'weekly_capacity' => $weekly, 'weeks' => $buckets];
        }

        return $rows;
    }
}
