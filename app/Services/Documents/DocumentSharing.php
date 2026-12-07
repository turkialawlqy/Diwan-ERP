<?php

namespace App\Services\Documents;

use App\Jobs\SendDocumentEmail;
use App\Models\AdminRequest;
use App\Models\Booking;
use App\Models\Company;
use App\Models\Contract;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\DebitNote;
use App\Models\DeliveryNote;
use App\Models\DocumentDispatch;
use App\Models\Expense;
use App\Models\GoodsReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Lease;
use App\Models\PayrollItem;
use App\Models\PosOrder;
use App\Models\ProductionOrder;
use App\Models\ProgressBilling;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Quotation;
use App\Models\Revenue;
use App\Models\SalesOrder;
use App\Models\SubcontractCertificate;
use App\Models\SupplierPayment;
use App\Models\WorkOrder;
use App\Services\Messaging\CompanyMessaging;
use App\Support\CurrencyNames;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

/**
 * Sending documents to customers: by email (PDF attached) or WhatsApp (a
 * signed, expiring link). Each type declares its model, the permission that
 * may share it, and how to read its number, total and customer.
 */
class DocumentSharing
{
    public const TYPES = [
        'invoice' => ['model' => Invoice::class, 'permission' => 'sales.invoices.print', 'label' => 'الفاتورة', 'number' => 'invoice_number', 'total' => 'total'],
        'credit_note' => ['model' => CreditNote::class, 'permission' => 'sales.returns.print', 'label' => 'الإشعار الدائن', 'number' => 'credit_note_number', 'total' => 'total'],
        'quotation' => ['model' => Quotation::class, 'permission' => 'sales.quotations.print', 'label' => 'عرض السعر', 'number' => 'quotation_number', 'total' => 'total'],
        'sales_order' => ['model' => SalesOrder::class, 'permission' => 'sales.orders.print', 'label' => 'أمر البيع', 'number' => 'order_number', 'total' => 'total'],
        'debit_note' => ['model' => DebitNote::class, 'permission' => 'sales.debit_notes.print', 'label' => 'الإشعار المدين', 'number' => 'debit_note_number', 'total' => 'total'],
        'receipt' => ['model' => CustomerPayment::class, 'permission' => 'sales.payments.print', 'label' => 'سند القبض', 'number' => 'payment_number', 'total' => 'amount'],
        'payment' => ['model' => SupplierPayment::class, 'permission' => 'purchases.payments.print', 'label' => 'سند الصرف', 'number' => 'payment_number', 'total' => 'amount'],
        'billing' => ['model' => ProgressBilling::class, 'permission' => 'projects.billings.print', 'label' => 'المستخلص', 'number' => 'number', 'total' => 'net_payable'],
        'sub_certificate' => ['model' => SubcontractCertificate::class, 'permission' => 'projects.subcontracts.view', 'label' => 'مستخلص مقاول الباطن', 'number' => 'number', 'total' => 'net_payable'],
        'goods_receipt' => ['model' => GoodsReceipt::class, 'permission' => 'purchases.receipts.view', 'label' => 'سند الاستلام', 'number' => 'receipt_number', 'total' => 'total_value'],
        'purchase_return' => ['model' => PurchaseReturn::class, 'permission' => 'purchases.returns.view', 'label' => 'مرتجع المشتريات', 'number' => 'return_number', 'total' => 'total'],
        'delivery_note' => ['model' => DeliveryNote::class, 'permission' => 'sales.deliveries.view', 'label' => 'إذن التسليم', 'number' => 'delivery_number', 'total' => 'total_cost'],
        'payslip' => ['model' => PayrollItem::class, 'permission' => 'hr.payroll.view', 'label' => 'قسيمة الراتب', 'number' => 'id', 'total' => 'net_salary'],
        'pos_receipt' => ['model' => PosOrder::class, 'permission' => 'pos.history.view', 'label' => 'إيصال نقاط البيع', 'number' => 'order_number', 'total' => 'total'],
        'production_order' => ['model' => ProductionOrder::class, 'permission' => 'manufacturing.orders.print', 'label' => 'بطاقة التشغيل', 'number' => 'order_number', 'total' => 'quantity'],
        'expense' => ['model' => Expense::class, 'permission' => 'finance.expenses.view', 'label' => 'سند الصرف', 'number' => 'expense_number', 'total' => 'total_amount'],
        'revenue' => ['model' => Revenue::class, 'permission' => 'finance.revenues.view', 'label' => 'سند القبض', 'number' => 'revenue_number', 'total' => 'total_amount'],
        'journal' => ['model' => JournalEntry::class, 'permission' => 'accounting.journals.view', 'label' => 'القيد', 'number' => 'entry_number', 'total' => 'total_debit'],
        'purchase_invoice' => ['model' => PurchaseInvoice::class, 'permission' => 'purchases.invoices.print', 'label' => 'فاتورة المشتريات', 'number' => 'invoice_number', 'total' => 'total'],
        'purchase_order' => ['model' => PurchaseOrder::class, 'permission' => 'purchases.orders.print', 'label' => 'أمر الشراء', 'number' => 'order_number', 'total' => 'total'],
        'work_order' => ['model' => WorkOrder::class, 'permission' => 'work_orders.orders.view', 'label' => 'بطاقة أمر العمل', 'number' => 'number', 'total' => 'print_total'],
        'booking' => ['model' => Booking::class, 'permission' => 'bookings.bookings.view', 'label' => 'تأكيد الحجز', 'number' => 'number', 'total' => 'price'],
        'contract' => ['model' => Contract::class, 'permission' => 'contracts.contracts.view', 'label' => 'العقد', 'number' => 'number', 'total' => 'value'],
        'lease' => ['model' => Lease::class, 'permission' => 'real_estate.leases.view', 'label' => 'عقد الإيجار', 'number' => 'number', 'total' => 'rent_amount'],
        'admin_request' => ['model' => AdminRequest::class, 'permission' => 'hr.admin_requests.view', 'label' => 'الطلب الإداري', 'number' => 'number', 'total' => 'print_total'],
        'statement' => ['model' => Customer::class, 'permission' => 'sales.clients.view', 'label' => 'كشف الحساب', 'number' => 'code', 'total' => 'current_balance'],
    ];

