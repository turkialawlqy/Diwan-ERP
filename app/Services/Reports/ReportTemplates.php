<?php

namespace App\Services\Reports;

use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\PrintTemplate;
use App\Models\Supplier;
use App\Services\Documents\FreeformLayout;
use App\Services\Documents\FreeformRenderer;
use App\Services\TenantManager;
use Illuminate\Http\Request;

/**
 * Print designs of the reports in ReportCatalog. Every report prints with a free design (elements placed on the page,
 * the same designer documents use): the built-in one, or the company's own (a PrintTemplate of type «report:<key>»,
 * one per report).
 */
class ReportTemplates
{
    public const PREFIX = 'report:';

    /** report key => its name in the designer */
    public const TITLES = [
        'income-statement' => 'قائمة الدخل', 'balance-sheet' => 'المركز المالي (الميزانية)', 'cash-flow' => 'التدفقات النقدية', 'trial-balance' => 'ميزان المراجعة',
        'aging' => 'أعمار الديون', 'vat-return' => 'إقرار ضريبة القيمة المضافة', 'withholding' => 'ضريبة الاستقطاع', 'sales-analysis' => 'تحليل المبيعات',
        'purchases-analysis' => 'تحليل المشتريات', 'supplier-statement' => 'كشف حساب مورد', 'ledger' => 'كشف حساب', 'consolidated-statement' => 'كشف حساب مجمع',
        'cost-center-statement' => 'كشف مركز التكلفة', 'controls-exceptions' => 'الاستثناءات المحاسبية', 'party-reconciliation' => 'مطابقة العملاء والموردين',
        'customer-balances' => 'أرصدة العملاء', 'supplier-balances' => 'أرصدة الموردين', 'cash-movement' => 'حركة الصناديق والبنوك', 'dormant-accounts' => 'الحسابات دون حركة',
        'unusual-expenses' => 'المصروفات غير المعتادة', 'budget-dimensions' => 'الموازنة بالأبعاد', 'forecast-vs-actual' => 'التوقع مقابل الفعلي', 'closing-checklist' => 'قائمة تحقق الإقفال',
        'year-reconciliation' => 'مطابقة الأرصدة الختامية والافتتاحية', 'inventory-reconciliation' => 'مطابقة المخزون مع الدفتر',
        'chart-conflicts' => 'تعارضات دليل الحسابات',
        'approval-flow' => 'تدفق طلبات الموافقة', 'project-allocation' => 'توزيع التكاليف غير المباشرة', 'cash-forecast' => 'توقع السيولة',
        'tx-sales-invoices' => 'فواتير المبيعات', 'tx-purchase-invoices' => 'فواتير المشتريات', 'tx-customer-payments' => 'سندات القبض', 'tx-supplier-payments' => 'سندات الصرف للموردين',
        'tx-expenses' => 'المصروفات', 'tx-journal-lines' => 'أسطر القيود',
        ...ExtraReports::TITLES,
        ...PrintedReports::TITLES,
    ];

    public function __construct(protected ReportCatalog $catalog) {}

    public static function type(string $key): string
    {
        return self::PREFIX.$key;
    }

    public static function isReportType(?string $type): bool
    {
        return is_string($type) && str_starts_with($type, self::PREFIX) && isset(self::TITLES[substr($type, strlen(self::PREFIX))]);
    }

    public static function keyOf(PrintTemplate $template): string
    {
        return substr($template->template_type, strlen(self::PREFIX));
    }

    /** The company's own design of a report, or null: it prints with the built-in design. */
    public function forReport(string $key): ?PrintTemplate
    {
        return PrintTemplate::where('template_type', self::type($key))->latest('id')->get()->first(fn ($t) => self::isFreeform($t));
    }

    /** report key => true, for the reports the company designed itself. */
    public function designed(): array
    {
        return PrintTemplate::where('template_type', 'like', self::PREFIX.'%')->get()->filter(fn ($t) => self::isFreeform($t))
            ->mapWithKeys(fn ($t) => [self::keyOf($t) => true])->all();
    }

    /** A design made in the designer (rows left by the retired quick designer are not one). */
    public static function isFreeform(?PrintTemplate $template): bool
    {
        return $template && ($template->layout_data['mode'] ?? null) === 'freeform';
    }

    /**
     * The columns the report has: from a sample of it, else the ones its design was saved with.
     *
     * @return array<int, array{key: string, label: string, type: string}>
     */
    public function columnsOf(string $key, ?PrintTemplate $template = null, ?array $sample = null): array
    {
        $sample ??= $this->sample($key);
        if ($sample) {
            return $sample['columns'];
        }
        $saved = collect($template?->layout_data['freeform']['elements'] ?? [])->where('type', 'table')->flatMap(fn ($t) => $t['columns'] ?? [])->unique('key')->values()->all();

        return array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'] ?? $c['key'], 'type' => 'text'], $saved);
    }

