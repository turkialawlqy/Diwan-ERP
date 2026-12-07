<?php

namespace App\Services\Reports;

use App\Http\Controllers\Equipment\EquipmentReportController;
use App\Http\Controllers\HR\HrReportController;
use App\Http\Controllers\Projects\ProjectReportController;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Warehouse;
use App\Services\Equipment\EquipmentReports;
use App\Services\Projects\ProjectReports;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reports of the equipment, HR and inventory screens as catalog tables: so that they export to Excel / PDF and
 * can have a print design like the accounting ones.
 */
class ExtraReports
{
    /** report key => permission that allows downloading it */
    public const PERMISSIONS = [
        'equipment-profitability' => 'equipment.reports.export', 'equipment-utilization' => 'equipment.reports.export', 'equipment-compliance' => 'equipment.reports.export',
        'equipment-attendance' => 'equipment.reports.export', 'equipment-maintenance-log' => 'equipment.reports.export', 'equipment-preparation' => 'equipment.reports.export',
        'equipment-operators' => 'equipment.reports.export', 'equipment-parts' => 'equipment.reports.export', 'equipment-hours' => 'equipment.reports.export',
        'hr-gosi' => 'hr.reports.export', 'hr-saudization' => 'hr.reports.export',
        'projects-portfolio' => 'projects.reports.export', 'projects-billings' => 'projects.reports.export', 'projects-costs' => 'projects.reports.export',
        'projects-subcontracts' => 'projects.reports.export', 'projects-retention' => 'projects.reports.export', 'projects-variations' => 'projects.reports.export',
        'projects-claims' => 'projects.reports.export', 'projects-progress' => 'projects.reports.export', 'projects-cashflow' => 'projects.reports.export',
        'inv-valuation' => 'inventory.reports.export', 'inv-reorder' => 'inventory.reports.export', 'inv-slow-moving' => 'inventory.reports.export', 'inv-expiry' => 'inventory.reports.export',
    ];

    public const TITLES = [
        'equipment-profitability' => 'ربحية المعدات', 'equipment-utilization' => 'نسبة تشغيل المعدات', 'equipment-compliance' => 'التزام الصيانة', 'equipment-attendance' => 'الحضور اليومي للمعدات',
        'equipment-maintenance-log' => 'سجل الصيانة', 'equipment-preparation' => 'تحضير المعدات', 'equipment-operators' => 'مشغّلو المعدات', 'equipment-parts' => 'قطع الغيار المصروفة للمعدات',
        'equipment-hours' => 'ساعات تشغيل المعدات', 'hr-gosi' => 'تقرير التأمينات الشهري', 'hr-saudization' => 'مؤشر السعودة', 'inv-valuation' => 'تقييم المخزون',
        'projects-portfolio' => 'ملخص المشاريع', 'projects-billings' => 'سجل مستخلصات المشاريع', 'projects-costs' => 'تكاليف المشاريع حسب النوع', 'projects-subcontracts' => 'موقف مقاولي الباطن',
        'projects-retention' => 'المحتجزات والدفعات المقدمة', 'projects-variations' => 'أوامر التغيير', 'projects-claims' => 'مطالبات المشاريع', 'projects-progress' => 'الإنجاز والجدول الزمني',
        'projects-cashflow' => 'الموقف النقدي للمشاريع',
        'inv-reorder' => 'حد إعادة الطلب', 'inv-slow-moving' => 'الأصناف الراكدة', 'inv-expiry' => 'تواريخ الصلاحية',
    ];

    /** The module a report belongs to, where it can be switched off. */
    public const MODULES = ['equipment-' => 'equipment', 'hr-' => 'hr', 'projects-' => 'projects'];

    protected const MONEY = ['revenue', 'recovery', 'income', 'maintenance', 'rent_in', 'depreciation', 'costs', 'net', 'cost_per_hour', 'parts_cost', 'amount'];

    public function build(string $key, Request $request): array
    {
        if (str_starts_with($key, 'projects-')) {
            return $this->projects(substr($key, 9), $request);
        }

        return str_starts_with($key, 'equipment-') ? $this->equipment(substr($key, 10), $request) : match ($key) {
            'hr-gosi' => $this->gosi($request),
            'hr-saudization' => $this->saudization($request),
            'inv-valuation' => $this->valuation($request),
            'inv-reorder' => $this->reorder(),
            'inv-slow-moving' => $this->slowMoving($request),
            'inv-expiry' => $this->expiry($request),
        };
    }