    public const DEFAULT_MESSAGE = "السلام عليكم {customer}،\n\nنرفق لكم {document} رقم {number} بمبلغ {total} {currency}.\n\nمع خالص التحية،\n{company}";

    public function find(string $type, int $id): Model
    {
        abort_unless(isset(self::TYPES[$type]), 404);

        return self::TYPES[$type]['model']::findOrFail($id);
    }

    public function typeOf(Model $document): string
    {
        foreach (self::TYPES as $type => $def) {
            if ($document instanceof $def['model']) {
                return $type;
            }
        }
        throw new \InvalidArgumentException('Unsupported document.');
    }

    public function customer(Model $document): ?Customer
    {
        return match (true) {
            $document instanceof Customer => $document,
            $document instanceof ProgressBilling => $document->project?->customer,
            $document instanceof SupplierPayment => null,
            // Supplier documents, vouchers and journal entries have no customer.
            $document instanceof Contract => $document->party_type === 'customer' ? $document->customer : null,
            ! isset($document->customer_id) => null,
            default => $document->customer,
        };
    }

    public function number(Model $document): string
    {
        $def = self::TYPES[$this->typeOf($document)];

        return (string) ($document->{$def['number']} ?: $document->getKey());
    }

    /** @return array{content: string, filename: string} */
    public function pdf(Model $document, ?int $templateId = null): array
    {
        return $document instanceof Customer
            ? app(DocumentPdf::class)->statement($document)
            : app(DocumentPdf::class)->make($document, $templateId);
    }

