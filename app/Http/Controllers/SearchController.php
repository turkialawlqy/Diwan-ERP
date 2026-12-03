<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AdminRequest;
use App\Models\Booking;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\CustomerPackage;
use App\Models\CustomerSubscription;
use App\Models\CustomerVehicle;
use App\Models\Employee;
use App\Models\EquipmentPreparation;
use App\Models\EquipmentRentalContract;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Lease;
use App\Models\PatientFile;
use App\Models\PaymentRequest;
use App\Models\Product;
use App\Models\Project;
use App\Models\Property;
use App\Models\PropertyUnit;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\Revenue;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\Ticket;
use App\Models\WorkOrder;
use App\Services\Saas\PlanGuard;
use App\Services\TenantManager;
use Illuminate\Http\Request;

/**
 * Global search palette: a few matches per kind of record, only for the kinds the
 * user may view; `kind` narrows it to one kind (more rows). Tenant (and branch)
 * scopes apply through the models. To make a new record searchable, add it to kinds().
 */
class SearchController extends Controller
{
    public const PER_GROUP = 5;

    public const PER_KIND = 20;

    public function __invoke(Request $request)
    {
        $term = trim((string) $request->query('q', ''));
        $kinds = $this->kinds();
        $only = $request->query('kind');
        if (mb_strlen($term) < 2) {
            return response()->json(['groups' => [], 'kinds' => $this->visibleKinds($request, $kinds)]);
        }

        $like = '%'.addcslashes($term, '%_\\').'%';
        $user = $request->user();
        $groups = [];

        foreach ($kinds as $key => $kind) {
            if (($only && $only !== $key) || ! $user->can($kind['permission']) || $this->moduleOff($kind['permission'])) {
                continue;
            }
            $rows = $kind['query']($like, $term)->take($only ? self::PER_KIND : self::PER_GROUP)->get();
            if ($rows->isNotEmpty()) {
                $groups[] = ['key' => $key, 'label' => $kind['label'], 'items' => $rows->map(fn ($row) => $kind['present']($row))->all()];
            }
        }

        return response()->json(['groups' => $groups, 'kinds' => $this->visibleKinds($request, $kinds)]);
    }

    /** @return array<int, array{key: string, label: string}> the kinds the user may search (the palette's chips) */
    protected function visibleKinds(Request $request, array $kinds): array
    {
        return collect($kinds)->filter(fn ($k) => $request->user()->can($k['permission']) && ! $this->moduleOff($k['permission']))
            ->map(fn ($k, $key) => ['key' => $key, 'label' => $k['label']])->values()->all();
    }

    /** key => label, permission, query($like, $term), present($row) → title, code, subtitle, url */
    /** The kind's module is off for the company, its plan or the working branch. */
    protected function moduleOff(string $permission): bool
    {
        $company = app(TenantManager::class)->getCompany();

        return $company && app(PlanGuard::class)->permissionUnavailable($company, $permission);
    }

