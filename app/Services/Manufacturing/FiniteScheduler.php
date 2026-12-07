<?php

namespace App\Services\Manufacturing;

use App\Services\TenantManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Finite scheduling of the open production orders. Each work centre works so many minutes a working day and no
 * more: the orders are taken the most urgent first (priority, then the date they are due), and each operation
 * is laid on its work centre's free minutes, day after day, starting once the operation before it is finished.
 * What comes out is the day every operation starts and ends, the minutes it takes each day, and for every order
 * when it will really be finished, which may be later than the day it is due.
 */
class FiniteScheduler
{
    /** Days nobody works (Friday and Saturday). */
    public const DAYS_OFF = [Carbon::FRIDAY, Carbon::SATURDAY];

    /** How far ahead work is laid; what does not fit is left unscheduled. */
    public const HORIZON_DAYS = 730;

    /** @return array{orders: int, operations: int, late: int, unscheduled: int} */
    public function run(?Carbon $from = null): array
    {
        $today = ($from ?? Carbon::today())->copy()->startOfDay();
        $company = (int) app(TenantManager::class)->getTenantId();

        return DB::transaction(function () use ($today, $company) {
            // The same minutes a day the capacity screen counts (WorkCenter::dailyMinutes): hours at the centre's efficiency.
            $capacity = DB::table('work_centers')->where('company_id', $company)->where('is_active', true)->get(['id', 'capacity_hours_per_day', 'efficiency'])
                ->mapWithKeys(fn ($w) => [$w->id => round((float) $w->capacity_hours_per_day * 60 * (float) $w->efficiency / 100, 2)])->all();
            $orders = DB::table('production_orders')->where('company_id', $company)->whereIn('status', ['released', 'in_progress'])
                ->orderBy('priority')->orderByRaw('planned_end is null')->orderBy('planned_end')->orderBy('id')->get(['id', 'planned_start', 'planned_end']);
            $operations = [];
            foreach ($orders->pluck('id')->chunk(1000) as $ids) {
                foreach (DB::table('production_order_operations')->whereIn('production_order_id', $ids)->where('status', '!=', 'done')->orderBy('seq')->orderBy('id')
                    ->get(['id', 'production_order_id', 'work_center_id', 'planned_minutes', 'actual_minutes']) as $op) {
                    $operations[$op->production_order_id][] = $op;
                }
            }

            // The working days ahead, once.
            $days = [];
            for ($day = $today->copy(), $i = 0; $i < self::HORIZON_DAYS; $i++, $day->addDay()) {
                if (! in_array($day->dayOfWeek, self::DAYS_OFF, true)) {
                    $days[] = $day->toDateString();
                }
            }
            $index = array_flip($days);
            // The first working day on or after a date.
            $at = function (?string $date) use ($days, $index, $today) {
                $date = max($today->toDateString(), substr((string) ($date ?: $today->toDateString()), 0, 10));
                for ($d = Carbon::parse($date); ! isset($index[$d->toDateString()]); $d->addDay()) {
                    if ($d->toDateString() > end($days)) {
                        return count($days);
                    }
                }

                return $index[$d->toDateString()];
            };

            $used = [];  // work centre => day index => minutes taken
            $next = [];  // work centre => first day index that may still have room
            $slots = [];
            $stamp = now();
            $result = ['orders' => 0, 'operations' => 0, 'late' => 0, 'unscheduled' => 0];
            DB::table('production_schedule_slots')->where('company_id', $company)->delete();

            foreach ($orders as $order) {
                $earliest = $at($order->planned_start);
                $start = null;
                $end = null;
                $complete = true;
                foreach ($operations[$order->id] ?? [] as $op) {
                    $left = round(max(0.0, (float) $op->planned_minutes - (float) $op->actual_minutes), 2);
                    $daily = $capacity[$op->work_center_id] ?? 0.0;
                    if ($left <= 0) {
                        continue; // all its time is logged: nothing to lay
                    }
                    if ($daily <= 0) {
                        $complete = false;
                        $result['unscheduled']++;

                        continue;
                    }
                    $first = null;
                    $last = null;
                    for ($d = max($earliest, $next[$op->work_center_id] ?? 0); $left > 0 && $d < count($days); $d++) {
                        $free = round($daily - ($used[$op->work_center_id][$d] ?? 0), 2);
                        if ($free <= 0) {
                            // Full days at the front of a centre are never looked at again.
                            if ($d === ($next[$op->work_center_id] ?? 0)) {
                                $next[$op->work_center_id] = $d + 1;
                            }

                            continue;
                        }
                        $take = min($free, $left);
                        $used[$op->work_center_id][$d] = ($used[$op->work_center_id][$d] ?? 0) + $take;
                        $slots[] = ['company_id' => $company, 'production_order_operation_id' => $op->id, 'work_center_id' => $op->work_center_id, 'date' => $days[$d], 'minutes' => $take, 'created_at' => $stamp, 'updated_at' => $stamp];
                        $first ??= $d;
                        $last = $d;
                        $left = round($left - $take, 2);
                    }
                    if ($first === null || $left > 0) {
                        $complete = false;
                        $result['unscheduled']++;
                    }
                    if ($first !== null) {
                        DB::table('production_order_operations')->where('id', $op->id)->update(['planned_date' => $days[$first], 'planned_end_date' => $days[$last]]);
                        $result['operations']++;
                        $start ??= $first;
                        $end = $last;
                        // The next operation starts once this one is finished (the same day when there is room).
                        $earliest = $last;
                    }
                    if (count($slots) >= 500) {
                        DB::table('production_schedule_slots')->insert($slots);
                        $slots = [];
                    }
                }
                $scheduledEnd = $complete && $end !== null ? $days[$end] : null;
                DB::table('production_orders')->where('id', $order->id)->update(['scheduled_start' => $start !== null ? $days[$start] : null, 'scheduled_end' => $scheduledEnd]);
                if ($start !== null) {
                    $result['orders']++;
                }
                if ($scheduledEnd && $order->planned_end && $scheduledEnd > substr((string) $order->planned_end, 0, 10)) {
                    $result['late']++;
                }
            }
            if ($slots) {
                DB::table('production_schedule_slots')->insert($slots);
            }

            return $result;
        });
    }