    /** A report of «تقارير المقاولات» with the filters of its page and a closing totals row. */
    protected function projects(string $type, Request $request): array
    {
        [, $from, $to, $filters] = ProjectReportController::params($request, $type);
        [$title, , $period, $columns] = ProjectReports::TYPES[$type];
        $report = app(ProjectReports::class)->run($type, $from, $to, $filters);
        $rows = $report['rows'];
        $bold = [];
        if ($report['totals'] && $rows) {
            $rows[] = array_intersect_key($report['totals'], $columns) + [array_key_first($columns) => 'الإجمالي'];
            $bold[] = count($rows) - 1;
        }

        return $this->table(self::TITLES['projects-'.$type], $period ? 'من '.$from->toDateString().' إلى '.$to->toDateString() : 'حتى '.now()->toDateString(),
            array_map(fn ($key, $c) => [$key, $c[0], $c[1] === 'money' ? 'money' : ($c[1] === 'text' || $c[1] === 'date' ? 'text' : 'number')], array_keys($columns), $columns), $rows, $bold);
    }

    protected function equipment(string $slug, Request $request): array
    {
        $type = str_replace('-', '_', $slug);
        $request->validate(['start_date' => 'nullable|date', 'end_date' => 'nullable|date|after_or_equal:start_date', 'standard_hours' => 'nullable|numeric|min:1|max:24', 'group' => 'nullable|in:day,month']);
        $from = Carbon::parse($request->input('start_date', now()->startOfMonth()->toDateString()))->startOfDay();
        $to = Carbon::parse($request->input('end_date', now()->toDateString()))->startOfDay();
        $hours = (float) $request->input('standard_hours', app(TenantManager::class)->getCompany()?->setting('equipment_standard_hours', 10) ?? 10);

        $report = app(EquipmentReports::class)->run($type, $from, $to, $hours, $request->input('group', 'day'));
        $columns = EquipmentReportController::COLUMNS[$type];
        $rows = $report['rows'];
        $bold = [];
        if (! empty($report['totals']) && $rows) {
            $rows[] = array_map(fn ($v) => $v, array_intersect_key($report['totals'], $columns)) + [array_key_first($columns) => 'الإجمالي'];
            $bold[] = count($rows) - 1;
        }

        return $this->table(self::TITLES['equipment-'.$slug], 'من '.$from->toDateString().' إلى '.$to->toDateString(),
            array_map(fn ($key, $label) => [$key, $label, in_array($key, self::MONEY, true) ? 'money' : 'text'], array_keys($columns), $columns), $rows, $bold);
    }

    protected function gosi(Request $request): array
    {
        $value = (string) $request->input('month', '');
        $month = preg_match('/^\d{4}-\d{2}$/', $value) ? Carbon::createFromFormat('Y-m-d', $value.'-01')->startOfDay() : today()->startOfMonth();
        $report = app(HrReportController::class)->gosiReport($month);
        $rows = $report['rows'];
        if ($rows) {
            $rows[] = ['name' => 'الإجمالي', 'base' => round(array_sum(array_column($rows, 'base')), 2), 'employee' => round(array_sum(array_column($rows, 'employee')), 2),
                'employer' => round(array_sum(array_column($rows, 'employer')), 2), 'total' => round(array_sum(array_column($rows, 'total')), 2)];
        }

        return $this->table(self::TITLES['hr-gosi'], 'شهر '.$month->format('Y-m'), [
            ['gosi_number', 'رقم التأمينات'], ['national_id', 'رقم الهوية'], ['name', 'الاسم'], ['nationality', 'الجنسية'],
            ['base', 'الأجر الخاضع', 'money'], ['employee', 'حصة الموظف', 'money'], ['employer', 'حصة المنشأة', 'money'], ['total', 'الإجمالي', 'money'],
        ], $rows, $rows ? [count($rows) - 1] : []);
    }

