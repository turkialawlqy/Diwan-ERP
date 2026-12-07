<?php

namespace App\Services\Documents;

use App\Models\DeliveryNote;
use App\Models\GoodsReceipt;
use App\Models\Invoice;
use App\Models\PayrollItem;
use App\Models\PosOrder;
use App\Models\ProductionOrder;
use App\Models\ProgressBilling;
use App\Models\ProgressBillingItem;
use App\Models\ProjectBoqItem;
use App\Models\PurchaseReturn;
use App\Models\SubcontractCertificate;
use App\Models\User;
use App\Support\Hijri;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Document kinds described by a spec instead of hand-written branches in TemplateData: each has its own fields,
 * item columns, totals and starting layout. A new printable document is one entry in SPECS, one line in
 * TemplateData::KINDS and one builder here (plus DocumentSharing::TYPES for its PDF route).
 *
 * spec: title [ar, en] · party (label of the party group) · doc [[key, label]] · totals [[key, label]] ·
 *       columns key => [ar, en, align] · sample [fields, items] ·
 *       preset: meta (text), party_lines (text), table [[column, width %]], totals [[label, value, strong?]],
 *               signatures [3 labels], qr (bool)
 */
class TemplateExtras extends TemplateData
{
    public const SPECS = [
        'billing' => [
            'title' => ['مستخلص أعمال', 'Progress Billing'],
            'party' => 'العميل (المالك)',
            'doc' => [
                ['doc.project', 'المشروع'], ['doc.project_code', 'رمز المشروع'], ['doc.contract_number', 'رقم العقد'], ['doc.sequence', 'تسلسل المستخلص'],
                ['doc.period', 'الفترة'], ['doc.period_from', 'من تاريخ'], ['doc.period_to', 'إلى تاريخ'], ['doc.invoice_number', 'رقم الفاتورة'],
                ['doc.status', 'الحالة'], ['doc.final', 'ختامي / جارٍ'], ['doc.location', 'موقع المشروع'], ['doc.manager', 'مدير المشروع'],
                ['doc.final_title', 'الجاري / الختامي (للعنوان)'], ['doc.period_from_hijri', 'من تاريخ (هجري)'], ['doc.period_to_hijri', 'إلى تاريخ (هجري)'],
                ['doc.project_start', 'تاريخ بدء المشروع'], ['doc.project_end', 'تاريخ انتهاء المشروع'],
            ],
            'totals' => [
                ['totals.contract', 'قيمة العقد'], ['totals.cumulative', 'قيمة الأعمال حتى تاريخه'], ['totals.previous', 'المستخلصات السابقة'],
                ['totals.current', 'قيمة المستخلص الحالي'], ['totals.materials', 'مواد بالموقع'], ['totals.advance_recovery', 'استرداد الدفعة المقدمة'],
                ['totals.retention', 'المحتجزات'], ['totals.deductions', 'الحسميات'], ['totals.net', 'المبلغ الخاضع للضريبة'], ['totals.vat_rate', 'نسبة الضريبة'],
                ['totals.vat', 'ضريبة القيمة المضافة'], ['totals.total', 'صافي المستحق'], ['totals.progress', 'نسبة الإنجاز %'], ['totals.items_count', 'عدد البنود'],
                ['totals.remaining', 'المتبقي من العقد'], ['totals.progress_previous', 'نسبة الإنجاز السابقة %'], ['totals.progress_current', 'نسبة إنجاز الفترة %'],
            ],
            'columns' => [
                'index' => ['م', 'S#', 'center'], 'code' => ['البند', 'Item', 'center'], 'description' => ['الوصف', 'Description', 'right'], 'unit' => ['الوحدة', 'Unit', 'center'],
                'contract_quantity' => ['كمية العقد', 'Contract Qty', 'center'], 'previous_quantity' => ['السابق', 'Previous', 'center'],
                'current_quantity' => ['الحالي', 'Current', 'center'], 'cumulative_quantity' => ['التراكمي', 'To Date', 'center'],
                'unit_price' => ['السعر', 'U. Price', 'center'], 'total' => ['قيمة الحالي', 'Current Amount', 'center'],
                'cumulative_amount' => ['قيمة التراكمي', 'Amount To Date', 'center'], 'percent' => ['الإنجاز %', 'Done %', 'center'],
                'contract_total' => ['السعر الإجمالي', 'Contract Amount', 'center'], 'previous_amount' => ['القيمة السابقة', 'Previous Amount', 'center'],
                'remaining_quantity' => ['الكمية المتبقية', 'Remaining Qty', 'center'], 'remaining_amount' => ['القيمة المتبقية', 'Remaining Amount', 'center'],
            ],
            'sample' => [
                ['doc.number' => 'PRJ-0001-B-003', 'doc.project' => 'مبنى إداري — الرياض', 'doc.project_code' => 'PRJ-0001', 'doc.contract_number' => 'C-2026-14', 'doc.sequence' => '3',
                    'doc.period' => '2026/05/01 — 2026/05/31', 'doc.period_from' => '2026/05/01', 'doc.period_to' => '2026/05/31', 'doc.invoice_number' => 'INV-26-000023',
                    'doc.status' => 'معتمد', 'doc.final' => 'جارٍ', 'doc.location' => 'الرياض', 'doc.manager' => 'م. خالد',
                    'totals.contract' => '100,000.00', 'totals.cumulative' => '45,000.00', 'totals.previous' => '25,000.00', 'totals.current' => '20,000.00', 'totals.materials' => '0.00',
                    'totals.advance_recovery' => '2,000.00', 'totals.retention' => '1,000.00', 'totals.deductions' => '0.00', 'totals.net' => '17,000.00', 'totals.vat_rate' => '15%',
                    'totals.vat' => '2,550.00', 'totals.total' => '19,550.00', 'totals.progress' => '45%', 'totals.items_count' => '2',
                    'totals.remaining' => '55,000.00', 'totals.progress_previous' => '25%', 'totals.progress_current' => '20%', 'doc.final_title' => 'الجاري',
                    'doc.period_from_hijri' => '14 ذو القعدة 1447 هـ', 'doc.period_to_hijri' => '14 ذو الحجة 1447 هـ', 'doc.project_start' => '2026/01/01', 'doc.project_end' => '2026/12/31'],
                [
                    ['_bold' => true, 'index' => '', 'code' => 'A', 'description' => 'أعمال الخرسانة', 'unit' => '', 'contract_quantity' => '', 'unit_price' => '', 'contract_total' => '',
                        'previous_quantity' => '', 'current_quantity' => '', 'cumulative_quantity' => '', 'previous_amount' => '', 'total' => '', 'cumulative_amount' => '',
                        'remaining_quantity' => '', 'remaining_amount' => '', 'percent' => ''],
                    ['index' => '1', 'code' => 'A.1', 'description' => 'خرسانة مسلحة للأساسات', 'unit' => 'م3', 'contract_quantity' => '100', 'unit_price' => '500.00', 'contract_total' => '50,000.00',
                        'previous_quantity' => '30', 'current_quantity' => '20', 'cumulative_quantity' => '50', 'previous_amount' => '15,000.00', 'total' => '10,000.00', 'cumulative_amount' => '25,000.00',
                        'remaining_quantity' => '50', 'remaining_amount' => '25,000.00', 'percent' => '50%'],
                    ['index' => '2', 'code' => 'A.2', 'description' => 'حديد تسليح', 'unit' => 'طن', 'contract_quantity' => '20', 'unit_price' => '2,500.00', 'contract_total' => '50,000.00',
                        'previous_quantity' => '4', 'current_quantity' => '4', 'cumulative_quantity' => '8', 'previous_amount' => '10,000.00', 'total' => '10,000.00', 'cumulative_amount' => '20,000.00',
                        'remaining_quantity' => '12', 'remaining_amount' => '30,000.00', 'percent' => '40%'],
                    ['_bold' => true, 'index' => '', 'code' => '', 'description' => 'الإجمالي', 'unit' => '', 'contract_quantity' => '', 'unit_price' => '', 'contract_total' => '100,000.00',
                        'previous_quantity' => '', 'current_quantity' => '', 'cumulative_quantity' => '', 'previous_amount' => '25,000.00', 'total' => '20,000.00', 'cumulative_amount' => '45,000.00',
                        'remaining_quantity' => '', 'remaining_amount' => '55,000.00', 'percent' => '45%'],
                ],
                // The closing page: one row per section, then the total.
                [
                    ['index' => '1', 'code' => 'A', 'description' => 'أعمال الخرسانة', 'unit' => '', 'contract_quantity' => '', 'unit_price' => '', 'contract_total' => '100,000.00',
                        'previous_quantity' => '', 'current_quantity' => '', 'cumulative_quantity' => '', 'previous_amount' => '25,000.00', 'total' => '20,000.00', 'cumulative_amount' => '45,000.00',
                        'remaining_quantity' => '', 'remaining_amount' => '55,000.00', 'percent' => '45%'],
                    ['_bold' => true, 'index' => '', 'code' => '', 'description' => 'إجمالي ملخص القوائم بدون ضريبة القيمة المضافة', 'unit' => '', 'contract_quantity' => '', 'unit_price' => '', 'contract_total' => '100,000.00',
                        'previous_quantity' => '', 'current_quantity' => '', 'cumulative_quantity' => '', 'previous_amount' => '25,000.00', 'total' => '20,000.00', 'cumulative_amount' => '45,000.00',
                        'remaining_quantity' => '', 'remaining_amount' => '55,000.00', 'percent' => '45%'],
                ],
            ],
            'preset' => [
                'meta' => "رقم المستخلص: {{doc.number}}  (#{{doc.sequence}})\nالتاريخ: {{doc.date}}\nالفترة: {{doc.period}}\nالفاتورة: {{doc.invoice_number}}\nالحالة: {{doc.status}}",
                'party_lines' => "المشروع: {{doc.project}}  ({{doc.project_code}})\nرقم العقد: {{doc.contract_number}}     الرقم الضريبي: {{party.vat}}\nالعنوان: {{party.address}}",
                // The form owners ask for: the whole bill of quantities across the page, then a closing page (summary by section and the amounts due).
                'sheet' => 'billing',
                'table' => [['code', 5], ['description', 25], ['unit', 5], ['contract_quantity', 6], ['unit_price', 7], ['contract_total', 8], ['previous_quantity', 6], ['current_quantity', 6],
                    ['cumulative_quantity', 6], ['previous_amount', 7], ['total', 7], ['cumulative_amount', 7], ['remaining_quantity', 6], ['remaining_amount', 8]],
                'totals' => [
                    ['قيمة الأعمال حتى تاريخه', '{{totals.cumulative}}'], ['المستخلصات السابقة', '{{totals.previous}}'], ['قيمة المستخلص الحالي', '{{totals.current}}'],
                    ['استرداد الدفعة المقدمة', '{{totals.advance_recovery}}'], ['المحتجزات', '{{totals.retention}}'], ['الحسميات', '{{totals.deductions}}'],
                    ['ضريبة القيمة المضافة {{totals.vat_rate}}', '{{totals.vat}}'], ['صافي المستحق', '{{totals.total}} {{totals.currency}}', true],
                ],
                'signatures' => ['مهندس المقاول', 'الاستشاري', 'المالك'],
                'qr' => true,
            ],
        ],
        'sub_certificate' => [
            'title' => ['مستخلص مقاول باطن', 'Subcontractor Certificate'],
            'party' => 'مقاول الباطن',
            'doc' => [
                ['doc.project', 'المشروع'], ['doc.project_code', 'رمز المشروع'], ['doc.subcontract', 'رقم عقد الباطن'], ['doc.scope', 'نطاق العمل'],
                ['doc.supplier_invoice', 'رقم فاتورة المقاول'], ['doc.status', 'الحالة'], ['doc.contract_value', 'قيمة عقد الباطن'],
            ],
            'totals' => [
                ['totals.cumulative', 'قيمة الأعمال حتى تاريخه'], ['totals.previous', 'المستخلصات السابقة'], ['totals.current', 'قيمة المستخلص الحالي'],
                ['totals.advance_recovery', 'استرداد الدفعة المقدمة'], ['totals.retention', 'المحتجزات'], ['totals.deductions', 'الحسميات'],
                ['totals.net', 'المبلغ قبل الضريبة'], ['totals.vat_rate', 'نسبة الضريبة'], ['totals.vat', 'ضريبة القيمة المضافة'], ['totals.total', 'صافي المستحق'],
            ],
            'columns' => [],
            'sample' => [
                ['doc.number' => 'PRJ-0001-SC-01-C-02', 'doc.project' => 'مبنى إداري — الرياض', 'doc.project_code' => 'PRJ-0001', 'doc.subcontract' => 'PRJ-0001-SC-01', 'doc.scope' => 'أعمال الكهرباء',
                    'doc.supplier_invoice' => 'S-7781', 'doc.status' => 'معتمد', 'doc.contract_value' => '30,000.00', 'party.name' => 'مؤسسة الإنارة الحديثة',
                    'totals.cumulative' => '18,000.00', 'totals.previous' => '8,000.00', 'totals.current' => '10,000.00', 'totals.advance_recovery' => '0.00', 'totals.retention' => '1,000.00',
                    'totals.deductions' => '0.00', 'totals.net' => '9,000.00', 'totals.vat_rate' => '15%', 'totals.vat' => '1,350.00', 'totals.total' => '10,350.00'],
                [],
            ],
            'preset' => [
                'meta' => "رقم المستخلص: {{doc.number}}\nالتاريخ: {{doc.date}}\nفاتورة المقاول: {{doc.supplier_invoice}}\nالحالة: {{doc.status}}",
                'party_lines' => "المشروع: {{doc.project}}  ({{doc.project_code}})\nعقد الباطن: {{doc.subcontract}} — {{doc.scope}}\nالرقم الضريبي: {{party.vat}}     الجوال: {{party.phone}}",
                'table' => [],
                'totals' => [
                    ['قيمة الأعمال حتى تاريخه', '{{totals.cumulative}}'], ['المستخلصات السابقة', '{{totals.previous}}'], ['قيمة المستخلص الحالي', '{{totals.current}}'],
                    ['استرداد الدفعة المقدمة', '{{totals.advance_recovery}}'], ['المحتجزات', '{{totals.retention}}'], ['الحسميات', '{{totals.deductions}}'],
                    ['المبلغ قبل الضريبة', '{{totals.net}}'], ['ضريبة القيمة المضافة {{totals.vat_rate}}', '{{totals.vat}}'], ['صافي المستحق', '{{totals.total}} {{totals.currency}}', true],
                ],
                'signatures' => ['مقاول الباطن', 'مهندس المشروع', 'مدير المشروع'],
                'qr' => false,
            ],
        ],
        'goods_receipt' => [
            'title' => ['سند استلام بضاعة', 'Goods Receipt Note'],
            'party' => 'المورد',
            'doc' => [['doc.warehouse', 'المستودع'], ['doc.order_number', 'أمر الشراء'], ['doc.reference', 'إشعار تسليم المورد'], ['doc.status', 'الحالة'], ['doc.branch', 'الفرع']],
            'totals' => [['totals.total', 'إجمالي القيمة'], ['totals.items_count', 'عدد البنود'], ['totals.quantity', 'مجموع الكميات']],
            'columns' => [
                'index' => ['م', 'S#', 'center'], 'sku' => ['رقم الصنف', 'Item No.', 'center'], 'name' => ['الصنف', 'Item', 'right'], 'unit' => ['الوحدة', 'Unit', 'center'],
                'quantity' => ['الكمية', 'Qty.', 'center'], 'invoiced_quantity' => ['المفوتر', 'Invoiced', 'center'], 'returned_quantity' => ['المرتجع', 'Returned', 'center'],
                'batch' => ['التشغيلة', 'Batch', 'center'], 'expiry' => ['الصلاحية', 'Expiry', 'center'], 'serials' => ['الأرقام التسلسلية', 'Serials', 'right'],
                'unit_price' => ['التكلفة', 'U. Cost', 'center'], 'total' => ['القيمة', 'Value', 'center'],
            ],
            'sample' => [
                ['doc.number' => 'GRN-26-000012', 'doc.warehouse' => 'المستودع الرئيسي', 'doc.order_number' => 'PO-26-000031', 'doc.reference' => 'DN-5521', 'doc.status' => 'مستلم',
                    'party.name' => 'مؤسسة التوريدات المتحدة', 'totals.total' => '4,250.00', 'totals.items_count' => '2', 'totals.quantity' => '70'],
                [
                    ['index' => '1', 'sku' => 'PRD-00046', 'name' => 'أسمنت مقاوم', 'unit' => 'كيس', 'quantity' => '50', 'invoiced_quantity' => '0', 'returned_quantity' => '0', 'batch' => 'B-221',
                        'expiry' => '2027/01/31', 'serials' => '', 'unit_price' => '25.00', 'total' => '1,250.00'],
                    ['index' => '2', 'sku' => 'PRD-00012', 'name' => 'حديد تسليح 16 مم', 'unit' => 'طن', 'quantity' => '20', 'invoiced_quantity' => '0', 'returned_quantity' => '0', 'batch' => '',
                        'expiry' => '', 'serials' => '', 'unit_price' => '150.00', 'total' => '3,000.00'],
                ],
            ],
            'preset' => [
                'meta' => "رقم السند: {{doc.number}}\nالتاريخ: {{doc.date}}\nالمستودع: {{doc.warehouse}}\nأمر الشراء: {{doc.order_number}}\nإشعار المورد: {{doc.reference}}",
                'party_lines' => "الرقم الضريبي: {{party.vat}}\nالجوال: {{party.phone}}\nالعنوان: {{party.address}}",
                'table' => [['index', 5], ['sku', 12], ['name', 33], ['unit', 8], ['quantity', 10], ['batch', 12], ['expiry', 10], ['unit_price', 10]],
                'totals' => [['عدد البنود', '{{totals.items_count}}'], ['مجموع الكميات', '{{totals.quantity}}'], ['إجمالي القيمة', '{{totals.total}} {{totals.currency}}', true]],
                'signatures' => ['أمين المستودع', 'المستلم', 'مندوب المورد'],
                'qr' => false,
            ],
        ],
        'purchase_return' => [
            'title' => ['مرتجع مشتريات', 'Purchase Return'],
            'party' => 'المورد',
            'doc' => [['doc.original_number', 'فاتورة المشتريات'], ['doc.supplier_invoice', 'رقم فاتورة المورد'], ['doc.warehouse', 'المستودع'], ['doc.reason', 'السبب'],
                ['doc.settlement', 'التسوية'], ['doc.status', 'الحالة'], ['doc.branch', 'الفرع']],
            'totals' => [['totals.net', 'الإجمالي قبل الضريبة'], ['totals.vat', 'ضريبة القيمة المضافة'], ['totals.total', 'الإجمالي شامل الضريبة'], ['totals.items_count', 'عدد البنود'],
                ['totals.quantity', 'مجموع الكميات']],
            'columns' => [
                'index' => ['م', 'S#', 'center'], 'sku' => ['رقم الصنف', 'Item No.', 'center'], 'name' => ['الصنف', 'Item', 'right'], 'quantity' => ['الكمية', 'Qty.', 'center'],
                'unit_price' => ['السعر', 'U. Price', 'center'], 'net' => ['المجموع', 'Net', 'center'], 'tax_rate' => ['%', 'VAT %', 'center'], 'tax_amount' => ['الضريبة', 'VAT', 'center'],
                'total' => ['الإجمالي', 'Amount', 'center'], 'serials' => ['الأرقام التسلسلية', 'Serials', 'right'],
            ],
            'sample' => [
                ['doc.number' => 'PRT-26-000004', 'doc.original_number' => 'PINV-26-000019', 'doc.supplier_invoice' => 'SUP-5521', 'doc.warehouse' => 'المستودع الرئيسي', 'doc.reason' => 'بضاعة تالفة',
                    'doc.settlement' => 'خصم من رصيد المورد', 'doc.status' => 'مرحّل', 'party.name' => 'مؤسسة التوريدات المتحدة', 'totals.net' => '500.00', 'totals.vat' => '75.00',
                    'totals.total' => '575.00', 'totals.items_count' => '1', 'totals.quantity' => '5'],
                [['index' => '1', 'sku' => 'PRD-00046', 'name' => 'أسمنت مقاوم', 'quantity' => '5', 'unit_price' => '100.00', 'net' => '500.00', 'tax_rate' => '15%', 'tax_amount' => '75.00',
                    'total' => '575.00', 'serials' => '']],
            ],
            'preset' => [
                'meta' => "رقم المرتجع: {{doc.number}}\nالتاريخ: {{doc.date}}\nفاتورة المشتريات: {{doc.original_number}}\nالمستودع: {{doc.warehouse}}\nالتسوية: {{doc.settlement}}",
                'party_lines' => "الرقم الضريبي: {{party.vat}}\nالجوال: {{party.phone}}\nالسبب: {{doc.reason}}",
                'table' => [['index', 5], ['sku', 13], ['name', 37], ['quantity', 9], ['unit_price', 11], ['tax_amount', 11], ['total', 14]],
                'totals' => [['الإجمالي قبل الضريبة', '{{totals.net}}'], ['ضريبة القيمة المضافة', '{{totals.vat}}'], ['الإجمالي شامل الضريبة', '{{totals.total}} {{totals.currency}}', true]],
                'signatures' => ['أمين المستودع', 'المحاسب', 'مندوب المورد'],
                'qr' => false,
            ],
        ],
        'delivery_note' => [
            'title' => ['إذن تسليم', 'Delivery Note'],
            'party' => 'العميل',
            'customer' => true,
            'doc' => [['doc.warehouse', 'المستودع'], ['doc.order_number', 'أمر البيع'], ['doc.invoice_number', 'الفاتورة'], ['doc.receiver', 'اسم المستلم'], ['doc.status', 'الحالة'],
                ['doc.branch', 'الفرع']],
            'totals' => [['totals.total', 'إجمالي القيمة'], ['totals.items_count', 'عدد البنود'], ['totals.quantity', 'مجموع الكميات']],
            'columns' => [
                'index' => ['م', 'S#', 'center'], 'sku' => ['رقم الصنف', 'Item No.', 'center'], 'name' => ['الصنف', 'Item', 'right'], 'unit' => ['الوحدة', 'Unit', 'center'],
                'quantity' => ['الكمية', 'Qty.', 'center'], 'serials' => ['الأرقام التسلسلية', 'Serials', 'right'], 'unit_price' => ['السعر', 'U. Price', 'center'],
                'total' => ['القيمة', 'Value', 'center'], 'received' => ['المستلم فعليًا', 'Received', 'center'],
            ],
            'sample' => [
                ['doc.number' => 'DLV-26-000018', 'doc.warehouse' => 'المستودع الرئيسي', 'doc.order_number' => 'SO-26-000044', 'doc.invoice_number' => 'INV-26-000023', 'doc.receiver' => 'محمد العتيبي',
                    'doc.status' => 'مُسلَّم', 'totals.total' => '2,850.00', 'totals.items_count' => '2', 'totals.quantity' => '7'],
                [
                    ['index' => '1', 'sku' => 'PRD-00046', 'name' => 'مكيف سبليت 18000', 'unit' => 'حبة', 'quantity' => '5', 'serials' => 'SN-1001، SN-1002', 'unit_price' => '450.00', 'total' => '2,250.00', 'received' => ''],
                    ['index' => '2', 'sku' => 'PRD-00012', 'name' => 'قاعدة تثبيت', 'unit' => 'حبة', 'quantity' => '2', 'serials' => '', 'unit_price' => '300.00', 'total' => '600.00', 'received' => ''],
                ],
            ],
            'preset' => [
                'meta' => "رقم الإذن: {{doc.number}}\nالتاريخ: {{doc.date}}\nالمستودع: {{doc.warehouse}}\nأمر البيع: {{doc.order_number}}\nالفاتورة: {{doc.invoice_number}}",
                'party_lines' => "الجوال: {{party.phone}}\nالعنوان: {{party.address}}\nالمستلم: {{doc.receiver}}",
                'table' => [['index', 5], ['sku', 14], ['name', 41], ['unit', 9], ['quantity', 10], ['serials', 21]],
                'totals' => [['عدد البنود', '{{totals.items_count}}'], ['مجموع الكميات', '{{totals.quantity}}', true]],
                'signatures' => ['أمين المستودع', 'السائق / المندوب', 'المستلم'],
                'qr' => false,
            ],
        ],
        'payslip' => [
            'title' => ['قسيمة راتب', 'Payslip'],
            'party' => 'الموظف',
            'doc' => [['doc.period', 'الشهر'], ['doc.payroll_number', 'رقم مسير الرواتب'], ['doc.payment_date', 'تاريخ الصرف'], ['doc.status', 'حالة المسير'], ['doc.days_worked', 'أيام العمل'],
                ['doc.overtime_hours', 'ساعات الإضافي'], ['doc.absent_days', 'أيام الغياب'], ['doc.job_title', 'المسمى الوظيفي'], ['doc.hire_date', 'تاريخ التعيين'],
                ['doc.national_id', 'رقم الهوية'], ['doc.iban', 'الآيبان'], ['doc.bank', 'البنك']],
            'totals' => [
                ['totals.basic', 'الراتب الأساسي'], ['totals.housing', 'بدل السكن'], ['totals.transport', 'بدل النقل'], ['totals.other_allowances', 'بدلات أخرى'], ['totals.overtime', 'العمل الإضافي'],
                ['totals.bonuses', 'المكافآت'], ['totals.gross', 'إجمالي الاستحقاقات'], ['totals.absence', 'خصم الغياب'], ['totals.gosi', 'التأمينات (حصة الموظف)'], ['totals.loans', 'السلف'],
                ['totals.other_deductions', 'خصومات أخرى'], ['totals.deductions', 'إجمالي الاستقطاعات'], ['totals.total', 'صافي الراتب'],
            ],
            'columns' => ['index' => ['م', 'S#', 'center'], 'description' => ['البيان', 'Description', 'right'], 'earning' => ['استحقاق', 'Earning', 'center'], 'deduction' => ['استقطاع', 'Deduction', 'center']],
            'sample' => [
                ['doc.number' => 'PAY-2026-06-0007', 'doc.period' => '2026/06', 'doc.payroll_number' => 'PAY-2026-06', 'doc.payment_date' => '2026/06/28', 'doc.status' => 'مصروف', 'doc.days_worked' => '30',
                    'doc.overtime_hours' => '6', 'doc.absent_days' => '0', 'doc.job_title' => 'محاسب', 'doc.hire_date' => '2023/02/01', 'doc.national_id' => '1010101010', 'doc.iban' => 'SA0380000000608010167519',
                    'doc.bank' => 'مصرف الراجحي', 'party.name' => 'أحمد بن محمد', 'party.code' => 'EMP-0007', 'totals.basic' => '6,000.00', 'totals.housing' => '1,500.00', 'totals.transport' => '500.00',
                    'totals.other_allowances' => '0.00', 'totals.overtime' => '300.00', 'totals.bonuses' => '0.00', 'totals.gross' => '8,300.00', 'totals.absence' => '0.00', 'totals.gosi' => '731.25',
                    'totals.loans' => '500.00', 'totals.other_deductions' => '0.00', 'totals.deductions' => '1,231.25', 'totals.total' => '7,068.75'],
                [
                    ['index' => '1', 'description' => 'الراتب الأساسي', 'earning' => '6,000.00', 'deduction' => ''], ['index' => '2', 'description' => 'بدل السكن', 'earning' => '1,500.00', 'deduction' => ''],
                    ['index' => '3', 'description' => 'بدل النقل', 'earning' => '500.00', 'deduction' => ''], ['index' => '4', 'description' => 'العمل الإضافي', 'earning' => '300.00', 'deduction' => ''],
                    ['index' => '5', 'description' => 'التأمينات (حصة الموظف)', 'earning' => '', 'deduction' => '731.25'], ['index' => '6', 'description' => 'السلف', 'earning' => '', 'deduction' => '500.00'],
                ],
            ],
            'preset' => [
                'meta' => "الشهر: {{doc.period}}\nمسير الرواتب: {{doc.payroll_number}}\nتاريخ الصرف: {{doc.payment_date}}\nأيام العمل: {{doc.days_worked}}",
                'party_lines' => "الرقم الوظيفي: {{party.code}}     المسمى: {{doc.job_title}}\nتاريخ التعيين: {{doc.hire_date}}\nالآيبان: {{doc.iban}}",
                'table' => [['index', 8], ['description', 52], ['earning', 20], ['deduction', 20]],
                'totals' => [['إجمالي الاستحقاقات', '{{totals.gross}}'], ['إجمالي الاستقطاعات', '{{totals.deductions}}'], ['صافي الراتب', '{{totals.total}} {{totals.currency}}', true]],
                'signatures' => ['الموارد البشرية', 'المحاسب', 'توقيع الموظف'],
                'qr' => false,
            ],
        ],
        'production_order' => [
            'title' => ['بطاقة تشغيل', 'Production Job Card'],
            'party' => 'المنتج',
            'doc' => [['doc.product', 'المنتج'], ['doc.sku', 'رقم الصنف'], ['doc.quantity', 'الكمية المطلوبة'], ['doc.planned_start', 'بداية مخططة'], ['doc.planned_end', 'نهاية مخططة'],
                ['doc.warehouse', 'مستودع المواد'], ['doc.output_warehouse', 'مستودع الإنتاج التام'], ['doc.status', 'الحالة'], ['doc.priority', 'الأولوية']],
            'totals' => [['totals.items_count', 'عدد السطور'], ['totals.materials_count', 'عدد المواد'], ['totals.operations_count', 'عدد العمليات'], ['totals.minutes', 'إجمالي الدقائق المخططة']],
            'columns' => [
                'index' => ['م', 'S#', 'center'], 'type' => ['النوع', 'Type', 'center'], 'sku' => ['رقم الصنف', 'Item No.', 'center'], 'name' => ['المادة / العملية', 'Material / Operation', 'right'],
                'work_center' => ['مركز العمل', 'Work Centre', 'center'], 'quantity' => ['المخطط', 'Planned', 'center'], 'unit' => ['الوحدة', 'Unit', 'center'],
                'done' => ['المنفذ / المصروف', 'Actual', 'center'], 'signature' => ['التوقيع', 'Signature', 'center'],
            ],
            'sample' => [
                ['doc.number' => 'MO-26-000009', 'doc.product' => 'باب خشبي 90×210', 'doc.sku' => 'FG-0012', 'doc.quantity' => '40', 'doc.planned_start' => '2026/06/01', 'doc.planned_end' => '2026/06/05',
                    'doc.warehouse' => 'مستودع المواد الخام', 'doc.output_warehouse' => 'مستودع الإنتاج التام', 'doc.status' => 'قيد التنفيذ', 'doc.priority' => 'عادية', 'party.name' => 'باب خشبي 90×210',
                    'party.code' => 'FG-0012', 'totals.items_count' => '3', 'totals.materials_count' => '2', 'totals.operations_count' => '1', 'totals.minutes' => '480'],
                [
                    ['index' => '1', 'type' => 'مادة', 'sku' => 'RM-0031', 'name' => 'ألواح خشب زان', 'work_center' => '', 'quantity' => '80', 'unit' => 'لوح', 'done' => '', 'signature' => ''],
                    ['index' => '2', 'type' => 'مادة', 'sku' => 'RM-0044', 'name' => 'مفصلات', 'work_center' => '', 'quantity' => '120', 'unit' => 'حبة', 'done' => '', 'signature' => ''],
                    ['index' => '3', 'type' => 'عملية', 'sku' => '10', 'name' => 'القص والتجميع', 'work_center' => 'ورشة النجارة', 'quantity' => '480', 'unit' => 'دقيقة', 'done' => '', 'signature' => ''],
                ],
            ],
            'preset' => [
                'meta' => "رقم الأمر: {{doc.number}}\nالبداية: {{doc.planned_start}}\nالنهاية: {{doc.planned_end}}\nالحالة: {{doc.status}}\nالأولوية: {{doc.priority}}",
                'party_lines' => "رقم الصنف: {{doc.sku}}     الكمية المطلوبة: {{doc.quantity}}\nمستودع المواد: {{doc.warehouse}}\nمستودع الإنتاج التام: {{doc.output_warehouse}}",
                'table' => [['index', 5], ['type', 9], ['name', 32], ['work_center', 14], ['quantity', 10], ['unit', 8], ['done', 11], ['signature', 11]],
                'totals' => [['عدد المواد', '{{totals.materials_count}}'], ['عدد العمليات', '{{totals.operations_count}}'], ['إجمالي الدقائق المخططة', '{{totals.minutes}}', true]],
                'signatures' => ['مشرف الإنتاج', 'أمين المستودع', 'مراقب الجودة'],
                'qr' => false,
                'words' => false,
            ],
        ],
        'pos_receipt' => [
            'title' => ['فاتورة ضريبية مبسطة', 'Simplified Tax Invoice'],
            'party' => 'العميل',
            'customer' => true,
            'doc' => [['doc.cashier', 'الكاشير'], ['doc.register', 'نقطة البيع'], ['doc.payment_method', 'طريقة الدفع'], ['doc.invoice_number', 'رقم الفاتورة'], ['doc.branch', 'الفرع']],
            'totals' => [['totals.subtotal', 'المجموع قبل الضريبة'], ['totals.discount', 'الخصم'], ['totals.vat', 'ضريبة القيمة المضافة'], ['totals.total', 'الإجمالي شامل الضريبة'],
                ['totals.paid', 'المدفوع'], ['totals.change', 'الباقي للعميل'], ['totals.remaining', 'المتبقي على الحساب'], ['totals.cash', 'نقدًا'], ['totals.card', 'بطاقة'],
                ['totals.items_count', 'عدد البنود'], ['totals.quantity', 'مجموع الكميات']],
            'columns' => [
                'index' => ['م', 'S#', 'center'], 'name' => ['الصنف', 'Item', 'right'], 'quantity' => ['الكمية', 'Qty', 'center'], 'unit_price' => ['السعر', 'Price', 'center'],
                'discount' => ['الخصم', 'Disc.', 'center'], 'vat' => ['الضريبة', 'VAT', 'center'], 'total' => ['الإجمالي', 'Total', 'center'],
            ],
            'sample' => [
                ['doc.number' => 'POS-26-000412', 'doc.cashier' => 'سالم', 'doc.register' => 'الكاشير 1', 'doc.payment_method' => 'نقدًا', 'doc.invoice_number' => 'INV-26-000981', 'doc.time' => '18:42',
                    'party.name' => 'عميل نقدي', 'totals.subtotal' => '40.00', 'totals.discount' => '0.00', 'totals.vat' => '6.00', 'totals.total' => '46.00', 'totals.paid' => '50.00',
                    'totals.change' => '4.00', 'totals.remaining' => '0.00', 'totals.cash' => '50.00', 'totals.card' => '0.00', 'totals.items_count' => '2', 'totals.quantity' => '3'],
                [
                    ['index' => '1', 'name' => 'قهوة عربية', 'quantity' => '2', 'unit_price' => '12.00', 'discount' => '0.00', 'vat' => '3.60', 'total' => '27.60'],
                    ['index' => '2', 'name' => 'كعك', 'quantity' => '1', 'unit_price' => '16.00', 'discount' => '0.00', 'vat' => '2.40', 'total' => '18.40'],
                ],
            ],
            // A roll of 80 mm: the layout is narrow and the totals close the receipt above the QR.
            'preset' => [
                'thermal' => true,
                'meta' => "الرقم: {{doc.number}}\nالتاريخ: {{doc.date}}  {{doc.time}}\nالكاشير: {{doc.cashier}}\nالعميل: {{party.name}}",
                'party_lines' => '',
                'table' => [['name', 42], ['quantity', 14], ['unit_price', 20], ['total', 24]],
                'totals' => [['المجموع قبل الضريبة', '{{totals.subtotal}}'], ['الخصم', '{{totals.discount}}'], ['ضريبة القيمة المضافة', '{{totals.vat}}'], ['الإجمالي', '{{totals.total}}', true],
                    ['المدفوع', '{{totals.paid}}'], ['الباقي', '{{totals.change}}'], ['المتبقي على الحساب', '{{totals.remaining}}']],
                'signatures' => [],
                'qr' => true,
                'words' => false,
            ],
        ],
    ];

