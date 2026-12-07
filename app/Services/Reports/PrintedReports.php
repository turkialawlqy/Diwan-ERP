<?php

namespace App\Services\Reports;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\DailyMaintenanceItem;
use App\Models\EquipmentDailyMaintenance;
use App\Models\Expense;
use App\Models\FiscalYear;
use App\Models\FiscalYearClosing;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Revenue;
use App\Models\User;
use App\Services\Accounting\AccountingReports;
use App\Services\Accounting\YearEndSnapshots;
use App\Services\Sales\CustomerStatement;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Screens that used to print the page itself, as catalog tables: so each prints through its design in the template
 * designer (and exports to Excel / PDF) like every other report. The numbers come from the services the screens read.
 */
class PrintedReports
{
    /** report key => permission that allows printing / downloading it (the one that opens its screen) */
    public const PERMISSIONS = [
        'customer-statement' => 'sales.clients.view',
        'year-closing' => 'accounting.fiscal_years.view',
        'equipment-daily-maintenance' => 'equipment.daily_maintenance.view',
        'summary-income' => 'reports.financial.view',
        'summary-vat' => 'reports.vat.view',
        'summary-inventory' => 'reports.inventory.view',
    ];

    public const TITLES = [
        'customer-statement' => 'كشف حساب عميل', 'year-closing' => 'تقرير إقفال السنة المالية', 'equipment-daily-maintenance' => 'تقرير الصيانة اليومية للمعدات',
        'summary-income' => 'ملخص قائمة الدخل', 'summary-vat' => 'ملخص الإقرار الضريبي', 'summary-inventory' => 'تقرير المخزون',
    ];

    /** What the designer samples a report with when it needs a record of the company. */
    public static function sampleParams(string $key): array
    {
        return match ($key) {
            'customer-statement' => ['customer_id' => Customer::orderBy('id')->value('id')],
            'year-closing' => ['fiscal_year_id' => FiscalYear::orderByDesc('id')->value('id')],
            default => [],
        };
    }

    public function build(string $key, Request $request): array
    {
        return match ($key) {
            'customer-statement' => $this->customerStatement($request),
            'year-closing' => $this->yearClosing($request),
            'equipment-daily-maintenance' => $this->dailyMaintenance($request),
            'summary-income' => $this->summaryIncome($request),
            'summary-vat' => $this->summaryVat($request),
            'summary-inventory' => $this->summaryInventory($request),
        };
    }

    /** The statement of a customer for a period (the same rows its screen shows), closing on the balance due. */
    public function customerStatementTable(Customer $customer, ?Carbon $from, ?Carbon $to): array
    {
        $r = app(CustomerStatement::class)->build($customer, $from, $to);
        $rows = collect($r['transactions'])->map(fn ($t) => ['date' => $t['date'], 'type_ar' => $t['type_ar'], 'reference' => $t['reference'], 'notes' => $t['notes'],
            'debit' => $t['debit'], 'credit' => $t['credit'], 'balance' => $t['balance'] ?? null])->all();
        $rows[] = ['date' => '', 'type_ar' => 'الرصيد الختامي (المستحق على العميل)', 'reference' => '', 'notes' => '', 'debit' => null, 'credit' => null, 'balance' => $r['closing']];

        return $this->table('كشف حساب العميل: '.($customer->company_name ?: $customer->name), ($from ? 'من '.$from->toDateString().' ' : '').'إلى '.($to ?? now())->toDateString(), [
            ['date', 'التاريخ'], ['type_ar', 'النوع'], ['reference', 'المرجع'], ['notes', 'البيان'], ['debit', 'مدين (فاتورة)', 'money'], ['credit', 'دائن (سداد/مرتجع)', 'money'], ['balance', 'الرصيد', 'money'],
        ], $rows, [count($rows) - 1]);
    }

    protected function customerStatement(Request $request): array
    {
        $v = $request->validate(['customer_id' => 'required|tenant_exists:customers,id', 'start_date' => 'nullable|date', 'end_date' => 'nullable|date|after_or_equal:start_date']);

        return $this->customerStatementTable(Customer::findOrFail($v['customer_id']), ! empty($v['start_date']) ? Carbon::parse($v['start_date']) : null,
            ! empty($v['end_date']) ? Carbon::parse($v['end_date']) : null);
    }

