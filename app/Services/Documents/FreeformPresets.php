<?php

namespace App\Services\Documents;

/**
 * Starting layouts for the free-form designer, one per document kind. They
 * are ordinary layouts: every element can be moved, resized, restyled or
 * deleted. Also used to print a kind the company has not designed yet
 * (sales orders and vouchers have no built-in quick layout).
 */
class FreeformPresets
{
    protected int $n = 0;

    public static function for(string $kind): array
    {
        return match (true) {
            TemplateExtras::has($kind) => (new self)->extra($kind),
            TemplateData::isVoucher($kind) => (new self)->voucher($kind),
            $kind === 'journal' => (new self)->journal(),
            default => (new self)->document($kind),
        };
    }

    /** Accent colour of the starting layouts (editable in the designer like any other colour). */
    protected const ACCENT = '#1e3a5f';

    protected const SOFT = '#f1f5f9';

    protected const MUTED = '#475569';

    protected function document(string $kind): array
    {
        $meta = match ($kind) {
            'invoice' => "رقم الفاتورة: {{doc.number}}\nتاريخ الإصدار: {{doc.date}}  {{doc.time}}\nتاريخ التوريد: {{doc.supply_date}}\nالتاريخ الهجري: {{doc.hijri_date}}\nالدفع: {{doc.payment_type}} — {{doc.payment_method}}",
            'quotation' => "رقم العرض: {{doc.number}}\nالتاريخ: {{doc.date}}\nالتاريخ الهجري: {{doc.hijri_date}}\nصالح حتى: {{doc.valid_until}}",
            'sales_order', 'purchase_order' => "رقم الأمر: {{doc.number}}\nالتاريخ: {{doc.date}}\nالتاريخ الهجري: {{doc.hijri_date}}\nتاريخ التسليم: {{doc.delivery_date}}",
            'purchase_invoice' => "رقم الفاتورة: {{doc.number}}\nفاتورة المورد: {{doc.supplier_invoice}}\nالتاريخ: {{doc.date}}\nالاستحقاق: {{doc.due_date}}\nالدفع: {{doc.payment_method}}",
            'work_order' => "رقم الأمر: {{doc.number}}\nالموعد: {{doc.appointment}}\nالفني: {{doc.technician}}\nالحالة: {{doc.status}}\nالعمل: {{doc.subject}}",
            'booking' => "رقم الحجز: {{doc.number}}\nالموعد: {{doc.appointment}}\nالمختص: {{doc.resource}}\nالحالة: {{doc.status}}\nالعربون: {{doc.deposit}}",
            default => "رقم الإشعار: {{doc.number}}\nالتاريخ: {{doc.date}}\nالفاتورة الأصلية: {{doc.original_number}}\nالسبب: {{doc.reason}}",
        };
        $withQr = in_array($kind, ['invoice', 'credit_note', 'debit_note'], true);
        $white = ['color' => '#ffffff', 'bold' => true];

        $elements = [
            // Header: company on the right, logo on the left, a coloured title band under both.
            $this->box(0, 0, 210, 3, ['bg' => self::ACCENT]),
            $this->text(80, 9, 120, 9, '{{company.name}}', ['size' => 15, 'bold' => true, 'color' => self::ACCENT]),
            $this->text(80, 18, 120, 18, "الرقم الضريبي: {{company.vat}}     السجل التجاري: {{company.cr}}\n{{company.address}}\nهاتف: {{company.phone}}     {{company.email}}",
                ['size' => 8.5, 'valign' => 'top', 'color' => self::MUTED, 'line_height' => 1.5]),
            ['type' => 'image', 'name' => 'الشعار', 'x' => 10, 'y' => 8, 'w' => 55, 'h' => 30, 'src' => 'logo', 'fit' => 'contain'],
            $this->box(10, 41, 190, 12, ['bg' => self::ACCENT, 'radius' => 1.5]),
            $this->text(105, 41, 92, 12, '{{doc.title}}', ['size' => 15] + $white),
            $this->text(13, 41, 92, 12, '{{doc.title_en}}', ['size' => 12, 'align' => 'left', 'dir' => 'ltr'] + $white),

            // Customer card (right) and document details (left).
            $this->box(76, 57, 124, 36, ['border_width' => 0.3, 'border_color' => '#cbd5e1', 'radius' => 1.5]),
            $this->text(79, 58, 118, 6, match ($kind) {
                'quotation' => 'مقدّم إلى', 'purchase_invoice', 'purchase_order' => 'المورد', default => 'العميل'
            }, ['size' => 8, 'bold' => true, 'color' => self::ACCENT]),
            $this->text(79, 64, 118, 7, '{{party.name}}', ['size' => 10.5, 'bold' => true]),
            $this->text(79, 71, 118, 21, "الرقم الضريبي: {{party.vat}}     رقم العميل: {{party.code}}\nالجوال: {{party.phone}}\nالعنوان الوطني: {{party.national_address}}",
                ['size' => 8.5, 'valign' => 'top', 'line_height' => 1.55, 'color' => '#334155']),
            $this->box(10, 57, 63, 36, ['bg' => self::SOFT, 'radius' => 1.5]),
            $this->text(12, 59, 59, 32, $meta, ['size' => 8.5, 'valign' => 'top', 'line_height' => 1.7]),

            $this->table(10, 97, 190, 120),

            // Last page: amount in words, notes, QR and totals.
            ...$this->totals(10, 221),
            $this->text(95, 221, $withQr ? 65 : 105, 16, "المبلغ كتابةً:\n{{totals.words}}",
                ['size' => 8.5, 'bold' => true, 'valign' => 'top', 'bg' => self::SOFT, 'radius' => 1.5, 'padding' => 2, 'line_height' => 1.5], 'last'),
            $this->text(95, 239, $withQr ? 65 : 105, 15, 'ملاحظات: {{doc.notes}}', ['size' => 8, 'valign' => 'top', 'color' => self::MUTED, 'padding' => 2], 'last'),
        ];
        if ($withQr) {
            $elements[] = ['type' => 'qr', 'name' => 'رمز QR', 'x' => 166, 'y' => 220, 'w' => 34, 'h' => 34, 'pages' => 'last'];
        }
        $signature = ['size' => 9, 'align' => 'center', 'color' => self::MUTED, 'border_width' => 0.3, 'border_style' => 'dotted', 'border_color' => '#94a3b8',
            'border_sides' => ['top' => true, 'right' => false, 'bottom' => false, 'left' => false]];
        array_push($elements,
            $this->text(145, 270, 55, 8, 'المستلم', $signature, 'last'),
            $this->text(77.5, 270, 55, 8, 'المحاسب', $signature, 'last'),
            $this->text(10, 270, 55, 8, 'الختم والتوقيع', $signature, 'last'),
            $this->line(10, 284, 190),
            $this->text(55, 285, 145, 6, '{{company.name}} — {{company.phone}} — {{company.email}}', ['size' => 7.5, 'color' => self::MUTED]),
            $this->text(10, 285, 45, 6, 'صفحة {{page.number}} من {{page.total}}', ['size' => 7.5, 'align' => 'left', 'color' => self::MUTED]),
            $this->box(0, 294, 210, 3, ['bg' => self::ACCENT]),
        );

        return $this->layout('A4', $elements);
    }

