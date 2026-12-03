<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\Invoice;
use App\Models\PrintTemplate;
use App\Models\Product;
use App\Models\Project;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Rules\AllowedBranch;
use App\Rules\BranchBox;
use App\Services\Accounting\DimensionPolicy;
use App\Services\Accounting\ExchangeRates;
use App\Services\AttachmentService;
use App\Services\Documents\FreeformTemplates;
use App\Services\Equipment\EquipmentInvoiceLines;
use App\Services\Saas\PlanGuard;
use App\Services\Sales\InvoiceChanges;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\PromotionEngine;
use App\Services\Tax\TaxProfile;
use App\Services\TenantManager;
use App\Services\ZatcaService;
use App\Support\BranchOptions;
use App\Support\PickerOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class InvoiceController extends Controller
{
    /**
     * Display a listing of invoices.
     */
    public function index(Request $request)
    {
        $search = $request->input('search');
        $status = $request->input('status');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        $query = Invoice::with(['customer', 'branch']);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('company_name', 'like', "%{$search}%");
                    });
            });
        }

        if ($status) {
            $query->where('payment_status', $status);
        }

        if ($dateFrom) {
            $query->whereDate('invoice_date', '>=', $dateFrom);
        }

        if ($dateTo) {
            $query->whereDate('invoice_date', '<=', $dateTo);
        }

        $yearScoped = ! $dateFrom && ! $dateTo;
        $invoices = $query->inActiveYear('invoice_date', $yearScoped)->orderBy('invoice_date', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($this->perPage($request))
            ->withQueryString();

        // Calculate summary KPI stats using aggregate queries (no full load)
        $stats = [
            'total_count' => Invoice::inActiveYear('invoice_date')->count(),
            'total_amount' => Invoice::inActiveYear('invoice_date')->sumBase('total'),
            'paid_amount' => Invoice::inActiveYear('invoice_date')->where('payment_status', 'paid')->sumBase('total'),
            'unpaid_amount' => Invoice::inActiveYear('invoice_date')->whereIn('payment_status', ['unpaid', 'partially_paid'])->sumBase('remaining_amount'),
        ];

        return Inertia::render('Sales/Invoices/Index', [
            'invoices' => $invoices,
            // Branches whose invoices may be edited / deleted (no government e-invoicing).
            'editableBranches' => Branch::query()->get()->filter(fn ($b) => ! TaxProfile::forBranch($b)->einvoicing())->pluck('id')->values(),
            'filters' => [
                'search' => $search,
                'status' => $status,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'stats' => $stats,
        ]);
    }

    /**
     * Show the form for creating a new invoice.
     */
    public function create(?Invoice $editing = null)
    {
        $tenantManager = app(TenantManager::class);
        $company = $tenantManager->getCompany();

        // First slice only; the form searches the rest via /lookup/*.
        $customers = PickerOptions::from(Customer::where('status', 'active')->orderBy('name'), ['id', 'name', 'company_name', 'tax_number', 'phone', 'current_balance']);

        $products = PickerOptions::from(Product::where('is_active', true)->with('unit:id,name_ar')->orderBy('name_ar'), ['id', 'name_ar', 'name_en', 'sku', 'barcode', 'selling_price', 'purchase_price', 'tax_rate', 'unit_id', 'category_id', 'description']);

        $categories = Category::where('is_active', true)->get(['id', 'name_ar', 'name_en']);
        if ($categories->isEmpty() && $company) {
            Category::firstOrCreate(
                ['company_id' => $company->id, 'name_ar' => 'عام'],
                ['name_en' => 'General', 'is_active' => true]
            );
            $categories = Category::where('is_active', true)->get(['id', 'name_ar', 'name_en']);
        }

        $units = Unit::all(['id', 'name_ar', 'name_en']);
        if ($units->isEmpty() && $company) {
            $defaultUnits = [
                ['name_ar' => 'حبة (قطعة)', 'name_en' => 'Piece', 'code' => 'pcs'],
                ['name_ar' => 'خدمة', 'name_en' => 'Service', 'code' => 'srv'],
                ['name_ar' => 'ساعة', 'name_en' => 'Hour', 'code' => 'hr'],
                ['name_ar' => 'طقم / مجموعة', 'name_en' => 'Set', 'code' => 'set'],
                ['name_ar' => 'متر', 'name_en' => 'Meter', 'code' => 'm'],
                ['name_ar' => 'كيلوجرام', 'name_en' => 'Kg', 'code' => 'kg'],
                ['name_ar' => 'كرتون / صندوق', 'name_en' => 'Box', 'code' => 'box'],
            ];
            foreach ($defaultUnits as $du) {
                Unit::firstOrCreate(['company_id' => $company->id, 'code' => $du['code']], $du);
            }
            $units = Unit::all(['id', 'name_ar', 'name_en']);
        }

        $branches = Branch::where('is_active', true)->get(['id', 'name_ar', 'name_en']);

        $warehouses = Warehouse::where('is_active', true)->get(['id', 'name_ar', 'name_en']);
        if ($warehouses->isEmpty() && $company) {
            Warehouse::firstOrCreate(
                ['company_id' => $company->id, 'code' => 'WH-01'],
                [
                    'name_ar' => 'المستودع الرئيسي',
                    'name_en' => 'Main Warehouse',
                    'branch_id' => $branches->first()?->id,
                    'is_main' => true,
                    'is_active' => true,
                ]
            );
            $warehouses = Warehouse::where('is_active', true)->get(['id', 'name_ar', 'name_en']);
        }

        // Preview only; the definitive number is reserved when the invoice is saved.
        $suggestedNumber = $this->peekNumber('sales_invoice');

        $bankAccounts = BankAccount::withLedgerBalances(BankAccount::where('company_id', $company?->id)
            ->where('is_active', true)
            ->with('account')
            ->orderBy('type')
            ->orderBy('name')
            ->get());

        return Inertia::render('Sales/Invoices/Create', [
            'customers' => $customers,
            'products' => $products,
            'suggestedSku' => $this->peekNumber('product'), // the new-product dialog's code, as on the product page
            'categories' => $categories,
            'units' => $units,
            'warehouses' => $warehouses,
            ...BranchOptions::forUser(),
            'bankAccounts' => $bankAccounts,
            'suggestedNumber' => $suggestedNumber,
            'company' => $company,
            'defaultTaxRate' => TaxProfile::rate(),
            'costCenters' => CostCenter::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name_ar']),
            'projects' => Project::orderBy('name')->get(['id', 'name']),
            'dimensionPolicy' => app(DimensionPolicy::class)->modes(),
            // The equipment that can be invoiced (null when the module is off or the user may not bill rent).
            'equipment' => ! $editing && $this->mayBillEquipment()
                ? Equipment::where('status', '!=', 'out_of_service')->orderBy('code')->get(['id', 'code', 'name', 'status', 'hourly_rate', 'daily_rate', 'monthly_rate'])
                : null,
            'invoice' => $editing?->load('items', 'customer:id,name,company_name,tax_number,phone,current_balance'),
        ]);
    }

    /** The equipment module runs here (plan, switch, branch) and the user may bill rent. */
    protected function mayBillEquipment(): bool
    {
        $company = app(TenantManager::class)->getCompany();
        $user = auth()->user();

        return $company && $user && app(PlanGuard::class)->hasModuleHere($company, 'equipment')
            && ($user->isCompanyOwner() || $user->can('equipment.rentals.bill'));
    }

    protected function validateInvoice(Request $request): array
    {
        return $request->validate([
            'customer_id' => 'required|tenant_exists:customers,id',
            'branch_id' => ['nullable', 'tenant_exists:branches,id', new AllowedBranch],
            'invoice_number' => 'nullable|string|max:50', // ignored: assigned by the system
            'reference_number' => 'nullable|string|max:50',
            'invoice_date' => 'required|date|before_or_equal:today',
            'due_date' => 'nullable|date',
            'supply_date' => 'nullable|date',
            'payment_method' => 'required|string|in:cash,card,bank_transfer,credit',
            'payment_status' => 'required|string|in:paid,partially_paid,unpaid',
            // The branch the invoice is saved in (InvoiceService::create): the form's, else the top bar's.
            'bank_account_id' => ['nullable', BranchBox::of(fn () => $request->input('branch_id'))],
            'warehouse_id' => 'nullable|tenant_exists:warehouses,id',
            'paid_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'terms' => 'nullable|string',
            'salesperson_id' => 'nullable|tenant_exists:users,id',
            'cost_center_id' => 'nullable|tenant_exists:cost_centers,id',
            'project_id' => 'nullable|tenant_exists:projects,id',
            'invoice_type' => 'nullable|in:standard,simplified',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|integer|tenant_exists:products,id',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.batch_id' => 'nullable|integer',
            'items.*.serials' => 'nullable|array',
            'items.*.serials.*' => 'string|max:150',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.description' => 'nullable|string',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.tax_rate' => 'nullable|numeric|min:0',
            // Rent of equipment already added, over a period (equipment module).
            'items.*.equipment_id' => 'nullable|integer|tenant_exists:equipment,id',
            'items.*.period_from' => 'required_with:items.*.equipment_id|nullable|date',
            'items.*.period_to' => 'required_with:items.*.equipment_id|nullable|date|after_or_equal:items.*.period_from',
            'items.*.billing_basis' => 'required_with:items.*.equipment_id|nullable|in:hourly,daily,monthly',
        ] + ExchangeRates::rules());
    }

    /** Edit (branches without government e-invoicing only): the create form, filled. */
    public function edit(Invoice $invoice, InvoiceChanges $changes)
    {
        if ($reason = $changes->blocker($invoice)) {
            return redirect()->route('sales.invoices.show', $invoice->id)->with('error', $reason);
        }

        return $this->create($invoice);
    }

    public function update(Request $request, Invoice $invoice, InvoiceChanges $changes)
    {
        $validated = $this->validateInvoice($request);
        if (app(EquipmentInvoiceLines::class)->hasEquipmentLines($validated['items'])) {
            return back()->withErrors(['items' => 'فوترة المعدات تُضاف عند إنشاء الفاتورة فقط.']);
        }
        [$validated['items']] = app(PromotionEngine::class)->apply($validated['items'], (int) $validated['customer_id'], 'invoice', $validated['invoice_date'] ?? null);
        $changes->update($invoice, collect($validated)->except('items')->all(), $validated['items'], ['dimensions' => true]);

        return redirect()->route('sales.invoices.show', $invoice->id)->with('success', 'تم تعديل الفاتورة وإعادة ترحيلها');
    }

    /**
     * Store a newly created invoice with ZATCA QR Code.
     */
    public function store(Request $request)
    {
        $validated = $this->validateInvoice($request);

        [$validated['items'], $promotions] = app(PromotionEngine::class)->apply($validated['items'], (int) $validated['customer_id'], 'invoice', $validated['invoice_date'] ?? null);

        // Rent lines: only where the equipment module is on and the user may bill rent; the periods are recorded with the invoice.
        $equipmentLines = app(EquipmentInvoiceLines::class);
        $withEquipment = $equipmentLines->hasEquipmentLines($validated['items']);
        if ($withEquipment) {
            abort_unless($this->mayBillEquipment(), 403, 'لا يمكن فوترة معدات: الوحدة غير مفعّلة أو لا تملك صلاحية فوترة التأجير.');
            $validated['items'] = $equipmentLines->prepare($validated['items']);
        }

        $invoice = DB::transaction(function () use ($validated, $equipmentLines, $withEquipment) {
            $invoice = app(InvoiceService::class)->create(
                collect($validated)->except('items')->all(),
                $validated['items'],
                ['dimensions' => true],
            );
            if ($withEquipment) {
                $equipmentLines->record($invoice);
            }

            return $invoice;
        });
        app(AttachmentService::class)->claim($request, $invoice, 'invoice');

        return redirect()->route('sales.invoices.show', $invoice->id)->with('success', 'تم إنشاء الفاتورة الضريبية بنجاح وفق متطلبات هيئة الزكاة'.($promotions ? ' (طُبِّق عرض: '.implode('، ', $promotions).')' : ''));
    }

    /**
     * Display the specified invoice (ZATCA Tax Invoice View).
     */
    public function show(Request $request, Invoice $invoice)
    {
        // Verify tenant ownership
        $tenantManager = app(TenantManager::class);
        if ($tenantManager->hasTenant() && $invoice->company_id !== $tenantManager->getTenantId()) {
            abort(403, 'غير مصرح لك بالوصول إلى هذه الفاتورة.');
        }

        $invoice->load(['customer', 'branch', 'items', 'user', 'company']);
        $company = $tenantManager->getCompany();
        $zatcaPhase = ZatcaService::getActivePhase($invoice->company_id);

        $templates = PrintTemplate::where('company_id', $invoice->company_id)
            ->orWhereNull('company_id')
            ->get();

        $selectedTemplateId = $request->input('template_id');
        $template = null;
        if ($selectedTemplateId) {
            $template = $templates->firstWhere('id', (int) $selectedTemplateId);
        }
        if (! $template) {
            $template = $templates->where('template_type', 'invoice')->where('is_default', true)->first(fn ($t) => FreeformTemplates::isFreeform($t))
                ?? $templates->where('template_type', 'invoice_a4')->where('is_default', true)->first()
                ?? $templates->firstWhere('template_type', 'invoice_a4')
                ?? $templates->first();
        }

        return Inertia::render('Sales/Invoices/Show', [
            'invoice' => $invoice,
            'company' => $company,
            'template' => $template,
            'templates' => $templates,
            'zatcaPhase' => $zatcaPhase,
            // Null when the invoice may be edited / deleted (no e-invoicing in its branch, nothing depends on it).
            'changeBlocker' => app(InvoiceChanges::class)->blocker($invoice),
        ]);
    }

    /**
     * Print view for the invoice.
     */
    public function print(Request $request, Invoice $invoice)
    {
        // Verify tenant ownership
        $tenantManager = app(TenantManager::class);
        if ($tenantManager->hasTenant() && $invoice->company_id !== $tenantManager->getTenantId()) {
            abort(403, 'غير مصرح لك بالوصول إلى هذه الفاتورة.');
        }

        $invoice->load(['customer', 'branch', 'items', 'user', 'company']);
        $company = $tenantManager->getCompany();

        $templates = PrintTemplate::where('company_id', $invoice->company_id)
            ->orWhereNull('company_id')
            ->get();

        $selectedTemplateId = $request->input('template_id');
        $template = null;
        if ($selectedTemplateId) {
            $template = $templates->firstWhere('id', (int) $selectedTemplateId);
        }
        if (! $template) {
            $template = $templates->where('template_type', 'invoice_a4')->where('is_default', true)->first()
                ?? $templates->firstWhere('template_type', 'invoice_a4')
                ?? $templates->first();
        }

        return Inertia::render('Sales/Invoices/Print', [
            'invoice' => $invoice,
            'company' => $company,
            'template' => $template,
            'templates' => $templates,
        ]);
    }

    /**
     * Remove the specified invoice (Blocked by accounting & ZATCA regulations).
     */
    public function destroy(Invoice $invoice, InvoiceChanges $changes)
    {
        if ($reason = $changes->blocker($invoice)) {
            return redirect()->route('sales.invoices.show', $invoice->id)->with('error', $reason);
        }
        $changes->delete($invoice);

        return redirect()->route('sales.invoices.index')->with('success', 'تم حذف الفاتورة وعكس قيدها وإرجاع المخزون');
    }
}