    protected function yearClosing(Request $request): array
    {
        $v = $request->validate(['fiscal_year_id' => 'required|integer']);
        $year = FiscalYear::findOrFail($v['fiscal_year_id']);
        $snapshots = app(YearEndSnapshots::class);
        $branches = Branch::withoutGlobalScopes()->where('company_id', $year->company_id)->get(['id', 'name_ar'])->keyBy('id');
        $closings = FiscalYearClosing::where('fiscal_year_id', $year->id)->orderBy('id')->get();
        $entries = JournalEntry::withoutGlobalScopes()->whereIn('id', $closings->pluck('closing_entry_id')->filter())->get(['id', 'entry_number', 'total_debit'])->keyBy('id');
        $users = User::whereIn('id', $closings->pluck('closed_by')->filter())->pluck('name', 'id');

        $rows = $closings->map(fn (FiscalYearClosing $c) => [
            'branch' => $c->branch_id ? ($branches[$c->branch_id]->name_ar ?? '#'.$c->branch_id) : 'بدون فرع',
            'entry' => $entries[$c->closing_entry_id]->entry_number ?? '',
            'entry_total' => isset($entries[$c->closing_entry_id]) ? (float) $entries[$c->closing_entry_id]->total_debit : null,
            'net_result' => $c->net_result === null ? null : (float) $c->net_result,
            'residual' => (float) $snapshots->residualResult($year, $c->branch_id),
            'closed_at' => $c->closed_at ? Carbon::parse($c->closed_at)->format('Y-m-d H:i') : '',
            'closed_by' => $users[$c->closed_by] ?? '',
        ])->all();
        $hasBalances = $snapshots->hasBalances($year);
        $hasStock = $snapshots->hasStock($year);
        $notes = [
            'لقطة الأرصدة الختامية: '.($hasBalances ? 'محفوظة — فروقات: '.count($snapshots->balanceDifferences($year)) : 'غير محفوظة'),
            'لقطة المخزون الختامي: '.($hasStock ? 'محفوظة — فروقات: '.count($snapshots->stockDifferences($year)) : 'غير محفوظة'),
        ];
        foreach ($notes as $note) {
            $rows[] = ['branch' => $note, 'entry' => '', 'entry_total' => null, 'net_result' => null, 'residual' => null, 'closed_at' => '', 'closed_by' => ''];
        }

        return $this->table('تقرير إقفال السنة المالية '.($year->name ?? $year->id), 'من '.Carbon::parse($year->start_date)->toDateString().' إلى '.Carbon::parse($year->end_date)->toDateString(), [
            ['branch', 'الفرع'], ['entry', 'قيد الإقفال'], ['entry_total', 'مبلغ القيد', 'money'], ['net_result', 'نتيجة السنة', 'money'], ['residual', 'متبقٍّ غير مُقفل', 'money'],
            ['closed_at', 'تاريخ الإقفال'], ['closed_by', 'أقفله'],
        ], $rows, range(count($rows) - count($notes), count($rows) - 1));
    }

