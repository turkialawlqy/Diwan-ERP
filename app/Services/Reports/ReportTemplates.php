<?php

namespace App\Services\Reports;

use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\PrintTemplate;
use App\Models\Supplier;
use App\Services\Documents\PdfRenderer;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Print designs of the reports in ReportCatalog. A report has one design per company (a PrintTemplate of type
 * «report:<key>»): its header, its columns (shown, order, headings, widths), colours, page and footer. A report with
 * no design prints the standard way; one with a design prints with it, in PDF and from the page's print button.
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
        'approval-flow' => 'تدفق طلبات الموافقة', 'project-allocation' => 'توزيع التكاليف غير المباشرة', 'cash-forecast' => 'توقع السيولة',
        'tx-sales-invoices' => 'فواتير المبيعات', 'tx-purchase-invoices' => 'فواتير المشتريات', 'tx-customer-payments' => 'سندات القبض', 'tx-supplier-payments' => 'سندات الصرف للموردين',
        'tx-expenses' => 'المصروفات', 'tx-journal-lines' => 'أسطر القيود',
        ...ExtraReports::TITLES,
    ];

    public function __construct(protected ReportCatalog $catalog, protected PdfRenderer $pdf) {}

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

    /** The design of a report for the current company, or null: the standard print. */
    public function forReport(string $key): ?PrintTemplate
    {
        return PrintTemplate::where('template_type', self::type($key))->latest('id')->first();
    }

    /** report key => true, for the reports that have a design (shared with the pages: their print button follows it). */
    public function designed(): array
    {
        return PrintTemplate::where('template_type', 'like', self::PREFIX.'%')->pluck('template_type')
            ->mapWithKeys(fn ($t) => [substr($t, strlen(self::PREFIX)) => true])->all();
    }

    public function defaultLayout(array $columns = []): array
    {
        return [
            'mode' => 'report',
            'page' => ['orientation' => 'portrait', 'size' => 'A4', 'margin' => 12, 'font_size' => 9.5],
            'header' => ['show_logo' => true, 'show_company' => true, 'show_tax_number' => true, 'show_date' => true, 'show_subtitle' => true, 'title' => '', 'title_align' => 'center', 'title_size' => 16],
            'table' => ['header_bg' => '#f1f5f9', 'header_color' => '#0f172a', 'zebra' => false, 'total_bg' => '#f8fafc', 'borders' => 'light', 'columns' => $this->columnSettings($columns)],
            'footer' => ['text' => '', 'show_page_number' => true, 'signatures' => []],
            'color' => '#0f172a',
        ];
    }

    /** @param array<int, array{key: string, label: string, type?: string}> $columns */
    protected function columnSettings(array $columns): array
    {
        return array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'visible' => true, 'width' => 0, 'align' => ($c['type'] ?? 'text') === 'text' ? 'right' : 'left'], $columns);
    }

    /** What a designer may send: every value is clamped to what the page can take. */
    public function sanitize(array $in, array $columns): array
    {
        $d = $this->defaultLayout($columns);
        $color = fn ($v, $fallback) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? $v : $fallback;
        $num = fn ($v, $min, $max, $fallback) => is_numeric($v) ? max($min, min($max, (float) $v)) : $fallback;
        $bool = fn ($v, $fallback) => $v === null ? $fallback : filter_var($v, FILTER_VALIDATE_BOOLEAN);
        $text = fn ($v, $max) => is_string($v) ? mb_substr(trim($v), 0, $max) : '';

        $page = (array) ($in['page'] ?? []);
        $header = (array) ($in['header'] ?? []);
        $table = (array) ($in['table'] ?? []);
        $footer = (array) ($in['footer'] ?? []);

        $known = collect($columns)->keyBy('key');
        $saved = collect($table['columns'] ?? [])->filter(fn ($c) => is_array($c) && $known->has($c['key'] ?? null))->unique('key');
        // The columns of the report in the order the design gives; any column the design does not know comes last, shown.
        $ordered = $saved->map(fn ($c) => ['key' => $c['key'], 'label' => $text($c['label'] ?? '', 60) ?: $known[$c['key']]['label'], 'visible' => $bool($c['visible'] ?? true, true),
            'width' => $num($c['width'] ?? 0, 0, 80, 0), 'align' => in_array($c['align'] ?? null, ['right', 'center', 'left'], true) ? $c['align'] : 'right'])->values()->all();
        foreach ($known->keys()->diff(array_column($ordered, 'key')) as $key) {
            $ordered[] = $this->columnSettings([$known[$key]])[0];
        }
        if (! collect($ordered)->contains('visible', true) && $ordered) {
            $ordered[0]['visible'] = true;
        }

        return [
            'mode' => 'report',
            'page' => ['orientation' => ($page['orientation'] ?? '') === 'landscape' ? 'landscape' : 'portrait', 'size' => ($page['size'] ?? '') === 'A3' ? 'A3' : 'A4',
                'margin' => $num($page['margin'] ?? null, 5, 30, $d['page']['margin']), 'font_size' => $num($page['font_size'] ?? null, 7, 14, $d['page']['font_size'])],
            'header' => ['show_logo' => $bool($header['show_logo'] ?? null, true), 'show_company' => $bool($header['show_company'] ?? null, true), 'show_tax_number' => $bool($header['show_tax_number'] ?? null, true),
                'show_date' => $bool($header['show_date'] ?? null, true), 'show_subtitle' => $bool($header['show_subtitle'] ?? null, true), 'title' => $text($header['title'] ?? '', 120),
                'title_align' => in_array($header['title_align'] ?? null, ['right', 'center', 'left'], true) ? $header['title_align'] : 'center', 'title_size' => $num($header['title_size'] ?? null, 10, 28, 16)],
            'table' => ['header_bg' => $color($table['header_bg'] ?? null, $d['table']['header_bg']), 'header_color' => $color($table['header_color'] ?? null, $d['table']['header_color']),
                'zebra' => $bool($table['zebra'] ?? null, false), 'total_bg' => $color($table['total_bg'] ?? null, $d['table']['total_bg']),
                'borders' => in_array($table['borders'] ?? null, ['none', 'light', 'full'], true) ? $table['borders'] : 'light', 'columns' => $ordered],
            'footer' => ['text' => $text($footer['text'] ?? '', 300), 'show_page_number' => $bool($footer['show_page_number'] ?? null, true),
                'signatures' => collect((array) ($footer['signatures'] ?? []))->map(fn ($s) => $text($s, 40))->filter()->take(4)->values()->all()],
            'color' => $color($in['color'] ?? null, $d['color']),
        ];
    }

    /** The table as the design wants it: its columns in order, hidden ones out, headings and widths from the design. */
    public function apply(array $table, array $layout): array
    {
        $byKey = collect($table['columns'])->keyBy('key');
        $columns = [];
        foreach ($layout['table']['columns'] ?? [] as $setting) {
            if (! ($setting['visible'] ?? true) || ! $byKey->has($setting['key'])) {
                continue;
            }
            $columns[] = array_merge($byKey[$setting['key']], ['label' => $setting['label'] ?: $byKey[$setting['key']]['label'], 'width' => $setting['width'] ?? 0, 'align' => $setting['align'] ?? 'right']);
        }
        foreach ($byKey->except(array_column($layout['table']['columns'] ?? [], 'key')) as $c) {
            $columns[] = $c + ['width' => 0, 'align' => ($c['type'] ?? 'text') === 'text' ? 'right' : 'left'];
        }

        return array_merge($table, ['columns' => $columns ?: $table['columns']]);
    }

    /** The PDF of a table with a design. */
    public function pdf(array $table, PrintTemplate $template): string
    {
        $layout = $this->sanitize((array) $template->layout_data, $table['columns']);
        $company = app(TenantManager::class)->getCompany() ?? Company::first();
        $logo = $layout['header']['show_logo'] && $company?->logoPath() ? Storage::disk('public')->path($company->logoPath()) : null;
        $page = $layout['page'];

        return $this->pdf->render('pdf.report-custom', [
            'table' => $this->apply($table, $layout), 'layout' => $layout, 'companyName' => $company?->name, 'taxNumber' => $company?->tax_number, 'logo' => $logo,
        ], [], $layout['header']['title'] ?: $table['title'], [
            'format' => $page['size'].($page['orientation'] === 'landscape' ? '-L' : ''),
            'margin_left' => $page['margin'], 'margin_right' => $page['margin'], 'margin_top' => $page['margin'], 'margin_bottom' => $page['margin'] + 2,
        ]);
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
            default => [],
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