    /** Fields every kind offers under «المستند», before its own. */
    public const COMMON_DOC = [
        ['doc.title', 'عنوان المستند'], ['doc.title_en', 'العنوان بالإنجليزي'], ['doc.number', 'الرقم'], ['doc.date', 'التاريخ'], ['doc.hijri_date', 'التاريخ الهجري'], ['doc.time', 'الوقت'],
    ];

    public const COMMON_DOC_END = [['doc.salesperson', 'المستخدم'], ['doc.notes', 'ملاحظات'], ['page.number', 'رقم الصفحة'], ['page.total', 'عدد الصفحات']];

    public const PARTY = [
        ['party.name', 'الاسم'], ['party.code', 'الرقم / الكود'], ['party.vat', 'الرقم الضريبي'], ['party.cr', 'السجل التجاري'], ['party.phone', 'الجوال'], ['party.email', 'البريد'],
        ['party.address', 'العنوان الكامل'],
    ];

    public static function has(string $kind): bool
    {
        return isset(self::SPECS[$kind]);
    }

    /** @return array<int, array{key: string, label: string, label_en: string, align: string}> */
    public static function columnsOf(string $kind): array
    {
        return collect(self::SPECS[$kind]['columns'])->map(fn ($c, $key) => ['key' => $key, 'label' => $c[0], 'label_en' => $c[1], 'align' => $c[2]])->values()->all();
    }