    /** One row per equipment and day; the items done that day are listed in one cell (the list of items is the company's own). */
    protected function dailyMaintenance(Request $request): array
    {
        $v = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date', 'start_date' => 'nullable|date', 'end_date' => 'nullable|date', 'equipment_id' => 'nullable|integer']);
        $from = Carbon::parse($v['from'] ?? $v['start_date'] ?? now()->startOfMonth()->toDateString())->toDateString();
        $to = Carbon::parse($v['to'] ?? $v['end_date'] ?? now()->toDateString())->toDateString();
        $items = DailyMaintenanceItem::pluck('name', 'id');
        $records = EquipmentDailyMaintenance::whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->when($v['equipment_id'] ?? null, fn ($q, $id) => $q->where('equipment_id', $id))
            ->with(['lines', 'equipment' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name', 'plate_number')])
            ->orderBy('equipment_id')->orderBy('date')->get()->filter(fn ($r) => $r->equipment);

        $rows = $records->map(fn ($r) => [
            'equipment' => trim($r->equipment->code.' — '.$r->equipment->name), 'plate' => (string) $r->equipment->plate_number, 'date' => $r->date->toDateString(),
            'work' => $r->lines->map(fn ($l) => trim(($items[$l->item_id] ?? '—').((float) $l->quantity > 0 ? ' ('.rtrim(rtrim(number_format((float) $l->quantity, 2, '.', ''), '0'), '.').')' : '')
                .($l->notes ? ' — '.$l->notes : '')))->implode(' · '),
            'count' => $r->lines->count(),
            'meter' => trim(($r->hours_reading !== null ? rtrim(rtrim(number_format((float) $r->hours_reading, 2, '.', ''), '0'), '.').' س' : '').' '
                .($r->km_reading !== null ? rtrim(rtrim(number_format((float) $r->km_reading, 2, '.', ''), '0'), '.').' كم' : '')),
            'technician' => (string) $r->technician, 'notes' => (string) $r->notes,
        ])->values()->all();
        $rows[] = ['equipment' => 'الإجمالي', 'plate' => '', 'date' => '', 'work' => count($rows).' يوم صيانة', 'count' => array_sum(array_column($rows, 'count')), 'meter' => '', 'technician' => '', 'notes' => ''];

        return $this->table('تقرير الصيانة اليومية للمعدات', 'من '.$from.' إلى '.$to, [
            ['equipment', 'المعدة'], ['plate', 'اللوحة'], ['date', 'التاريخ'], ['work', 'الأعمال المنفذة'], ['count', 'عدد البنود', 'number'], ['meter', 'العداد'], ['technician', 'الفني'],
            ['notes', 'ملاحظات'],
        ], $rows, [count($rows) - 1]);
    }

    protected function summaryIncome(Request $request): array
    {
        [$from, $to] = $this->period($request);
        $income = app(AccountingReports::class)->incomeStatement($from, $to);
        $revenue = (float) $income['total_revenue'];
        $rows = [
            ['item' => 'إيرادات المبيعات', 'amount' => (float) $income['operating_revenue']],
            ['item' => 'إيرادات أخرى', 'amount' => round($revenue - (float) $income['operating_revenue'], 2)],
            ['item' => 'إجمالي الإيرادات', 'amount' => $revenue],
            ['item' => 'تكلفة المبيعات', 'amount' => (float) $income['cost_of_sales']],
            ['item' => 'مجمل الربح', 'amount' => (float) $income['gross_profit']],
            ['item' => 'المصروفات التشغيلية', 'amount' => round((float) $income['total_expense'] - (float) $income['cost_of_sales'], 2)],
            ['item' => 'صافي الربح', 'amount' => (float) $income['net_profit']],
            ['item' => 'هامش صافي الربح %', 'amount' => $revenue > 0 ? round((float) $income['net_profit'] / $revenue * 100, 1) : 0.0],
        ];

        return $this->table('ملخص قائمة الدخل', 'من '.$from->toDateString().' إلى '.$to->toDateString(), [['item', 'البند'], ['amount', 'المبلغ', 'money']], $rows, [2, 4, 6]);
    }

    protected function summaryVat(Request $request): array
    {
        [$from, $to] = $this->period($request);
        $return = app(AccountingReports::class)->vatReturn($from, $to);
        $boxes = collect($return['boxes'])->keyBy('no');
        $range = [$from->toDateString(), $to->toDateString().' 23:59:59'];
        $revenuesTax = round((float) Revenue::whereBetween('revenue_date', $range)->sum('tax_amount'), 2);
        $expensesTax = round((float) Expense::whereBetween('expense_date', $range)->sum('tax_amount'), 2);
        $rows = [
            ['item' => 'المبيعات الخاضعة للضريبة', 'amount' => round($boxes[6]['amount'] + $boxes[6]['adjustment'], 2)],
            ['item' => 'ضريبة المبيعات', 'amount' => round($return['output_vat'] - $revenuesTax, 2)],
            ['item' => 'ضريبة الإيرادات الأخرى', 'amount' => $revenuesTax],
            ['item' => 'إجمالي ضريبة المخرجات', 'amount' => (float) $return['output_vat']],
            ['item' => 'المشتريات الخاضعة للضريبة', 'amount' => round($boxes[12]['amount'] + $boxes[12]['adjustment'], 2)],
            ['item' => 'ضريبة المشتريات', 'amount' => round($return['input_vat'] - $expensesTax, 2)],
            ['item' => 'ضريبة المصروفات', 'amount' => $expensesTax],
            ['item' => 'إجمالي ضريبة المدخلات', 'amount' => (float) $return['input_vat']],
            ['item' => 'صافي الضريبة المستحقة', 'amount' => (float) $return['net_vat']],
        ];

        return $this->table('ملخص الإقرار الضريبي', 'من '.$from->toDateString().' إلى '.$to->toDateString(), [['item', 'البند'], ['amount', 'المبلغ', 'money']], $rows, [3, 7, 8]);
    }

    protected function summaryInventory(Request $request): array
    {
        $search = (string) $request->query('search', '');
        $rows = [];
        $value = 0.0;
        Product::with('category:id,name_ar')->withStockTotal()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name_ar', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")))
            ->orderBy('name_ar')->limit(4000)->get()->each(function (Product $p) use (&$rows, &$value) {
                $stockValue = round((float) $p->total_stock * (float) ((float) $p->average_cost ?: $p->purchase_price), 2);
                $value += $stockValue;
                $rows[] = ['sku' => (string) ($p->sku ?: $p->barcode), 'name' => (string) $p->name_ar, 'category' => (string) $p->category?->name_ar, 'purchase_price' => (float) $p->purchase_price,
                    'selling_price' => (float) $p->selling_price, 'stock' => (float) $p->total_stock, 'value' => $stockValue,
                    'state' => $p->min_stock_alert !== null && (float) $p->total_stock <= (float) $p->min_stock_alert ? 'منخفض' : ''];
            });
        $rows[] = ['sku' => '', 'name' => 'الإجمالي ('.count($rows).' صنف)', 'category' => '', 'purchase_price' => null, 'selling_price' => null, 'stock' => null, 'value' => round($value, 2), 'state' => ''];

        return $this->table('تقرير المخزون', $search !== '' ? 'بحث: '.$search : 'كل الأصناف', [
            ['sku', 'رقم الصنف'], ['name', 'الصنف'], ['category', 'التصنيف'], ['purchase_price', 'سعر الشراء', 'money'], ['selling_price', 'سعر البيع', 'money'], ['stock', 'الرصيد', 'number'],
            ['value', 'قيمة المخزون', 'money'], ['state', 'الحالة'],
        ], $rows, [count($rows) - 1]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    protected function period(Request $request): array
    {
        $v = $request->validate(['start_date' => 'nullable|date', 'end_date' => 'nullable|date|after_or_equal:start_date']);

        return [Carbon::parse($v['start_date'] ?? now()->startOfYear()->toDateString())->startOfDay(), Carbon::parse($v['end_date'] ?? now()->toDateString())->endOfDay()];
    }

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
