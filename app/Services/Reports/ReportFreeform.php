<?php

namespace App\Services\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Services\ActiveBranch;
use App\Services\Documents\TemplateData;

/**
 * A report in the free-form designer (the one documents use): its fields, its columns and its rows in the shape
 * FreeformLayout / FreeformRenderer take, and the layout a new free design starts from. The table of the report is
 * the items table of the design: it flows over as many pages as it needs, with the rest of the design repeated.
 */
class ReportFreeform
{
    protected const ACCENT = '#1e3a5f';

    protected const MUTED = '#475569';

    /** Money as the big accounting packages print it: thousands separated, a negative in brackets, a dash for nothing. */
    public static function money($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $n = round((float) $value, 2);
        if ($n == 0.0) {
            return '-';
        }

        return $n < 0 ? '('.number_format(-$n, 2).')' : number_format($n, 2);
    }

    /** @param array<int, array{key: string, label: string, type?: string}> $columns the report's own columns */
    public static function columns(array $columns): array
    {
        return array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'label_en' => '', 'align' => ($c['type'] ?? 'text') === 'text' ? 'right' : 'center'], $columns);
    }

    /** What the designer offers for this report: fields to place and columns of its table. */
    public function catalogue(string $key, array $columns): array
    {
        $groups = [
            'company' => ['الشركة', [
                ['company.name', 'اسم الشركة'], ['company.vat', 'الرقم الضريبي'], ['company.cr', 'السجل التجاري'], ['company.phone', 'الهاتف'],
                ['company.email', 'البريد'], ['company.address', 'العنوان الكامل'], ['company.city', 'المدينة'],
            ]],
            'report' => ['التقرير', [
                ['report.title', 'عنوان التقرير'], ['report.subtitle', 'الفترة وشروط التقرير'], ['report.printed_at', 'تاريخ ووقت الطباعة'],
                ['report.printed_date', 'تاريخ الطباعة'], ['report.printed_by', 'طُبع بواسطة'], ['report.branch', 'الفرع'], ['report.rows', 'عدد الأسطر'],
                ['page.number', 'رقم الصفحة'], ['page.total', 'عدد الصفحات'],
            ]],
        ];

        return [
            'kind' => ReportTemplates::type($key),
            'label' => ReportTemplates::TITLES[$key] ?? $key,
            'has_items' => true,
            'is_report' => true,
            'groups' => collect($groups)->map(fn ($g, $k) => ['key' => $k, 'label' => $g[0], 'fields' => array_map(fn ($f) => ['key' => $f[0], 'label' => $f[1]], $g[1])])->values()->all(),
            'columns' => self::columns($columns),
        ];
    }

    /**
     * The report as the renderer reads a document: fields, and one item per row with every cell already text.
     * A total / heading row of the report carries "_bold".
     *
     * @return array{fields: array<string, string>, items: array<int, array<string, mixed>>, qr: null}
     */
    public function data(array $table, Company $company): array
    {
        $bold = array_flip($table['bold'] ?? []);
        $items = [];
        foreach (array_values($table['rows']) as $i => $row) {
            $item = ['_bold' => isset($bold[$i])];
            foreach ($table['columns'] as $c) {
                $v = $row[$c['key']] ?? null;
                $item[$c['key']] = match ($c['type'] ?? 'text') {
                    'money' => self::money($v),
                    'number' => $v === null || $v === '' ? '' : (is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 2), '0'), '.') : (string) $v),
                    default => $v === null ? '' : (string) $v,
                };
            }
            $items[] = $item;
        }
        $user = auth()->user();
        $branch = rescue(fn () => app(ActiveBranch::class)->id(), null, false);

        $fields = app(TemplateData::class)->companyFields($company) + [
            'report.title' => $table['title'] ?? '',
            'report.subtitle' => $table['subtitle'] ?? '',
            'report.printed_at' => now()->format('Y-m-d H:i'),
            'report.printed_date' => now()->format('Y-m-d'),
            'report.printed_by' => $user?->name ?? '',
            'report.branch' => $branch ? (string) (Branch::find($branch)?->name_ar ?? '') : 'كل الفروع',
            'report.rows' => (string) count($items),
        ];

        return ['fields' => array_map(fn ($v) => $v === null ? '' : (string) $v, $fields), 'items' => $items, 'qr' => null];
    }

    /**
     * The layout a new free design of a report starts from: the company and the report's name at the top the way
     * financial statements are headed, the table over the page, and a footer with who printed it and the page number.
     * A report of many columns starts on a landscape page.
     */
    public function preset(string $key, array $columns): array
    {
        $landscape = count($columns) > 7;
        [$pw, $ph] = $landscape ? [297, 210] : [210, 297];
        $m = 10;
        $w = $pw - 2 * $m;
        $n = 0;
        $el = function (string $type, string $name, float $x, float $y, float $ew, float $eh, array $style = [], array $extra = []) use (&$n) {
            return ['id' => 'r'.(++$n), 'type' => $type, 'name' => $name, 'x' => $x, 'y' => $y, 'w' => $ew, 'h' => $eh, 'pages' => 'all', 'style' => $style] + $extra;
        };
        $rule = fn (float $y, float $width, string $color) => $el('line', 'خط', $m, $y, $w, 1, ['border_width' => $width, 'border_color' => $color], ['orientation' => 'h']);

        // Text columns get more room than amounts.
        $weights = array_map(fn ($c) => ($c['type'] ?? 'text') === 'text' ? (in_array($c['key'], ['code', 'date', 'number', 'reference'], true) ? 12 : 24) : 13, $columns);
        $tableTop = 46;
        $tableBottom = $ph - 18;

        return [
            'page' => ['size' => 'A4', 'orientation' => $landscape ? 'landscape' : 'portrait', 'font' => 'xbriyaz', 'background' => ['src' => null, 'print' => false, 'opacity' => 0.35]],
            'grid' => 1,
            'elements' => [
                // Headed the way financial statements are: the company, the report and its period centred over the page.
                $el('text', 'اسم الشركة', $m + 50, 6, $w - 100, 8, ['size' => 13, 'bold' => true, 'align' => 'center', 'color' => self::ACCENT], ['content' => '{{company.name}}']),
                $el('text', 'عنوان التقرير', $m + 50, 14, $w - 100, 8, ['size' => 15, 'bold' => true, 'align' => 'center', 'color' => '#0f172a'], ['content' => '{{report.title}}']),
                $el('text', 'الفترة', $m + 50, 22, $w - 100, 6, ['size' => 9, 'align' => 'center', 'color' => self::MUTED], ['content' => '{{report.subtitle}}']),
                $el('text', 'بيانات الشركة', $pw - $m - 48, 8, 48, 18, ['size' => 7.5, 'valign' => 'top', 'color' => self::MUTED, 'line_height' => 1.5], ['content' => "الرقم الضريبي: {{company.vat}}\n{{company.address}}"]),
                $el('image', 'الشعار', $m, 7, 45, 20, [], ['src' => 'logo', 'fit' => 'contain']),
                $rule(30, 0.6, self::ACCENT),
                $rule(31.2, 0.2, self::ACCENT),
                $el('text', 'الفرع', $pw - $m - 90, 34, 90, 6, ['size' => 8.5, 'color' => self::MUTED], ['content' => 'الفرع: {{report.branch}}']),
                $el('text', 'تاريخ الطباعة', $m, 34, 90, 6, ['size' => 8.5, 'align' => 'left', 'color' => self::MUTED], ['content' => 'تاريخ الطباعة: {{report.printed_at}}']),
                $el('table', 'جدول التقرير', $m, $tableTop, $w, $tableBottom - $tableTop, ['size' => 8.5, 'border_width' => 0.3, 'border_color' => '#94a3b8'], [
                    'columns' => array_map(fn ($c, $i) => ['key' => $c['key'], 'label' => $c['label'], 'label_en' => '', 'width' => $weights[$i],
                        'align' => ($c['type'] ?? 'text') === 'text' ? 'right' : 'center'], $columns, array_keys($columns)),
                    'header_height' => 9, 'row_height' => 7, 'header_bg' => self::ACCENT, 'header_color' => '#ffffff', 'header_size' => 8.5,
                    'grid_color' => '#cbd5e1', 'grid_width' => 0.2, 'row_lines' => true, 'col_lines' => true, 'stripe' => null, 'total_bg' => '#eef2f7',
                ]),
                $rule($ph - 14, 0.2, '#94a3b8'),
                $el('text', 'طُبع بواسطة', $pw - $m - 120, $ph - 12.5, 120, 6, ['size' => 7.5, 'color' => self::MUTED], ['content' => '{{company.name}} — {{report.title}} — طُبع بواسطة {{report.printed_by}}']),
                $el('text', 'رقم الصفحة', $m, $ph - 12.5, 50, 6, ['size' => 7.5, 'align' => 'left', 'color' => self::MUTED], ['content' => 'صفحة {{page.number}} من {{page.total}}']),
            ],
        ];
    }
}