    /** Every column key any spec kind may show (the layout sanitizer accepts these besides the document ones). */
    public static function allColumns(): array
    {
        return collect(array_keys(self::SPECS))->flatMap(fn ($kind) => self::columnsOf($kind))->all();
    }

    /** The same shape the hand-written builders of TemplateData return. */
    public function extra(Model $document): array
    {
        return match (true) {
            $document instanceof ProgressBilling => $this->billing($document),
            $document instanceof SubcontractCertificate => $this->subCertificate($document),
            $document instanceof GoodsReceipt => $this->goodsReceipt($document),
            $document instanceof PurchaseReturn => $this->purchaseReturn($document),
            $document instanceof DeliveryNote => $this->deliveryNote($document),
            $document instanceof PayrollItem => $this->payslip($document),
            $document instanceof ProductionOrder => $this->productionOrder($document),
            $document instanceof PosOrder => $this->posReceipt($document),
            default => throw new InvalidArgumentException('No template builder for '.$document::class),
        };
    }

    protected function titled(string $kind, ?string $number, $date, $createdAt): array
    {
        return $this->doc(self::SPECS[$kind]['title'][0], self::SPECS[$kind]['title'][1], $number, $date, $createdAt);
    }

    protected function percent($value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.').'%';
    }

    // ------------------------------------------------------------ projects