    protected function saudization(Request $request): array
    {
        $date = Carbon::parse($request->input('date') ?: today())->endOfDay();
        $report = app(HrReportController::class)->saudizationReport($date);
        $rows = $report['groups'];
        if ($rows) {
            $rows[] = ['branch' => 'الإجمالي'] + collect($report['total'])->only(['headcount', 'saudis', 'counted', 'non_saudis', 'ratio'])->all();
        }

        return $this->table(self::TITLES['hr-saudization'], 'بتاريخ '.$date->toDateString(), [
            ['branch', 'الفرع'], ['department', 'القسم'], ['headcount', 'العدد'], ['saudis', 'السعوديون'], ['counted', 'المحتسبون'], ['non_saudis', 'غير السعوديين'], ['ratio', 'نسبة السعودة %'],
        ], $rows, $rows ? [count($rows) - 1] : []);
    }

    protected function valuation(Request $request): array
    {
        $f = $request->validate(['warehouse_id' => 'nullable|tenant_exists:warehouses,id', 'category_id' => 'nullable|tenant_exists:categories,id', 'as_of' => 'nullable|date', 'search' => 'nullable|string|max:100']);
        $companyId = app(TenantManager::class)->getTenantId();
        $asOf = isset($f['as_of']) ? Carbon::parse($f['as_of']) : null;
        $quantities = DB::table('stock_movements')->where('company_id', $companyId)
            ->when($f['warehouse_id'] ?? null, fn ($q, $w) => $q->where('warehouse_id', $w))
            ->when($asOf, fn ($q) => $q->where('date', '<=', $asOf->toDateString().' 23:59:59'))
            ->groupBy('product_id')->selectRaw('product_id, SUM(quantity) as qty, SUM(total_cost) as value');
        $rows = Product::query()->joinSub($quantities, 'q', 'q.product_id', '=', 'products.id')->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('q.qty', '!=', 0)
            ->when($f['category_id'] ?? null, fn ($q, $c) => $q->where('products.category_id', $c))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('products.name_ar', 'like', "%{$s}%")->orWhere('products.sku', 'like', "{$s}%")))
            ->select('products.name_ar', 'products.sku', 'products.average_cost', 'categories.name_ar as category', 'q.qty', 'q.value')->orderBy('products.name_ar')->limit(20000)->get()
            ->map(fn ($p) => ['name' => $p->name_ar, 'sku' => $p->sku, 'category' => $p->category, 'qty' => (float) $p->qty, 'average_cost' => round((float) $p->average_cost, 4), 'value' => round((float) $p->value, 2)])->all();
        if ($rows) {
            $rows[] = ['name' => 'الإجمالي', 'qty' => round(array_sum(array_column($rows, 'qty')), 4), 'value' => round(array_sum(array_column($rows, 'value')), 2)];
        }
        $scope = collect([isset($f['warehouse_id']) ? 'مستودع: '.Warehouse::whereKey($f['warehouse_id'])->value('name_ar') : null, isset($f['category_id']) ? 'تصنيف: '.Category::whereKey($f['category_id'])->value('name_ar') : null])->filter()->implode(' — ');

        return $this->table(self::TITLES['inv-valuation'], ($asOf ? 'حتى '.$asOf->toDateString() : 'حتى اليوم').($scope ? ' — '.$scope : ''), [
            ['sku', 'الرمز'], ['name', 'الصنف'], ['category', 'التصنيف'], ['qty', 'الكمية'], ['average_cost', 'متوسط التكلفة', 'money'], ['value', 'القيمة', 'money'],
        ], $rows, $rows ? [count($rows) - 1] : []);
    }

    protected function reorder(): array
    {
        $companyId = app(TenantManager::class)->getTenantId();
        $onHand = DB::table('inventory_stocks')->where('company_id', $companyId)->groupBy('product_id')->selectRaw('product_id, SUM(quantity) as qty');
        $rows = Product::query()->leftJoinSub($onHand, 's', 's.product_id', '=', 'products.id')->where('products.track_inventory', true)->where('products.is_active', true)
            ->whereRaw('COALESCE(s.qty, 0) <= COALESCE(products.reorder_level, products.min_stock_alert, 0)')->whereRaw('COALESCE(products.reorder_level, products.min_stock_alert, 0) > 0')
            ->select('products.name_ar', 'products.sku', 'products.reorder_level', 'products.min_stock_alert', 'products.reorder_quantity', 'products.purchase_price', DB::raw('COALESCE(s.qty, 0) as on_hand'))
            ->orderBy('products.name_ar')->limit(20000)->get()->map(function ($p) {
                $level = (float) ($p->reorder_level ?? $p->min_stock_alert);
                $suggested = (float) ($p->reorder_quantity ?: max($level * 2 - (float) $p->on_hand, $level));

                return ['sku' => $p->sku, 'name' => $p->name_ar, 'on_hand' => (float) $p->on_hand, 'reorder_level' => $level, 'suggested' => round($suggested, 4), 'purchase_price' => round((float) $p->purchase_price, 2)];
            })->all();

        return $this->table(self::TITLES['inv-reorder'], 'حتى '.now()->toDateString(), [
            ['sku', 'الرمز'], ['name', 'الصنف'], ['on_hand', 'المتوفر'], ['reorder_level', 'حد إعادة الطلب'], ['suggested', 'الكمية المقترحة'], ['purchase_price', 'سعر الشراء', 'money'],
        ], $rows);
    }

    protected function slowMoving(Request $request): array
    {
        $days = (int) ($request->validate(['days' => 'nullable|integer|min:1|max:3650'])['days'] ?? 90);
        $companyId = app(TenantManager::class)->getTenantId();
        $since = now()->subDays($days)->toDateString();
        $lastOut = DB::table('stock_movements')->where('company_id', $companyId)->where('quantity', '<', 0)->groupBy('product_id')->selectRaw('product_id, MAX(date) as last_out');
        $onHand = DB::table('inventory_stocks')->where('company_id', $companyId)->groupBy('product_id')->selectRaw('product_id, SUM(quantity) as qty');
        $rows = Product::query()->joinSub($onHand, 's', 's.product_id', '=', 'products.id')->leftJoinSub($lastOut, 'o', 'o.product_id', '=', 'products.id')
            ->where('s.qty', '>', 0)->where(fn ($q) => $q->whereNull('o.last_out')->orWhere('o.last_out', '<', $since))
            ->select('products.name_ar', 'products.sku', 'products.average_cost', 's.qty', 'o.last_out')->orderBy('o.last_out')->limit(20000)->get()
            ->map(fn ($p) => ['sku' => $p->sku, 'name' => $p->name_ar, 'qty' => (float) $p->qty, 'value' => round((float) $p->qty * (float) $p->average_cost, 2), 'last_out' => $p->last_out ? substr($p->last_out, 0, 10) : 'لا حركة صرف'])->all();

        return $this->table(self::TITLES['inv-slow-moving'], "بلا صرف منذ {$days} يومًا", [
            ['sku', 'الرمز'], ['name', 'الصنف'], ['qty', 'الكمية'], ['value', 'القيمة', 'money'], ['last_out', 'آخر صرف'],
        ], $rows);
    }

    protected function expiry(Request $request): array
    {
        $days = (int) ($request->validate(['days' => 'nullable|integer|min:0|max:3650'])['days'] ?? 60);
        $rows = ProductBatch::with(['product:id,name_ar,sku', 'warehouse:id,name_ar'])->where('quantity', '>', 0)->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', now()->addDays($days)->toDateString())->orderBy('expiry_date')->limit(20000)->get()
            ->map(fn ($b) => ['sku' => $b->product?->sku, 'name' => $b->product?->name_ar, 'warehouse' => $b->warehouse?->name_ar, 'batch' => $b->batch_number,
                'expiry' => $b->expiry_date->toDateString(), 'quantity' => (float) $b->quantity])->all();

        return $this->table(self::TITLES['inv-expiry'], "تنتهي خلال {$days} يومًا أو منتهية", [
            ['sku', 'الرمز'], ['name', 'الصنف'], ['warehouse', 'المستودع'], ['batch', 'الدفعة'], ['expiry', 'تاريخ الانتهاء'], ['quantity', 'الكمية'],
        ], $rows);
    }

    /** @param array<int, array{0: string, 1: string, 2?: string}> $columns */
    protected function table(string $title, string $subtitle, array $columns, array $rows, array $bold = []): array
    {
        return [
            'title' => $title,
            'subtitle' => $subtitle.' — أُنشئ '.now()->format('Y-m-d H:i'),
            'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $c[1], 'type' => $c[2] ?? 'text'], $columns),
            'rows' => array_values($rows),
            'bold' => $bold,
        ];
    }
}