    protected function kinds(): array
    {
        return [
            'payment_requests' => [
                'label' => 'طلبات الصرف', 'permission' => 'finance.payment_requests.view',
                'query' => fn ($like) => PaymentRequest::query()->with(['supplier:id,name', 'employee:id,name'])
                    ->where(fn ($q) => $q->where('request_number', 'like', $like)->orWhere('purpose', 'like', $like)->orWhere('payee_name', 'like', $like)->orWhereHas('supplier', fn ($c) => $c->where('name', 'like', $like)))
                    ->latest('id')->select('id', 'request_number', 'purpose', 'amount', 'status', 'supplier_id', 'employee_id', 'payee_name'),
                'present' => fn ($r) => ['title' => $r->purpose, 'code' => (string) $r->request_number, 'subtitle' => $r->payeeLabel().' · '.number_format((float) $r->amount, 2).' · '.$r->status, 'url' => route('finance.payment-requests.show', $r->id)],
            ],
            'equipment_preparations' => [
                'label' => 'تحضير المعدات', 'permission' => 'equipment.preparations.view',
                'query' => fn ($like) => EquipmentPreparation::query()->with('equipment:id,code,name')
                    ->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('operator', 'like', $like)->orWhereHas('equipment', fn ($c) => $c->where('code', 'like', $like)->orWhere('name', 'like', $like)))
                    ->latest('prep_date')->select('id', 'number', 'equipment_id', 'prep_date', 'status', 'operator'),
                'present' => fn ($r) => ['title' => $r->number.' — '.($r->equipment?->name ?? ''), 'code' => (string) $r->number, 'subtitle' => $r->prep_date->format('Y-m-d').' · '.(EquipmentPreparation::STATUSES[$r->status] ?? $r->status), 'url' => route('equipment.preparations.edit', $r->id)],
            ],
            'equipment_contracts' => [
                'label' => 'عقود تأجير المعدات', 'permission' => 'equipment.rentals.view',
                'query' => fn ($like) => EquipmentRentalContract::query()->with(['customer:id,name', 'project:id,code,name'])
                    ->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('site', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)))
                    ->latest('id')->select('id', 'number', 'type', 'customer_id', 'project_id', 'site', 'start_date', 'status'),
                'present' => fn ($r) => ['title' => $r->number.' — '.($r->type === 'customer' ? $r->customer?->name : $r->project?->name), 'code' => (string) $r->number, 'subtitle' => $r->start_date->format('Y-m-d').' · '.($r->status === 'active' ? 'جارٍ' : 'منتهٍ'), 'url' => route('equipment.contracts.show', $r->id)],
            ],
            'customers' => [
                'label' => 'العملاء', 'permission' => 'sales.clients.view',
                'query' => fn ($like) => Customer::query()
                    ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('tax_number', 'like', $like))
                    ->orderBy('name')->select('id', 'name', 'code', 'phone'),
                'present' => fn ($r) => ['title' => $r->name, 'code' => (string) $r->code, 'subtitle' => (string) $r->phone, 'url' => route('sales.clients.show', $r->id)],
            ],
            'contracts' => [
                'label' => 'العقود', 'permission' => 'contracts.contracts.view',
                'query' => fn ($like) => Contract::query()->with(['customer:id,name', 'supplier:id,name'])
                    ->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('title', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))->orWhereHas('supplier', fn ($c) => $c->where('name', 'like', $like)))
                    ->latest('id')->select('id', 'number', 'title', 'status', 'customer_id', 'supplier_id', 'party_type'),
                'present' => fn ($r) => ['title' => $r->title, 'code' => (string) $r->number, 'subtitle' => ($r->partyName() ?? '').' · '.(Contract::STATUSES[$r->status] ?? $r->status), 'url' => route('contracts.show', $r->id)],
            ],
            'bookings' => [
                'label' => 'الحجوزات', 'permission' => 'bookings.bookings.view',
                'query' => fn ($like) => Booking::query()->with(['customer:id,name', 'service:id,name'])
                    ->where(fn ($q) => $q->where('number', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)))
                    ->latest('starts_at')->select('id', 'number', 'customer_id', 'bookable_service_id', 'starts_at', 'status'),
                'present' => fn ($r) => ['title' => $r->number.' — '.($r->customer?->name ?? ''), 'code' => (string) $r->number, 'subtitle' => ($r->service?->name ?? '').' · '.$r->starts_at->format('Y-m-d H:i').' · '.(Booking::STATUSES[$r->status] ?? $r->status), 'url' => route('bookings.show', $r->id)],
            ],
            'patients' => [
                'label' => 'ملفات المرضى', 'permission' => 'clinic.patients.view',
                'query' => fn ($like) => PatientFile::query()->with('customer:id,name,phone')
                    ->where(fn ($q) => $q->where('file_number', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)->orWhere('phone', 'like', $like)))
                    ->latest('id')->select('id', 'file_number', 'customer_id'),
                'present' => fn ($r) => ['title' => $r->customer?->name ?? $r->file_number, 'code' => (string) $r->file_number, 'subtitle' => (string) $r->customer?->phone, 'url' => route('clinic.patients.show', $r->id)],
            ],
            'vehicles' => [
                'label' => 'مركبات العملاء', 'permission' => 'workshop.vehicles.view',
                'query' => fn ($like) => CustomerVehicle::query()->with('customer:id,name')
                    ->where(fn ($q) => $q->where('plate', 'like', $like)->orWhere('vin', 'like', $like)->orWhere('model', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)))
                    ->latest('id')->select('id', 'plate', 'make', 'model', 'year', 'customer_id'),
                'present' => fn ($r) => ['title' => $r->label(), 'code' => (string) $r->plate, 'subtitle' => (string) $r->customer?->name, 'url' => route('workshop.vehicles.show', $r->id)],
            ],
            'leases' => [
                'label' => 'عقود الإيجار', 'permission' => 'real_estate.leases.view',
                'query' => fn ($like) => Lease::query()->with(['customer:id,name', 'unit:id,unit_number,property_id'])
                    ->where(fn ($q) => $q->where('number', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))->orWhereHas('unit', fn ($u) => $u->where('unit_number', 'like', $like)))
                    ->latest('id')->select('id', 'number', 'customer_id', 'property_unit_id', 'status'),
                'present' => fn ($r) => ['title' => $r->number.' — '.($r->customer?->name ?? ''), 'code' => (string) $r->number, 'subtitle' => 'وحدة '.($r->unit?->unit_number ?? '').' · '.(Lease::STATUSES[$r->status] ?? $r->status), 'url' => route('real-estate.leases.show', $r->id)],
            ],
            'properties' => [
                'label' => 'العقارات', 'permission' => 'real_estate.properties.view',
                'query' => fn ($like) => Property::query()->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('address', 'like', $like))->orderBy('name')->select('id', 'name', 'address'),
                'present' => fn ($r) => ['title' => $r->name, 'code' => '', 'subtitle' => (string) $r->address, 'url' => route('real-estate.properties.show', $r->id)],
            ],
            'property_units' => [
                'label' => 'الوحدات العقارية', 'permission' => 'real_estate.units.view',
                'query' => fn ($like) => PropertyUnit::query()->with('property:id,name')->where('unit_number', 'like', $like)->orderBy('unit_number')->select('id', 'property_id', 'unit_number', 'status'),
                'present' => fn ($r) => ['title' => ($r->property?->name ?? '').' — '.$r->unit_number, 'code' => (string) $r->unit_number, 'subtitle' => PropertyUnit::STATUSES[$r->status] ?? $r->status, 'url' => route('real-estate.properties.show', $r->property_id)],
            ],
            'customer_packages' => [
                'label' => 'باقات العملاء', 'permission' => 'bookings.packages.view',
                'query' => fn ($like) => CustomerPackage::query()->with('customer:id,name')->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('name', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)))->latest('id')->select('id', 'number', 'name', 'customer_id', 'status'),
                'present' => fn ($r) => ['title' => $r->name.' — '.($r->customer?->name ?? ''), 'code' => (string) $r->number, 'subtitle' => (string) $r->status, 'url' => route('bookings.customer-packages.show', $r->id)],
            ],
            'work_orders' => [
                'label' => 'أوامر العمل', 'permission' => 'work_orders.orders.view',
                'query' => fn ($like) => WorkOrder::query()->with('customer:id,name')
                    ->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('title', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)))
                    ->latest('id')->select('id', 'number', 'title', 'customer_id', 'status'),
                'present' => fn ($r) => ['title' => $r->title, 'code' => (string) $r->number, 'subtitle' => ($r->customer?->name ?? '').' · '.(WorkOrder::STATUSES[$r->status] ?? $r->status), 'url' => route('work-orders.show', $r->id)],
            ],
            'tickets' => [
                'label' => 'تذاكر الدعم', 'permission' => 'support.tickets.view',
                'query' => fn ($like) => Ticket::query()->with('customer:id,name')
                    ->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('subject', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)))
                    ->latest('id')->select('id', 'number', 'subject', 'customer_id', 'status'),
                'present' => fn ($r) => ['title' => $r->subject, 'code' => (string) $r->number, 'subtitle' => ($r->customer?->name ?? '').' · '.(Ticket::STATUSES[$r->status] ?? $r->status), 'url' => route('support.tickets.show', $r->id)],
            ],
            'subscriptions' => [
                'label' => 'اشتراكات العملاء', 'permission' => 'sales.subscriptions.view',
                'query' => fn ($like) => CustomerSubscription::query()->with('customer:id,name')
                    ->where(fn ($q) => $q->where('number', 'like', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)))
                    ->latest('id')->select('id', 'number', 'customer_id', 'status'),
                'present' => fn ($r) => ['title' => $r->number.' — '.($r->customer?->name ?? ''), 'code' => (string) $r->number, 'subtitle' => CustomerSubscription::STATUSES[$r->status] ?? $r->status, 'url' => route('sales.subscriptions.show', $r->id)],
            ],
            'suppliers' => [
                'label' => 'الموردون', 'permission' => 'purchases.suppliers.view',
                'query' => fn ($like) => Supplier::query()
                    ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('tax_number', 'like', $like))
                    ->orderBy('name')->select('id', 'name', 'code', 'phone'),
                'present' => fn ($r) => ['title' => $r->name, 'code' => (string) $r->code, 'subtitle' => (string) $r->phone, 'url' => route('purchases.suppliers.index', ['search' => $r->name])],
            ],
            'products' => [
                'label' => 'الأصناف', 'permission' => 'inventory.products.view',
                'query' => fn ($like, $term) => Product::query()
                    ->where(fn ($q) => $q->where('name_ar', 'like', $like)->orWhere('name_en', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', $term))
                    ->orderBy('name_ar')->select('id', 'name_ar', 'sku'),
                'present' => fn ($r) => ['title' => $r->name_ar, 'code' => (string) $r->sku, 'subtitle' => '', 'url' => route('inventory.products.show', $r->id)],
            ],
            'invoices' => [
                'label' => 'فواتير المبيعات', 'permission' => 'sales.invoices.view',
                'query' => fn ($like) => Invoice::query()->with('customer:id,name')
                    ->where('invoice_number', 'like', $like)->latest('id')->select('id', 'invoice_number', 'customer_id', 'total', 'invoice_date'),
                'present' => fn ($r) => ['title' => $r->customer?->name ?? $r->invoice_number, 'code' => $r->invoice_number, 'subtitle' => number_format((float) $r->total, 2), 'url' => route('sales.invoices.show', $r->id)],
            ],
            'purchase_invoices' => [
                'label' => 'فواتير المشتريات', 'permission' => 'purchases.invoices.view',
                'query' => fn ($like) => PurchaseInvoice::query()->with('supplier:id,name')
                    ->where(fn ($q) => $q->where('invoice_number', 'like', $like)->orWhere('supplier_invoice_number', 'like', $like))
                    ->latest('id')->select('id', 'invoice_number', 'supplier_invoice_number', 'supplier_id', 'total', 'invoice_date'),
                'present' => fn ($r) => ['title' => $r->supplier?->name ?? $r->invoice_number, 'code' => $r->invoice_number, 'subtitle' => trim(($r->supplier_invoice_number ?? '').' '.number_format((float) $r->total, 2)), 'url' => route('purchases.invoices.show', $r->id)],
            ],
            'quotations' => [
                'label' => 'عروض الأسعار', 'permission' => 'sales.quotations.view',
                'query' => fn ($like) => Quotation::query()->with('customer:id,name')->where('quotation_number', 'like', $like)->latest('id')->select('id', 'quotation_number', 'customer_id', 'total'),
                'present' => fn ($r) => ['title' => $r->customer?->name ?? $r->quotation_number, 'code' => $r->quotation_number, 'subtitle' => number_format((float) $r->total, 2), 'url' => route('sales.quotations.show', $r->id)],
            ],
            'sales_orders' => [
                'label' => 'أوامر البيع', 'permission' => 'sales.orders.view',
                'query' => fn ($like) => SalesOrder::query()->with('customer:id,name')->where('order_number', 'like', $like)->latest('id')->select('id', 'order_number', 'customer_id', 'total'),
                'present' => fn ($r) => ['title' => $r->customer?->name ?? $r->order_number, 'code' => $r->order_number, 'subtitle' => number_format((float) $r->total, 2), 'url' => route('sales.orders.show', $r->id)],
            ],
            'purchase_orders' => [
                'label' => 'أوامر الشراء', 'permission' => 'purchases.orders.view',
                'query' => fn ($like) => PurchaseOrder::query()->with('supplier:id,name')->where('order_number', 'like', $like)->latest('id')->select('id', 'order_number', 'supplier_id', 'total'),
                'present' => fn ($r) => ['title' => $r->supplier?->name ?? $r->order_number, 'code' => $r->order_number, 'subtitle' => number_format((float) $r->total, 2), 'url' => route('purchases.orders.show', $r->id)],
            ],
            'journals' => [
                'label' => 'القيود اليومية', 'permission' => 'accounting.journals.view',
                'query' => fn ($like) => JournalEntry::query()
                    ->where(fn ($q) => $q->where('entry_number', 'like', $like)->orWhere('description', 'like', $like)->orWhere('reference', 'like', $like))
                    ->latest('id')->select('id', 'entry_number', 'description', 'reference'),
                'present' => fn ($r) => ['title' => $r->description, 'code' => $r->entry_number, 'subtitle' => (string) $r->reference, 'url' => route('accounting.journals.show', $r->id)],
            ],
            'accounts' => [
                'label' => 'دليل الحسابات', 'permission' => 'accounting.accounts.view',
                'query' => fn ($like) => Account::query()->where(fn ($q) => $q->where('code', 'like', $like)->orWhere('name_ar', 'like', $like)->orWhere('name_en', 'like', $like))
                    ->orderBy('code')->select('id', 'code', 'name_ar'),
                'present' => fn ($r) => ['title' => $r->name_ar, 'code' => $r->code, 'subtitle' => '', 'url' => route('accounting.accounts.edit', $r->id)],
            ],
            'expenses' => [
                'label' => 'سندات الصرف', 'permission' => 'finance.expenses.view',
                'query' => fn ($like) => Expense::query()->where(fn ($q) => $q->where('expense_number', 'like', $like)->orWhere('title', 'like', $like))
                    ->latest('id')->select('id', 'expense_number', 'title', 'amount'),
                'present' => fn ($r) => ['title' => $r->title, 'code' => (string) $r->expense_number, 'subtitle' => number_format((float) $r->amount, 2), 'url' => route('finance.expenses.index', ['search' => $r->expense_number])],
            ],
            'revenues' => [
                'label' => 'سندات القبض', 'permission' => 'finance.revenues.view',
                'query' => fn ($like) => Revenue::query()->where(fn ($q) => $q->where('revenue_number', 'like', $like)->orWhere('title', 'like', $like))
                    ->latest('id')->select('id', 'revenue_number', 'title', 'amount'),
                'present' => fn ($r) => ['title' => $r->title, 'code' => (string) $r->revenue_number, 'subtitle' => number_format((float) $r->amount, 2), 'url' => route('finance.revenues.index', ['search' => $r->revenue_number])],
            ],
            'projects' => [
                'label' => 'المشاريع', 'permission' => 'projects.projects.view',
                'query' => fn ($like) => Project::query()->where(fn ($q) => $q->where('code', 'like', $like)->orWhere('name', 'like', $like)->orWhere('contract_number', 'like', $like))
                    ->orderBy('name')->select('id', 'code', 'name'),
                'present' => fn ($r) => ['title' => $r->name, 'code' => $r->code, 'subtitle' => '', 'url' => route('projects.show', $r->id)],
            ],
            'admin_requests' => [
                'label' => 'الطلبات الإدارية', 'permission' => 'hr.admin_requests.view',
                'query' => fn ($like) => AdminRequest::query()->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('title', 'like', $like))->orderByDesc('id')->select('id', 'number', 'title', 'status'),
                'present' => fn ($r) => ['title' => $r->title, 'code' => (string) $r->number, 'subtitle' => AdminRequest::STATUSES[$r->status] ?? '', 'url' => route('hr.admin-requests.show', $r->id)],
            ],
            'employees' => [
                'label' => 'الموظفون', 'permission' => 'hr.employees.view',
                'query' => fn ($like) => Employee::query()
                    ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('employee_number', 'like', $like)->orWhere('national_id', 'like', $like))
                    ->orderBy('name')->select('id', 'name', 'employee_number', 'job_title'),
                'present' => fn ($r) => ['title' => $r->name, 'code' => (string) $r->employee_number, 'subtitle' => (string) $r->job_title, 'url' => route('hr.employees.show', $r->id)],
            ],
        ];
    }
}