    /** Signed, expiring link to the document's PDF (no login needed). */
    public function pdfLink(Model $document): string
    {
        return URL::temporarySignedRoute('share.pdf', now()->addDays(config('documents.share_link_days')), [
            'company' => $document->company_id, 'type' => $this->typeOf($document), 'id' => $document->getKey(),
        ]);
    }

    /** Signed, expiring link to the customer's statement page. */
    public function portalLink(Customer $customer, bool $pdf = false): string
    {
        return URL::temporarySignedRoute('share.statement', now()->addDays(config('documents.share_link_days')), array_filter([
            'company' => $customer->company_id, 'customer' => $customer->id, 'pdf' => $pdf ? 1 : null,
        ]));
    }

    public function message(Model $document, ?string $template = null): string
    {
        $company = Company::find($document->company_id);
        $template = $template ?: ($company?->setting('document_message') ?: self::DEFAULT_MESSAGE);
        $def = self::TYPES[$this->typeOf($document)];

        return strtr($template, [
            '{customer}' => $this->customer($document)?->name ?? (isset($document->supplier_id) ? $document->supplier?->name : null) ?? 'عميلنا العزيز',
            '{document}' => $def['label'],
            '{number}' => $this->number($document),
            '{total}' => number_format((float) $document->{$def['total']}, 2),
            '{currency}' => $document->currency_code ?: CurrencyNames::for(Company::find($document->company_id)?->currency)[2],
            '{company}' => $company?->name ?? '',
        ]);
    }

    public function email(Model $document, string $to, ?string $cc, ?string $message, ?int $userId): DocumentDispatch
    {
        $dispatch = DocumentDispatch::create([
            'company_id' => $document->company_id,
            'documentable_type' => $this->typeOf($document),
            'documentable_id' => $document->getKey(),
            'channel' => 'email',
            'recipient' => $to,
            'cc' => $cc,
            'message' => $message ?: $this->message($document),
            'status' => 'queued',
            'user_id' => $userId,
        ]);

        SendDocumentEmail::dispatch($dispatch->id);

        return $dispatch;
    }

    /** Logs a WhatsApp share and returns the wa.me URL to open. */
    public function whatsapp(Model $document, ?string $phone, ?string $message, ?int $userId): array
    {
        $link = $this->pdfLink($document);
        $text = ($message ?: $this->message($document))."\n\n".$link;
        $customer = $this->customer($document);
        if ($customer && ! $document instanceof Customer) {
            $text .= "\n\nكشف حسابكم: ".$this->portalLink($customer);
        }

        // With the company's own WhatsApp gateway the message is sent from here; otherwise the wa.me link opens on the user's phone.
        $messaging = app(CompanyMessaging::class);
        $company = Company::find($document->company_id);
        $viaGateway = $company && $phone && $messaging->gatewayConfigured($company, 'whatsapp');
        $result = $viaGateway ? $messaging->send($company, 'whatsapp', $this->waNumber($phone), $text) : null;

        $dispatch = DocumentDispatch::create([
            'company_id' => $document->company_id,
            'documentable_type' => $this->typeOf($document),
            'documentable_id' => $document->getKey(),
            'channel' => 'whatsapp',
            'recipient' => $phone,
            'message' => $text,
            'status' => $result && ! $result['ok'] ? 'failed' : 'sent',
            'error' => $result && ! $result['ok'] ? $result['error'] : null,
            'sent_at' => now(),
            'user_id' => $userId,
        ]);

        return ['dispatch' => $dispatch, 'url' => $viaGateway ? null : 'https://wa.me/'.$this->waNumber($phone).'?text='.rawurlencode($text), 'sent_by_gateway' => $viaGateway, 'ok' => ! $result || $result['ok']];
    }

    /** Saudi numbers in international form (05XXXXXXXX -> 9665XXXXXXXX). */
    public function waNumber(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', strtr((string) $phone, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']));
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (str_starts_with($digits, '05') && strlen($digits) === 10) {
            $digits = '966'.substr($digits, 1);
        }

        return $digits;
    }
}