    /**
     * The progress billing as owners read it: every item of the bill of quantities (billed this period or not) under its
     * section, with previous / current / to-date quantities and values and what is left, a total per section, and a
     * summary by section for the closing page.
     */
    protected function billing(ProgressBilling $billing): array
    {
        $billing->loadMissing(['items', 'project.customer', 'project.manager:id,name', 'invoice:id,invoice_number,zatca_qr']);
        $project = $billing->project;
        $taxable = (float) $billing->taxable_amount;
        $contract = (float) ($project?->contract_value ?? 0);
        $statuses = ['draft' => 'مسودة', 'approved' => 'معتمد', 'cancelled' => 'ملغى'];

        $own = $billing->items->keyBy('boq_item_id');
        // What earlier billings of the project took, for the items this one does not carry.
        $earlier = ProgressBillingItem::query()
            ->whereIn('progress_billing_id', ProgressBilling::where('project_id', $billing->project_id)->where('sequence', '<', $billing->sequence)->where('status', '!=', 'cancelled')->select('id'))
            ->selectRaw('boq_item_id, sum(current_quantity) as quantity')->groupBy('boq_item_id')->pluck('quantity', 'boq_item_id');
        $boq = ProjectBoqItem::where('project_id', $billing->project_id)->orderBy('sort')->orderBy('id')->get();
        $children = $boq->groupBy(fn ($item) => (int) $item->parent_id);

        $blank = array_fill_keys(array_keys(self::SPECS['billing']['columns']), '');
        $zero = ['contract' => 0.0, 'previous' => 0.0, 'current' => 0.0];
        // A row of the table is two lines high: a long specification is cut there (the bill of quantities holds it whole).
        $short = fn (string $text) => mb_strlen($text) > 105 ? mb_substr($text, 0, 104).'…' : $text;
        $line = function ($item, int $n) use ($own, $earlier, $blank, $short) {
            $mine = $own->get($item->id);
            $price = (float) ($mine?->unit_price ?? $item->unit_price);
            $previous = (float) ($mine ? $mine->previous_quantity : ($earlier[$item->id] ?? 0));
            $current = (float) ($mine?->current_quantity ?? 0);
            $quantity = (float) $item->quantity;
            $sums = ['contract' => round($quantity * (float) $item->unit_price, 2), 'previous' => round($previous * $price, 2), 'current' => $mine ? (float) $mine->amount : 0.0];

            return [[
                'index' => (string) $n, 'code' => (string) $item->code, 'description' => $short((string) $item->description), 'unit' => (string) $item->unit,
                'contract_quantity' => $this->qty($quantity), 'unit_price' => $this->money($item->unit_price), 'contract_total' => $this->money($sums['contract']),
                'previous_quantity' => $this->qty($previous), 'current_quantity' => $this->qty($current), 'cumulative_quantity' => $this->qty($previous + $current),
                'previous_amount' => $this->money($sums['previous']), 'total' => $this->money($sums['current']), 'cumulative_amount' => $this->money($sums['previous'] + $sums['current']),
                'remaining_quantity' => $this->qty($quantity - $previous - $current), 'remaining_amount' => $this->money($sums['contract'] - $sums['previous'] - $sums['current']),
                'percent' => $quantity > 0 ? $this->percent(($previous + $current) / $quantity * 100) : '',
            ] + $blank, $sums];
        };
        $totalRow = fn (string $label, array $sums, array $extra = []) => $extra + ['_bold' => true, 'description' => $label, 'contract_total' => $this->money($sums['contract']),
            'previous_amount' => $this->money($sums['previous']), 'total' => $this->money($sums['current']), 'cumulative_amount' => $this->money($sums['previous'] + $sums['current']),
            'remaining_amount' => $this->money($sums['contract'] - $sums['previous'] - $sums['current']),
            'percent' => $sums['contract'] > 0 ? $this->percent(($sums['previous'] + $sums['current']) / $sums['contract'] * 100) : ''] + $blank;
        $add = fn (array $a, array $b) => ['contract' => $a['contract'] + $b['contract'], 'previous' => $a['previous'] + $b['previous'], 'current' => $a['current'] + $b['current']];

        $rows = [];
        $counter = 0;
        // Depth first: a section heading, its items (and sub-sections), and the figures of everything under it.
        $walk = function ($item) use (&$walk, &$rows, &$counter, $children, $line, $blank, $zero, $add, $short) {
            if (! $item->is_group) {
                [$row, $sums] = $line($item, ++$counter);
                $rows[] = $row;

                return $sums;
            }
            $rows[] = ['_bold' => true, 'code' => (string) $item->code, 'description' => $short((string) $item->description)] + $blank;
            $sums = $zero;
            foreach ($children->get($item->id, []) as $child) {
                $sums = $add($sums, $walk($child));
            }

            return $sums;
        };
        $grand = $zero;
        $loose = $zero;   // items outside any section
        $summary = [];
        foreach ($children->get(0, []) as $root) {
            if ($root->is_group) {
                $counter = 0;
                $sums = $walk($root);
                $rows[] = $totalRow('الإجمالي', $sums);
                $summary[] = ['_bold' => false, 'index' => (string) (count($summary) + 1), 'code' => (string) $root->code] + $totalRow((string) $root->description, $sums);
            } else {
                $sums = $walk($root);
                $loose = $add($loose, $sums);
            }
            $grand = $add($grand, $sums);
        }
        if ($loose !== $zero && $summary) {
            $summary[] = ['_bold' => false, 'index' => (string) (count($summary) + 1)] + $totalRow('بنود أخرى', $loose);
        }
        if (! $summary) {
            $summary[] = ['_bold' => false, 'index' => '1'] + $totalRow('أعمال العقد', $grand);
        }
        if (count($summary) !== 1 || $loose !== $zero) {
            $rows[] = $totalRow('الإجمالي العام', $grand);
        }
        $summary[] = $totalRow('إجمالي ملخص القوائم بدون ضريبة القيمة المضافة', $grand);
        $executed = (float) $billing->cumulative_value;

        return [
            'date' => $billing->billing_date?->toDateString(),
            'amount' => (float) $billing->net_payable,
            'currency_code' => $project?->currency_code,
            'qr' => $billing->invoice?->zatca_qr,
            'items' => $rows,
            'summary' => $summary,
            'fields' => $this->titled('billing', $billing->number, $billing->billing_date, $billing->created_at) + [
                'doc.project' => $project?->name, 'doc.project_code' => $project?->code, 'doc.contract_number' => $project?->contract_number, 'doc.sequence' => (string) $billing->sequence,
                'doc.period_from' => $this->date($billing->period_from), 'doc.period_to' => $this->date($billing->period_to),
                'doc.period_from_hijri' => $billing->period_from ? Hijri::format($billing->period_from->toDateString()) : '',
                'doc.period_to_hijri' => $billing->period_to ? Hijri::format($billing->period_to->toDateString()) : '',
                'doc.period' => $billing->period_from && $billing->period_to ? $this->date($billing->period_from).' — '.$this->date($billing->period_to) : $this->date($billing->period_to),
                'doc.project_start' => $this->date($project?->start_date), 'doc.project_end' => $this->date($project?->end_date),
                'doc.invoice_number' => $billing->invoice?->invoice_number, 'doc.status' => $statuses[$billing->status] ?? $billing->status,
                'doc.final' => $billing->is_final ? 'ختامي' : 'جارٍ', 'doc.final_title' => $billing->is_final ? 'الختامي' : 'الجاري',
                'doc.location' => $project?->location, 'doc.manager' => $project?->manager?->name,
                'doc.notes' => $billing->notes, 'doc.salesperson' => User::whereKey($billing->created_by)->value('name'),
                'totals.contract' => $this->money($contract), 'totals.cumulative' => $this->money($billing->cumulative_value), 'totals.previous' => $this->money($billing->previous_value),
                'totals.current' => $this->money($billing->current_value),
                'totals.materials' => $this->money((float) $billing->materials_on_site - (float) $billing->materials_previous),
                'totals.advance_recovery' => $this->money($billing->advance_recovery), 'totals.retention' => $this->money($billing->retention),
                'totals.deductions' => $this->money($billing->deductions), 'totals.net' => $this->money($taxable),
                'totals.vat_rate' => $this->percent($taxable > 0 ? (float) $billing->vat_amount / $taxable * 100 : 0), 'totals.vat' => $this->money($billing->vat_amount),
                'totals.total' => $this->money($billing->net_payable), 'totals.progress' => $contract > 0 ? $this->percent($executed / $contract * 100) : '',
                'totals.progress_previous' => $contract > 0 ? $this->percent((float) $billing->previous_value / $contract * 100) : '',
                'totals.progress_current' => $contract > 0 ? $this->percent((float) $billing->current_value / $contract * 100) : '',
                'totals.remaining' => $this->money($contract - $executed), 'totals.items_count' => (string) $boq->where('is_group', false)->count(),
            ] + $this->customer($project?->customer),
        ];
    }