    /** A kind described by a spec: the document layout with its own details, table columns, total rows and signatures. */
    protected function extra(string $kind): array
    {
        $spec = TemplateExtras::SPECS[$kind];
        $preset = $spec['preset'];
        if (! empty($preset['thermal'])) {
            return $this->thermal($kind);
        }
        if (($preset['sheet'] ?? null) === 'billing') {
            return $this->billingSheet($kind);
        }
        $white = ['color' => '#ffffff', 'bold' => true];
        $withTable = (bool) $preset['table'];
        $rows = $preset['totals'];
        // With a table the totals close the last page above the signatures; without one they are the body.
        $totalsHeight = count($rows) * 6.6 + 3;
        $totalsY = $withTable ? 266 - $totalsHeight : 101;
        $pages = $withTable ? 'last' : 'all';

        $elements = [
            $this->box(0, 0, 210, 3, ['bg' => self::ACCENT]),
            $this->text(80, 9, 120, 9, '{{company.name}}', ['size' => 15, 'bold' => true, 'color' => self::ACCENT]),
            $this->text(80, 18, 120, 18, "الرقم الضريبي: {{company.vat}}     السجل التجاري: {{company.cr}}\n{{company.address}}\nهاتف: {{company.phone}}     {{company.email}}",
                ['size' => 8.5, 'valign' => 'top', 'color' => self::MUTED, 'line_height' => 1.5]),
            ['type' => 'image', 'name' => 'الشعار', 'x' => 10, 'y' => 8, 'w' => 55, 'h' => 30, 'src' => 'logo', 'fit' => 'contain'],
            $this->box(10, 41, 190, 12, ['bg' => self::ACCENT, 'radius' => 1.5]),
            $this->text(105, 41, 92, 12, '{{doc.title}}', ['size' => 15] + $white),
            $this->text(13, 41, 92, 12, '{{doc.title_en}}', ['size' => 12, 'align' => 'left', 'dir' => 'ltr'] + $white),

            $this->box(76, 57, 124, 36, ['border_width' => 0.3, 'border_color' => '#cbd5e1', 'radius' => 1.5]),
            $this->text(79, 58, 118, 6, $spec['party'], ['size' => 8, 'bold' => true, 'color' => self::ACCENT]),
            $this->text(79, 64, 118, 7, '{{party.name}}', ['size' => 10.5, 'bold' => true]),
            $this->text(79, 71, 118, 21, $preset['party_lines'], ['size' => 8.5, 'valign' => 'top', 'line_height' => 1.55, 'color' => '#334155']),
            $this->box(10, 57, 63, 36, ['bg' => self::SOFT, 'radius' => 1.5]),
            $this->text(12, 59, 59, 32, $preset['meta'], ['size' => 8.5, 'valign' => 'top', 'line_height' => 1.7]),
        ];
        if ($withTable) {
            $known = array_column(TemplateData::columns($kind), null, 'key');
            $elements[] = $this->base('table', 'جدول البنود', 10, 97, 190, $totalsY - 4 - 97, ['size' => 8, 'border_width' => 0.3, 'border_color' => '#cbd5e1']) + [
                'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $known[$c[0]]['label'], 'label_en' => $known[$c[0]]['label_en'], 'width' => $c[1],
                    'align' => $known[$c[0]]['align']], $preset['table']),
                'header_height' => 10, 'row_height' => 9, 'header_bg' => self::ACCENT, 'header_color' => '#ffffff', 'header_size' => 7.5,
                'grid_color' => '#e2e8f0', 'grid_width' => 0.2, 'row_lines' => true, 'col_lines' => true, 'stripe' => '#f8fafc',
            ];
        }
        array_push($elements, ...$this->totalRows(10, $totalsY, $rows, $pages));
        $qr = ! empty($preset['qr']);
        $words = $preset['words'] ?? true;   // a document without an amount has nothing to spell out
        if ($words) {
            $elements[] = $this->text(95, $totalsY, $qr ? 65 : 105, 16, "المبلغ كتابةً:\n{{totals.words}}",
                ['size' => 8.5, 'bold' => true, 'valign' => 'top', 'bg' => self::SOFT, 'radius' => 1.5, 'padding' => 2, 'line_height' => 1.5], $pages);
        }
        $elements[] = $this->text(95, $totalsY + ($words ? 18 : 0), $qr ? 65 : 105, 15, 'ملاحظات: {{doc.notes}}', ['size' => 8, 'valign' => 'top', 'color' => self::MUTED, 'padding' => 2], $pages);
        if ($qr) {
            $elements[] = ['type' => 'qr', 'name' => 'رمز QR', 'x' => 166, 'y' => $totalsY - 1, 'w' => 34, 'h' => 34, 'pages' => $pages];
        }
        $signature = ['size' => 9, 'align' => 'center', 'color' => self::MUTED, 'border_width' => 0.3, 'border_style' => 'dotted', 'border_color' => '#94a3b8',
            'border_sides' => ['top' => true, 'right' => false, 'bottom' => false, 'left' => false]];
        foreach ([145, 77.5, 10] as $i => $x) {
            $elements[] = $this->text($x, 273, 55, 8, $preset['signatures'][$i] ?? '', $signature, $pages);
        }
        array_push($elements,
            $this->line(10, 284, 190),
            $this->text(55, 285, 145, 6, '{{company.name}} — {{company.phone}} — {{company.email}}', ['size' => 7.5, 'color' => self::MUTED]),
            $this->text(10, 285, 45, 6, 'صفحة {{page.number}} من {{page.total}}', ['size' => 7.5, 'align' => 'left', 'color' => self::MUTED]),
            $this->box(0, 294, 210, 3, ['bg' => self::ACCENT]),
        );

        return $this->layout('A4', $elements);
    }

    /**
     * The progress billing as owners ask for it, across an A4 page: both parties above, the bill of quantities with
     * previous / current / to-date quantities and values, the two project managers signing every page, and a closing
     * page with the summary by section and the amounts due.
     */
    protected function billingSheet(string $kind): array
    {
        $preset = TemplateExtras::SPECS[$kind]['preset'];
        $known = array_column(TemplateData::columns($kind), null, 'key');
        $labels = ['code' => 'الرقم', 'description' => 'البند', 'contract_quantity' => 'الكمية', 'unit_price' => 'السعر الإفرادي', 'previous_quantity' => 'الكمية السابقة',
            'current_quantity' => 'الكمية الحالية', 'cumulative_quantity' => 'الكمية الإجمالية', 'total' => 'القيمة الحالية', 'cumulative_amount' => 'القيمة الإجمالية'];
        $column = fn (string $key, float $width, ?string $label = null) => ['key' => $key, 'label' => $label ?? $labels[$key] ?? $known[$key]['label'], 'label_en' => '', 'width' => $width,
            'align' => $key === 'description' ? 'right' : 'center'];
        $grid = ['header_bg' => '#d9dce1', 'header_color' => '#000000', 'header_size' => 8, 'grid_color' => '#000000', 'grid_width' => 0.2, 'row_lines' => true, 'col_lines' => true,
            'stripe' => null, 'total_bg' => '#d9dce1'];
        $center = ['align' => 'center', 'size' => 9];
        $cell = ['size' => 8.5, 'border_width' => 0.2, 'border_color' => '#000000', 'padding' => 1];

        $elements = [
            // Both parties: the contractor (the company) at the right, the owner at the left.
            ['type' => 'image', 'name' => 'الشعار', 'x' => 252, 'y' => 5, 'w' => 35, 'h' => 15, 'src' => 'logo', 'fit' => 'contain'],
            $this->text(217, 21, 70, 5, 'VAT NO. : {{company.vat}}', ['size' => 8, 'align' => 'right', 'dir' => 'ltr']),
            $this->text(10, 7, 80, 9, '{{party.name}}', ['size' => 11, 'bold' => true, 'align' => 'left']),
            $this->text(10, 21, 70, 5, 'VAT NO. : {{party.vat}}', ['size' => 8, 'align' => 'left', 'dir' => 'ltr']),
            $this->text(98, 8, 100, 6, 'المستخلص {{doc.final_title}} رقم ( {{doc.sequence}} )', ['size' => 11, 'bold' => true, 'align' => 'center']),
            $this->text(98, 15, 100, 5, 'عن الفترة من {{doc.period_from}} م وحتى تاريخ {{doc.period_to}} م', $center),
            $this->text(98, 20.5, 100, 5, 'الموافق من {{doc.period_from_hijri}} وحتى تاريخ {{doc.period_to_hijri}}', $center),
            $this->text(10, 27, 277, 6, 'مشروع {{doc.project}}', ['size' => 9.5, 'bold' => true]),

            $this->base('table', 'جدول الكميات', 10, 34, 277, 138, ['size' => 7.5, 'border_width' => 0.4, 'border_color' => '#000000'], 'all')
                + ['columns' => array_map(fn ($c) => $column($c[0], $c[1]), $preset['table']), 'header_height' => 12, 'row_height' => 9] + $grid,

            $this->text(207, 177, 80, 12, "مدير المشروع\n({{company.name}})", ['size' => 9, 'bold' => true, 'align' => 'center', 'valign' => 'top', 'line_height' => 1.5]),
            $this->text(10, 177, 80, 12, "مدير المشروع\n({{party.name}})", ['size' => 9, 'bold' => true, 'align' => 'center', 'valign' => 'top', 'line_height' => 1.5]),
            $this->text(118, 202, 60, 5, 'صفحة رقم {{page.number}} - {{page.total}}', ['size' => 7.5, 'align' => 'center', 'color' => self::MUTED]),

            // The closing page: summary by section, then the amounts due.
            $this->base('table', 'ملخص البنود', 10, 34, 277, 85, ['size' => 8.5, 'border_width' => 0.4, 'border_color' => '#000000'], 'summary')
                + ['columns' => [$column('index', 5, 'م'), $column('description', 40, 'البيان'), $column('contract_total', 14, 'القيمة بالعقد'), $column('previous_amount', 14, 'المنفذ سابقاً'),
                    $column('total', 14, 'المنفذ حالياً'), $column('cumulative_amount', 14, 'الإجمالي الكلي')], 'header_height' => 8, 'row_height' => 5.5] + $grid,
        ];
        $facts = [
            ['رقم العقد', '{{doc.contract_number}}', 'نسبة التنفيذ الكلية', '{{totals.progress}}'],
            ['تاريخ بدء المشروع', '{{doc.project_start}}', 'التاريخ المحدد لانتهاء المشروع', '{{doc.project_end}}'],
            ['قيمة المشروع', '{{totals.contract}}', 'قيمة الأعمال المنفذة حتى تاريخه', '{{totals.cumulative}}'],
            ['خصم قيمة الأعمال المنفذة السابقة', '{{totals.previous}}', 'قيمة الأعمال المنفذة خلال الفترة', '{{totals.current}}'],
            ['استرداد الدفعة المقدمة', '{{totals.advance_recovery}}', 'المحتجزات', '{{totals.retention}}'],
            ['الحسومات', '{{totals.deductions}}', 'ضريبة القيمة المضافة ({{totals.vat_rate}})', '{{totals.vat}}'],
        ];
        foreach ($facts as $i => [$a, $av, $b, $bv]) {
            $y = 121 + $i * 6;
            array_push($elements,
                $this->text(222, $y, 65, 6, $a, $cell + ['bg' => '#eef0f3', 'bold' => true], 'summary'), $this->text(150, $y, 72, 6, $av, $cell + ['align' => 'center', 'dir' => 'ltr'], 'summary'),
                $this->text(85, $y, 65, 6, $b, $cell + ['bg' => '#eef0f3', 'bold' => true], 'summary'), $this->text(10, $y, 75, 6, $bv, $cell + ['align' => 'center', 'dir' => 'ltr'], 'summary'),
            );
        }
        array_push($elements,
            $this->text(222, 157, 65, 7, 'إجمالي المبلغ المستحق للمقاول', $cell + ['bg' => '#d9dce1', 'bold' => true, 'size' => 10], 'summary'),
            $this->text(10, 157, 212, 7, '{{totals.total}} {{totals.currency}}', $cell + ['bg' => '#d9dce1', 'bold' => true, 'size' => 11, 'align' => 'center'], 'summary'),
            $this->text(222, 164, 65, 6, 'المبلغ بالحروف', $cell + ['bg' => '#eef0f3', 'bold' => true], 'summary'),
            $this->text(10, 164, 212, 6, '{{totals.words}}', $cell + ['align' => 'center'], 'summary'),
            $this->text(10, 170, 277, 5, 'الأعمال المنفذة طبقاً لشروط ومواصفات العقد', $cell + ['bg' => '#d9dce1', 'align' => 'center', 'bold' => true], 'summary'),
        );

        return $this->layout('A4', $elements, 'landscape');
    }

    /** A receipt on an 80 mm roll: the shop, the receipt details, the lines, then totals and QR closing the last page. */
    protected function thermal(string $kind): array
    {
        $spec = TemplateExtras::SPECS[$kind];
        $preset = $spec['preset'];
        $known = array_column(TemplateData::columns($kind), null, 'key');
        $rows = $preset['totals'];
        $height = 200;
        $qrSize = empty($preset['qr']) ? 0 : 30;
        $totalsY = $height - 9 - $qrSize - count($rows) * 5 - 2;
        $rule = ['border_width' => 0.2, 'border_style' => 'dashed', 'border_color' => '#64748b'];

        $elements = [
            $this->text(4, 3, 72, 7, '{{company.name}}', ['size' => 12, 'bold' => true, 'align' => 'center']),
            $this->text(4, 10, 72, 11, "الرقم الضريبي: {{company.vat}}\n{{company.address}}\nهاتف: {{company.phone}}", ['size' => 7, 'align' => 'center', 'valign' => 'top', 'line_height' => 1.4]),
            $this->text(4, 22, 72, 6, '{{doc.title}}', ['size' => 9, 'bold' => true, 'align' => 'center'] + $rule + ['border_sides' => ['top' => true, 'right' => false, 'bottom' => true, 'left' => false]]),
            $this->text(4, 29, 72, 15, $preset['meta'], ['size' => 7.5, 'valign' => 'top', 'line_height' => 1.45]),
            $this->base('table', 'جدول البنود', 4, 45, 72, $totalsY - 2 - 45, ['size' => 7.5, 'border_width' => 0]) + [
                'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $known[$c[0]]['label'], 'label_en' => $known[$c[0]]['label_en'], 'width' => $c[1],
                    'align' => $known[$c[0]]['align']], $preset['table']),
                'header_height' => 6, 'row_height' => 5.5, 'header_bg' => '#ffffff', 'header_color' => '#000000', 'header_size' => 7.5,
                'grid_color' => '#94a3b8', 'grid_width' => 0.2, 'row_lines' => true, 'col_lines' => false, 'stripe' => null,
            ],
        ];
        foreach ($rows as $i => $row) {
            $strong = ! empty($row[2]);
            $style = ['size' => $strong ? 10 : 8, 'bold' => $strong];
            $elements[] = $this->text(34, $totalsY + $i * 5, 42, 5, $row[0], $style, 'last');
            $elements[] = $this->text(4, $totalsY + $i * 5, 30, 5, $row[1], $style + ['align' => 'left', 'dir' => 'ltr'], 'last');
        }
        if ($qrSize) {
            $elements[] = ['type' => 'qr', 'name' => 'رمز QR', 'x' => 25, 'y' => $height - 8 - $qrSize, 'w' => $qrSize, 'h' => $qrSize, 'pages' => 'last'];
        }
        $elements[] = $this->text(4, $height - 7, 72, 5, 'شكراً لزيارتكم', ['size' => 7.5, 'align' => 'center', 'color' => self::MUTED], 'last');

        $layout = $this->layout('custom', $elements);
        $layout['page'] += ['width' => 80, 'height' => $height];

        return $layout;
    }

    /** @param  array<int, array{0: string, 1: string, 2?: bool}>  $rows  label, value, strong (the band of the grand total) */
    protected function totalRows(float $x, float $y, array $rows, string $pages = 'last'): array
    {
        $rule = ['border_width' => 0.2, 'border_color' => '#e2e8f0', 'border_sides' => ['top' => false, 'right' => false, 'bottom' => true, 'left' => false]];
        $out = [];
        foreach ($rows as $i => $row) {
            [$label, $value] = $row;
            $strong = ! empty($row[2]);
            $top = $y + $i * 6.6 + ($strong ? 1 : 0);
            $style = $strong ? ['color' => '#ffffff', 'bold' => true, 'size' => 10] : $rule + ['size' => 9];
            if ($strong) {
                $out[] = $this->box($x, $top, 80, 8, ['bg' => self::ACCENT, 'radius' => 1.5], $pages);
            }
            $out[] = $this->text($x + 36, $top, 44, $strong ? 8 : 6.4, $label, $style + ['padding' => 1.5, 'color' => self::MUTED], $pages);
            $out[] = $this->text($x, $top, 36, $strong ? 8 : 6.4, $value, $style + ['align' => 'left', 'dir' => 'ltr', 'bold' => true, 'padding' => 1.5], $pages);
        }

        return $out;
    }

    protected function voucher(string $kind): array
    {
        $party = in_array($kind, ['receipt', 'revenue'], true) ? 'استلمنا من السادة' : 'صرفنا إلى السادة';
        $dotted = ['size' => 11, 'border_width' => 0.3, 'border_style' => 'dotted', 'border_sides' => ['top' => false, 'right' => false, 'bottom' => true, 'left' => false]];

        $elements = [
            $this->text(120, 8, 80, 8, '{{company.name}}', ['size' => 13, 'bold' => true]),
            $this->text(120, 16, 80, 12, "الرقم الضريبي: {{company.vat}}\nهاتف: {{company.phone}}", ['size' => 8, 'valign' => 'top']),
            ['type' => 'image', 'name' => 'الشعار', 'x' => 80, 'y' => 6, 'w' => 50, 'h' => 20, 'src' => 'logo', 'fit' => 'contain'],
            $this->text(10, 8, 60, 7, 'رقم السند: {{doc.number}}', ['size' => 10, 'bold' => true]),
            $this->text(10, 15, 60, 13, "التاريخ: {{doc.date}}\n{{doc.hijri_date}}", ['size' => 9, 'valign' => 'top']),
            $this->text(68, 29, 74, 11, '{{doc.title}}  {{doc.title_en}}', ['size' => 13, 'bold' => true, 'align' => 'center', 'border_width' => 0.5, 'radius' => 2]),
            $this->text(10, 31, 55, 11, '{{totals.total}} {{totals.currency}}', ['size' => 13, 'bold' => true, 'align' => 'center', 'border_width' => 0.5, 'bg' => '#f1f5f9', 'dir' => 'ltr']),
            $this->text(10, 50, 190, 10, $party.': {{party.name}}', $dotted),
            $this->text(10, 63, 190, 10, 'مبلغاً وقدره: {{totals.words}}', $dotted),
            $this->text(10, 76, 190, 10, 'وذلك عن: {{doc.for}}', $dotted),
            $this->text(10, 89, 190, 10, 'طريقة الدفع: {{doc.payment_method}}     البنك / الصندوق: {{doc.bank}}     المرجع: {{doc.reference}}', array_merge($dotted, ['size' => 10])),
            $this->text(10, 102, 190, 8, 'ملاحظات: {{doc.notes}}', ['size' => 9]),
            $this->text(140, 122, 60, 14, "المستلم\n....................", ['size' => 10, 'align' => 'center']),
            $this->text(75, 122, 60, 14, "المحاسب\n....................", ['size' => 10, 'align' => 'center']),
            $this->text(10, 122, 60, 14, "المدير المالي\n....................", ['size' => 10, 'align' => 'center']),
        ];

        return $this->layout('A5', $elements, 'landscape');
    }

    /** Journal voucher: header, entry details, the lines table, debit / credit totals and signatures. */
    protected function journal(): array
    {
        $known = array_column(TemplateData::columns('journal'), null, 'key');
        $cols = [['index', 5], ['account_code', 12], ['account', 25], ['description', 28], ['cost_center', 12], ['debit', 9], ['credit', 9]];
        $signature = ['size' => 9, 'align' => 'center', 'color' => self::MUTED, 'border_width' => 0.3, 'border_style' => 'dotted', 'border_color' => '#94a3b8',
            'border_sides' => ['top' => true, 'right' => false, 'bottom' => false, 'left' => false]];
        $white = ['color' => '#ffffff', 'bold' => true];

        return $this->layout('A4', [
            $this->box(0, 0, 210, 3, ['bg' => self::ACCENT]),
            $this->text(80, 9, 120, 9, '{{company.name}}', ['size' => 15, 'bold' => true, 'color' => self::ACCENT]),
            $this->text(80, 18, 120, 12, "الرقم الضريبي: {{company.vat}}\n{{company.address}}", ['size' => 8.5, 'valign' => 'top', 'color' => self::MUTED, 'line_height' => 1.5]),
            ['type' => 'image', 'name' => 'الشعار', 'x' => 10, 'y' => 8, 'w' => 55, 'h' => 26, 'src' => 'logo', 'fit' => 'contain'],
            $this->box(10, 37, 190, 12, ['bg' => self::ACCENT, 'radius' => 1.5]),
            $this->text(105, 37, 92, 12, '{{doc.title}}', ['size' => 15] + $white),
            $this->text(13, 37, 92, 12, '{{doc.title_en}}', ['size' => 12, 'align' => 'left', 'dir' => 'ltr'] + $white),
            $this->box(10, 53, 190, 22, ['bg' => self::SOFT, 'radius' => 1.5]),
            $this->text(105, 55, 93, 18, "رقم القيد: {{doc.number}}\nالتاريخ: {{doc.date}}   {{doc.hijri_date}}\nالمرجع: {{doc.reference}}", ['size' => 9, 'valign' => 'top', 'line_height' => 1.6]),
            $this->text(12, 55, 93, 18, "البيان: {{doc.description}}\nالفرع: {{doc.branch}}", ['size' => 9, 'valign' => 'top', 'line_height' => 1.6]),
            $this->base('table', 'سطور القيد', 10, 79, 190, 150, ['size' => 8.5, 'border_width' => 0.3, 'border_color' => '#cbd5e1']) + [
                'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $known[$c[0]]['label'], 'label_en' => $known[$c[0]]['label_en'], 'width' => $c[1],
                    'align' => $known[$c[0]]['align']], $cols),
                'header_height' => 10, 'row_height' => 9, 'header_bg' => self::ACCENT, 'header_color' => '#ffffff', 'header_size' => 8,
                'grid_color' => '#e2e8f0', 'grid_width' => 0.2, 'row_lines' => true, 'col_lines' => true, 'stripe' => '#f8fafc',
            ],
            $this->box(10, 233, 190, 9, ['bg' => self::ACCENT, 'radius' => 1.5], 'last'),
            $this->text(60, 233, 138, 9, 'الإجمالي — مدين: {{totals.debit}}     دائن: {{totals.credit}}', ['size' => 10, 'align' => 'center'] + $white, 'last'),
            $this->text(10, 245, 190, 8, 'المبلغ كتابةً: {{totals.words}}', ['size' => 9, 'bold' => true], 'last'),
            $this->text(145, 266, 55, 8, 'إعداد', $signature, 'last'),
            $this->text(77.5, 266, 55, 8, 'مراجعة', $signature, 'last'),
            $this->text(10, 266, 55, 8, 'اعتماد', $signature, 'last'),
            $this->text(10, 285, 45, 6, 'صفحة {{page.number}} من {{page.total}}', ['size' => 7.5, 'align' => 'left', 'color' => self::MUTED]),
            $this->box(0, 294, 210, 3, ['bg' => self::ACCENT]),
        ]);
    }

    /** @return array[] label/value rows on the left (RTL: the end) of the page, the grand total on a coloured band */
    protected function totals(float $x, float $y): array
    {
        $rows = [
            ['المجموع قبل الخصم', '{{totals.gross}}', false],
            ['الخصم', '{{totals.discount}}', false],
            ['الإجمالي بعد الخصم', '{{totals.net}}', false],
            ['ضريبة القيمة المضافة {{totals.vat_rate}}', '{{totals.vat}}', false],
            ['الإجمالي شامل الضريبة', '{{totals.total}} {{totals.currency}}', true],
        ];
        $rule = ['border_width' => 0.2, 'border_color' => '#e2e8f0', 'border_sides' => ['top' => false, 'right' => false, 'bottom' => true, 'left' => false]];
        $out = [];
        foreach ($rows as $i => [$label, $value, $strong]) {
            $top = $y + $i * 6.6 + ($strong ? 1 : 0);
            $style = $strong ? ['bg' => self::ACCENT, 'color' => '#ffffff', 'bold' => true, 'size' => 10] : $rule + ['size' => 9];
            if ($strong) {
                $out[] = $this->box($x, $top, 80, 8, ['bg' => self::ACCENT, 'radius' => 1.5], 'last');
                unset($style['bg']);
            }
            $out[] = $this->text($x + 36, $top, 44, $strong ? 8 : 6.4, $label, $style + ['padding' => 1.5, 'color' => self::MUTED], 'last');
            $out[] = $this->text($x, $top, 36, $strong ? 8 : 6.4, $value, $style + ['align' => 'left', 'dir' => 'ltr', 'bold' => true, 'padding' => 1.5], 'last');
        }

        return $out;
    }

    protected function table(float $x, float $y, float $w, float $h): array
    {
        $cols = [['index', 5], ['name_description', 37], ['unit', 8], ['quantity', 8], ['unit_price', 11], ['discount', 9], ['tax_rate', 7], ['tax_amount', 11],
            ['total', 13]];
        $known = array_column(TemplateData::columns(), null, 'key');

        return $this->base('table', 'جدول الأصناف', $x, $y, $w, $h, ['size' => 8.5, 'border_width' => 0.3, 'border_color' => '#cbd5e1']) + [
            'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $known[$c[0]]['label'], 'label_en' => $known[$c[0]]['label_en'], 'width' => $c[1],
                'align' => $known[$c[0]]['align']], $cols),
            'header_height' => 10, 'row_height' => 9, 'header_bg' => self::ACCENT, 'header_color' => '#ffffff', 'header_size' => 8,
            'grid_color' => '#e2e8f0', 'grid_width' => 0.2, 'row_lines' => true, 'col_lines' => false, 'stripe' => '#f8fafc',
        ];
    }

    protected function text(float $x, float $y, float $w, float $h, string $content, array $style = [], string $pages = 'all'): array
    {
        $name = mb_substr(preg_replace('/\s+/u', ' ', $content), 0, 30);

        return $this->base('text', $name, $x, $y, $w, $h, $style, $pages) + ['content' => $content];
    }

    protected function box(float $x, float $y, float $w, float $h, array $style, string $pages = 'all'): array
    {
        return $this->base('box', 'مستطيل', $x, $y, $w, $h, $style, $pages);
    }

    protected function line(float $x, float $y, float $w): array
    {
        return $this->base('line', 'خط', $x, $y - 1, $w, 2, ['border_width' => 0.3, 'border_color' => '#cbd5e1']) + ['orientation' => 'h'];
    }

    protected function base(string $type, string $name, float $x, float $y, float $w, float $h, array $style = [], string $pages = 'all'): array
    {
        return ['id' => 'p'.(++$this->n), 'type' => $type, 'name' => $name, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'pages' => $pages, 'style' => $style];
    }

    protected function layout(string $size, array $elements, string $orientation = 'portrait'): array
    {
        return ['page' => ['size' => $size, 'orientation' => $orientation, 'font' => 'xbriyaz', 'background' => ['src' => null, 'print' => false, 'opacity' => 0.35]],
            'grid' => 1, 'elements' => $elements];
    }
}