    /** Open orders the schedule finishes after the day they are due, the latest first. */
    public function late(int $limit = 50): array
    {
        return DB::table('production_orders as o')->join('products as p', 'p.id', '=', 'o.product_id')
            ->where('o.company_id', (int) app(TenantManager::class)->getTenantId())->whereIn('o.status', ['released', 'in_progress'])
            ->whereNotNull('o.scheduled_end')->whereNotNull('o.planned_end')->whereColumn('o.scheduled_end', '>', 'o.planned_end')
            ->orderByDesc('o.scheduled_end')->limit($limit)->get(['o.id', 'o.order_number', 'p.name_ar as product', 'o.planned_end', 'o.scheduled_start', 'o.scheduled_end', 'o.priority'])
            ->map(fn ($o) => [
                'id' => $o->id, 'number' => $o->order_number, 'product' => $o->product, 'priority' => (int) $o->priority,
                'due' => substr((string) $o->planned_end, 0, 10), 'start' => $o->scheduled_start ? substr((string) $o->scheduled_start, 0, 10) : null, 'end' => substr((string) $o->scheduled_end, 0, 10),
                'days_late' => (int) Carbon::parse(substr((string) $o->planned_end, 0, 10))->diffInDays(Carbon::parse(substr((string) $o->scheduled_end, 0, 10))),
            ])->all();
    }

    /** When the schedule was last worked out. */
    public function lastRun(): ?string
    {
        $at = DB::table('production_schedule_slots')->where('company_id', (int) app(TenantManager::class)->getTenantId())->max('created_at');

        return $at ? Carbon::parse($at)->toDateTimeString() : null;
    }
}