    protected function subCertificate(SubcontractCertificate $certificate): array
    {
        $certificate->loadMissing(['subcontract.supplier', 'subcontract.project']);
        $subcontract = $certificate->subcontract;
        $project = $subcontract?->project;
        $net = round((float) $certificate->current_value - (float) $certificate->advance_recovery - (float) $certificate->retention - (float) $certificate->deductions, 2);
        $statuses = ['draft' => 'مسودة', 'approved' => 'معتمد', 'cancelled' => 'ملغى'];

        return [
            'date' => $certificate->date?->toDateString(),
            'amount' => (float) $certificate->net_payable,
            'currency_code' => null,
            'items' => [],
            'fields' => $this->titled('sub_certificate', $certificate->number, $certificate->date, $certificate->created_at) + [
                'doc.project' => $project?->name, 'doc.project_code' => $project?->code, 'doc.subcontract' => $subcontract?->number, 'doc.scope' => $subcontract?->scope,
                'doc.supplier_invoice' => $certificate->supplier_invoice_number, 'doc.status' => $statuses[$certificate->status] ?? $certificate->status,
                'doc.contract_value' => $this->money($subcontract?->contract_value), 'doc.salesperson' => User::whereKey($certificate->created_by)->value('name'),
                'totals.cumulative' => $this->money($certificate->cumulative_value),
                'totals.previous' => $this->money((float) $certificate->cumulative_value - (float) $certificate->current_value),
                'totals.current' => $this->money($certificate->current_value), 'totals.advance_recovery' => $this->money($certificate->advance_recovery),
                'totals.retention' => $this->money($certificate->retention), 'totals.deductions' => $this->money($certificate->deductions), 'totals.net' => $this->money($net),
                'totals.vat_rate' => $this->percent($certificate->vat_rate), 'totals.vat' => $this->money($certificate->vat_amount), 'totals.total' => $this->money($certificate->net_payable),
            ] + $this->supplier($subcontract?->supplier),
        ];
    }
    // ------------------------------------------------------------ stock documents