    /** Made by the system and not saved by anyone yet: it prints as the built-in design (which follows the report's columns). */
    public static function isUntouched(?PrintTemplate $template): bool
    {
        return self::isFreeform($template) && ! empty($template->layout_data['auto']);
    }

    /**
     * Every report of the list gets its design in the templates list (made from the built-in one), so each is there to
     * open and edit. A report whose columns cannot be read yet (nothing to sample) is left for later.
     *
     * @param  array<int, string>  $keys
     */
    public function ensureAll(array $keys, int $companyId): void
    {
        $existing = PrintTemplate::where('template_type', 'like', self::PREFIX.'%')->get()->keyBy('template_type');
        $missing = array_filter($keys, fn ($key) => ! self::isFreeform($existing[self::type($key)] ?? null));
        if (! $missing) {
            return;
        }
        if (! app()->runningInConsole()) {
            @set_time_limit(180);
        }
        foreach ($missing as $key) {
            $columns = $this->columnsOf($key);
            if (! $columns) {
                continue;
            }
            $layout = $this->newLayout($key, $columns, $companyId) + ['auto' => true];
            if ($old = $existing[self::type($key)] ?? null) {
                $old->update(['layout_data' => $layout]); // left by the retired quick designer
            } else {
                PrintTemplate::create([
                    'template_type' => self::type($key), 'name' => mb_substr('تصميم: '.self::TITLES[$key], 0, 100), 'primary_color' => '#0f172a',
                    'show_logo' => true, 'show_qr' => false, 'show_stamp' => false, 'show_bank_details' => false,
                    'layout_data' => $layout, 'is_default' => true,
                ]);
            }
        }
    }

    /** The layout_data a new design of the report starts with: the built-in design. */
    public function newLayout(string $key, array $columns, int $companyId): array
    {
        return ['mode' => 'freeform', 'freeform' => $this->builtIn($key, $columns, $companyId)];
    }

    /** The built-in design, sanitized for the report's columns. */
    public function builtIn(string $key, array $columns, int $companyId): array
    {
        return FreeformLayout::sanitize(app(ReportFreeform::class)->preset($key, $columns), $companyId, ReportFreeform::columns($columns));
    }

    /** The sanitized free layout of a report's design. */
    public function freeformLayout(PrintTemplate $template, array $columns): array
    {
        return FreeformLayout::sanitize((array) ($template->layout_data['freeform'] ?? []), (int) $template->company_id, ReportFreeform::columns($columns));
    }

    /** The PDF of a table: with the company's design of the report, else the built-in one. */
    public function pdf(array $table, ?PrintTemplate $template = null, string $key = ''): string
    {
        $company = app(TenantManager::class)->getCompany() ?? Company::first();
        $layout = self::isFreeform($template) && ! self::isUntouched($template)
            ? $this->freeformLayout($template, $table['columns'])
            : $this->builtIn($key, $table['columns'], (int) $company?->id);

        return app(FreeformRenderer::class)->render($layout, app(ReportFreeform::class)->data($table, $company), $company, [], $table['title']);
    }

    /**
     * A table of the report with sample data for the designer (its columns are what matters): built with the first
     * account / cost centre / supplier the company has where the report needs one. Null when it cannot be built.
     */
    public function sample(string $key): ?array
    {
        $params = ['start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->toDateString()];
        $params += match ($key) {
            'ledger' => ['account_id' => Account::where('is_parent', false)->orderBy('code')->value('id')],
            'consolidated-statement' => ['account_ids' => Account::where('is_parent', false)->orderBy('code')->limit(3)->pluck('id')->all()],
            'cost-center-statement' => ['cost_center_id' => CostCenter::orderBy('code')->value('id')],
            'supplier-statement' => ['supplier_id' => Supplier::orderBy('id')->value('id')],
            default => PrintedReports::sampleParams($key),
        };
        try {
            $table = $this->catalog->build($key, Request::create('/', 'GET', array_filter($params, fn ($v) => $v !== null && $v !== [])));
            $table['rows'] = array_slice($table['rows'], 0, 12);
            $table['bold'] = array_values(array_filter($table['bold'] ?? [], fn ($i) => $i < count($table['rows'])));

            return $table;
        } catch (\Throwable) {
            return null;
        }
    }
}