    protected function serials($value): string
    {
        return is_array($value) ? implode('، ', array_filter(array_map('strval', $value))) : (string) $value;
    }

    protected function goodsReceipt(GoodsReceipt $receipt): array
    {
        $receipt->loadMissing(['items.product:id,sku,unit_id', 'items.product.unit:id,name_ar', 'supplier', 'warehouse:id,name_ar', 'purchaseOrder:id,order_number']);
        $statuses = ['received' => 'مستلم', 'invoiced' => 'مفوتر', 'cancelled' => 'ملغى', 'draft' => 'مسودة'];

        return [
            'date' => $receipt->receipt_date?->toDateString(),
            'amount' => (float) $receipt->total_value,
            'items' => $receipt->items->values()->map(fn ($item, $i) => [
                'index' => (string) ($i + 1), 'sku' => (string) $item->product?->sku, 'name' => (string) $item->item_name, 'unit' => (string) $item->product?->unit?->name_ar,
                'quantity' => $this->qty($item->quantity), 'invoiced_quantity' => $this->qty($item->invoiced_quantity), 'returned_quantity' => $this->qty($item->returned_quantity),
                'batch' => (string) $item->batch_number, 'expiry' => $this->date($item->expiry_date), 'serials' => $this->serials($item->serials),
                'unit_price' => $this->money($item->unit_cost), 'total' => $this->money((float) $item->quantity * (float) $item->unit_cost),
            ])->all(),
            'fields' => $this->titled('goods_receipt', $receipt->receipt_number, $receipt->receipt_date, $receipt->created_at) + [
                'doc.warehouse' => $receipt->warehouse?->name_ar, 'doc.order_number' => $receipt->purchaseOrder?->order_number, 'doc.reference' => $receipt->supplier_delivery_number,
                'doc.status' => $statuses[$receipt->status] ?? $receipt->status, 'doc.notes' => $receipt->notes, 'doc.salesperson' => User::whereKey($receipt->created_by)->value('name'),
                'totals.total' => $this->money($receipt->total_value), 'totals.items_count' => (string) $receipt->items->count(), 'totals.quantity' => $this->qty($receipt->items->sum('quantity')),
            ] + $this->supplier($receipt->supplier),
        ];
    }

    protected function purchaseReturn(PurchaseReturn $return): array
    {
        $return->loadMissing(['items.product:id,sku', 'supplier', 'warehouse:id,name_ar', 'purchaseInvoice:id,invoice_number,supplier_invoice_number']);
        $settlements = ['credit' => 'خصم من رصيد المورد', 'cash' => 'استرداد نقدي', 'bank_transfer' => 'استرداد بتحويل بنكي'];
        $statuses = ['posted' => 'مرحّل', 'draft' => 'مسودة', 'cancelled' => 'ملغى'];

        return [
            'date' => $return->return_date?->toDateString(),
            'amount' => (float) $return->total,
            'items' => $return->items->values()->map(fn ($item, $i) => [
                'index' => (string) ($i + 1), 'sku' => (string) $item->product?->sku, 'name' => (string) $item->item_name, 'quantity' => $this->qty($item->quantity),
                'unit_price' => $this->money($item->unit_price), 'net' => $this->money((float) $item->quantity * (float) $item->unit_price), 'tax_rate' => $this->percent($item->tax_rate),
                'tax_amount' => $this->money($item->tax_amount), 'total' => $this->money($item->total), 'serials' => $this->serials($item->serials),
            ])->all(),
            'fields' => $this->titled('purchase_return', $return->return_number, $return->return_date, $return->created_at) + [
                'doc.original_number' => $return->purchaseInvoice?->invoice_number, 'doc.supplier_invoice' => $return->purchaseInvoice?->supplier_invoice_number,
                'doc.warehouse' => $return->warehouse?->name_ar, 'doc.reason' => $return->reason, 'doc.notes' => $return->reason,
                'doc.settlement' => $settlements[$return->settlement] ?? $return->settlement, 'doc.status' => $statuses[$return->status] ?? $return->status,
                'doc.salesperson' => User::whereKey($return->created_by)->value('name'),
                'totals.net' => $this->money($return->subtotal), 'totals.vat' => $this->money($return->tax_amount), 'totals.total' => $this->money($return->total),
                'totals.items_count' => (string) $return->items->count(), 'totals.quantity' => $this->qty($return->items->sum('quantity')),
            ] + $this->supplier($return->supplier),
        ];
    }

    protected function deliveryNote(DeliveryNote $note): array
    {
        $note->loadMissing(['items.product:id,sku,unit_id', 'items.product.unit:id,name_ar', 'customer', 'warehouse:id,name_ar', 'salesOrder:id,order_number', 'invoice:id,invoice_number']);
        $statuses = ['delivered' => 'مُسلَّم', 'invoiced' => 'مفوتر', 'cancelled' => 'ملغى', 'draft' => 'مسودة'];
        $value = $note->items->sum(fn ($item) => (float) $item->quantity * (float) $item->unit_price);

        return [
            'date' => $note->delivery_date?->toDateString(),
            'amount' => (float) $value,
            'items' => $note->items->values()->map(fn ($item, $i) => [
                'index' => (string) ($i + 1), 'sku' => (string) $item->product?->sku, 'name' => (string) $item->item_name, 'unit' => (string) $item->product?->unit?->name_ar,
                'quantity' => $this->qty($item->quantity), 'serials' => $this->serials($item->serials), 'unit_price' => $this->money($item->unit_price),
                'total' => $this->money((float) $item->quantity * (float) $item->unit_price), 'received' => '',
            ])->all(),
            'fields' => $this->titled('delivery_note', $note->delivery_number, $note->delivery_date, $note->created_at) + [
                'doc.warehouse' => $note->warehouse?->name_ar, 'doc.order_number' => $note->salesOrder?->order_number, 'doc.invoice_number' => $note->invoice?->invoice_number,
                'doc.receiver' => $note->receiver_name, 'doc.status' => $statuses[$note->status] ?? $note->status, 'doc.notes' => $note->notes,
                'doc.salesperson' => User::whereKey($note->created_by)->value('name'),
                'totals.total' => $this->money($value), 'totals.items_count' => (string) $note->items->count(), 'totals.quantity' => $this->qty($note->items->sum('quantity')),
            ] + $this->customer($note->customer),
        ];
    }

    // ------------------------------------------------------------ point of sale

    /** The receipt of a point-of-sale order: its own lines and tenders, with the QR of the simplified invoice it issued. */
    protected function posReceipt(PosOrder $order): array
    {
        $order->loadMissing(['items', 'customer', 'user:id,name', 'session.register']);
        $invoice = $order->invoice_id ? Invoice::withoutGlobalScopes()->whereKey($order->invoice_id)->first(['id', 'invoice_number', 'zatca_qr']) : null;
        $methods = ['cash' => 'نقدًا', 'card' => 'بطاقة', 'multiple' => 'نقدًا وبطاقة', 'credit' => 'آجل', 'bank_transfer' => 'تحويل بنكي'];
        $remaining = max(0, round((float) $order->total - (float) $order->paid_amount, 2));
        $sold = $order->sold_at ?? $order->created_at;

        return [
            'date' => $sold ? Carbon::parse($sold)->timezone(config('app.timezone'))->toDateString() : null,
            'amount' => (float) $order->total,
            'qr' => $order->zatca_qr ?: $invoice?->zatca_qr,
            'items' => $order->items->values()->map(fn ($item, $i) => [
                'index' => (string) ($i + 1), 'name' => (string) $item->item_name, 'quantity' => $this->qty($item->quantity), 'unit_price' => $this->money($item->unit_price),
                'discount' => $this->money($item->discount), 'vat' => $this->money($item->tax_amount), 'total' => $this->money($item->total),
            ])->all(),
            'fields' => $this->titled('pos_receipt', $order->order_number, $sold, $sold) + [
                'doc.cashier' => $order->user?->name, 'doc.register' => $order->session?->register?->name, 'doc.payment_method' => $methods[$order->payment_method] ?? $order->payment_method,
                'doc.invoice_number' => $invoice?->invoice_number, 'doc.salesperson' => $order->user?->name, 'doc.notes' => '',
                'totals.subtotal' => $this->money($order->subtotal), 'totals.discount' => $this->money($order->discount), 'totals.vat' => $this->money($order->tax_amount),
                'totals.total' => $this->money($order->total), 'totals.paid' => $this->money($order->paid_amount), 'totals.change' => $this->money($order->change_amount),
                'totals.remaining' => $this->money($remaining), 'totals.cash' => $this->money($order->cash_amount), 'totals.card' => $this->money($order->card_amount),
                'totals.items_count' => (string) $order->items->count(), 'totals.quantity' => $this->qty($order->items->sum('quantity')),
            ] + $this->customer($order->customer),
        ];
    }

    // ------------------------------------------------------------ payroll and production

    protected function payslip(PayrollItem $item): array
    {
        $item->loadMissing(['payroll', 'employee']);
        $payroll = $item->payroll;
        $employee = $item->employee;
        $earnings = ['الراتب الأساسي' => $item->basic_salary, 'بدل السكن' => $item->housing_allowance, 'بدل النقل' => $item->transport_allowance, 'بدلات أخرى' => $item->other_allowances,
            'العمل الإضافي' => $item->overtime, 'المكافآت' => $item->bonuses];
        $deductions = ['خصم الغياب' => $item->absence_deduction, 'التأمينات (حصة الموظف)' => $item->gosi_employee, 'السلف' => $item->loan_deduction, 'خصومات أخرى' => $item->other_deductions];
        $rows = [];
        foreach ($earnings as $label => $amount) {
            if ((float) $amount != 0.0) {
                $rows[] = ['index' => (string) (count($rows) + 1), 'description' => $label, 'earning' => $this->money($amount), 'deduction' => ''];
            }
        }
        foreach ($deductions as $label => $amount) {
            if ((float) $amount != 0.0) {
                $rows[] = ['index' => (string) (count($rows) + 1), 'description' => $label, 'earning' => '', 'deduction' => $this->money($amount)];
            }
        }
        $gross = array_sum(array_map('floatval', $earnings));
        $deducted = array_sum(array_map('floatval', $deductions));
        $statuses = ['draft' => 'مسودة', 'approved' => 'معتمد', 'paid' => 'مصروف', 'cancelled' => 'ملغى'];
        $period = $payroll ? sprintf('%04d/%02d', $payroll->year, $payroll->month) : '';
        $number = trim(($payroll?->payroll_number ?: $period).'-'.($employee?->employee_number ?: $item->employee_id), '-');

        return [
            'date' => $payroll?->payment_date?->toDateString() ?? ($payroll ? sprintf('%04d-%02d-01', $payroll->year, $payroll->month) : null),
            'amount' => (float) $item->net_salary,
            'items' => $rows,
            'fields' => $this->titled('payslip', $number, $payroll?->payment_date ?? $item->created_at, $item->created_at) + [
                'doc.period' => $period, 'doc.payroll_number' => $payroll?->payroll_number, 'doc.payment_date' => $this->date($payroll?->payment_date),
                'doc.status' => $statuses[$payroll?->status] ?? (string) $payroll?->status, 'doc.days_worked' => $this->qty($item->days_worked),
                'doc.overtime_hours' => $this->qty($item->breakdown['overtime_hours'] ?? 0), 'doc.absent_days' => $this->qty($item->breakdown['absent_days'] ?? 0),
                'doc.job_title' => $employee?->job_title, 'doc.hire_date' => $this->date($employee?->hire_date), 'doc.national_id' => $employee?->national_id,
                'doc.iban' => $employee?->iban, 'doc.bank' => $employee?->bank_name, 'doc.notes' => $item->notes,
                'party.name' => $employee?->name, 'party.code' => $employee?->employee_number, 'party.phone' => $employee?->phone, 'party.email' => $employee?->email,
                'totals.basic' => $this->money($item->basic_salary), 'totals.housing' => $this->money($item->housing_allowance), 'totals.transport' => $this->money($item->transport_allowance),
                'totals.other_allowances' => $this->money($item->other_allowances), 'totals.overtime' => $this->money($item->overtime), 'totals.bonuses' => $this->money($item->bonuses),
                'totals.gross' => $this->money($gross), 'totals.absence' => $this->money($item->absence_deduction), 'totals.gosi' => $this->money($item->gosi_employee),
                'totals.loans' => $this->money($item->loan_deduction), 'totals.other_deductions' => $this->money($item->other_deductions), 'totals.deductions' => $this->money($deducted),
                'totals.total' => $this->money($item->net_salary),
            ],
        ];
    }

    /** One table: the materials to issue, then the operations to run. */
    protected function productionOrder(ProductionOrder $order): array
    {
        $order->loadMissing(['product:id,name_ar,sku', 'warehouse:id,name_ar', 'outputWarehouse:id,name_ar', 'materials.product:id,name_ar,sku,unit_id', 'materials.product.unit:id,name_ar',
            'operations.workCenter:id,name']);
        $statuses = ['draft' => 'مسودة', 'planned' => 'مخطط', 'released' => 'مُفرج عنه', 'in_progress' => 'قيد التنفيذ', 'completed' => 'مكتمل', 'closed' => 'مغلق', 'cancelled' => 'ملغى'];
        $priorities = ['low' => 'منخفضة', 'normal' => 'عادية', 'high' => 'عالية', 'urgent' => 'عاجلة'];
        $rows = [];
        foreach ($order->materials as $material) {
            $rows[] = ['index' => (string) (count($rows) + 1), 'type' => 'مادة', 'sku' => (string) $material->product?->sku, 'name' => (string) $material->product?->name_ar, 'work_center' => '',
                'quantity' => $this->qty($material->planned_quantity), 'unit' => (string) $material->product?->unit?->name_ar, 'done' => '', 'signature' => ''];
        }
        foreach ($order->operations->sortBy('seq') as $operation) {
            $rows[] = ['index' => (string) (count($rows) + 1), 'type' => 'عملية', 'sku' => (string) $operation->seq, 'name' => (string) $operation->name,
                'work_center' => (string) $operation->workCenter?->name, 'quantity' => $this->qty($operation->planned_minutes), 'unit' => 'دقيقة', 'done' => '', 'signature' => ''];
        }

        return [
            'date' => $order->planned_start?->toDateString(),
            'items' => $rows,
            'fields' => $this->titled('production_order', $order->order_number, $order->planned_start ?? $order->created_at, $order->created_at) + [
                'doc.product' => $order->product?->name_ar, 'doc.sku' => $order->product?->sku, 'doc.quantity' => $this->qty($order->quantity),
                'doc.planned_start' => $this->date($order->planned_start), 'doc.planned_end' => $this->date($order->planned_end), 'doc.warehouse' => $order->warehouse?->name_ar,
                'doc.output_warehouse' => $order->outputWarehouse?->name_ar, 'doc.status' => $statuses[$order->status] ?? $order->status,
                'doc.priority' => $priorities[$order->priority] ?? (string) $order->priority, 'doc.notes' => $order->notes,
                'party.name' => $order->product?->name_ar, 'party.code' => $order->product?->sku,
                'totals.items_count' => (string) count($rows), 'totals.materials_count' => (string) $order->materials->count(), 'totals.operations_count' => (string) $order->operations->count(),
                'totals.minutes' => $this->qty($order->operations->sum('planned_minutes')),
            ],
        ];
    }
}
