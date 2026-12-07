<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Crm\LeadController;
use App\Models\Account;
use App\Models\AssetCategory;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Lead;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Rules\TaxNumber;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\ChartPolicy;
use App\Services\Accounting\DepreciationService;
use App\Services\Accounting\DocumentPoster;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\PostingService;
use App\Services\Documents\DocumentNumberService;
use App\Services\Finance\BankAccountService;
use App\Services\HR\BankSalaryFormats;
use App\Services\Imports\LineImporter;
use App\Services\Inventory\DocumentStock;
use App\Services\Inventory\StockService;
use App\Services\Purchases\SupplierPaymentAllocator;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\QuotationService;
use App\Services\Sales\SalesCycleService;
use App\Services\Tax\TaxProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bulk import (CSV / Excel) and streaming CSV export of master data, and the
 * opening balances of a company moving onto the system (party balances,
 * opening stock and the opening trial balance).
 */
class DataTransferController extends Controller
{
    public const MAX_IMPORT_ROWS = 5000;

    /** Columns read as dates (Excel keeps dates as day numbers). */
    protected const DATE_COLUMNS = ['date', 'valid_until', 'hire_date', 'acquisition_date', 'contract_end', 'birth_date', 'id_expiry'];

    /** Import-only columns that post an opening balance instead of being stored as-is. */
    protected const OPENING_COLUMNS = ['opening_balance', 'opening_quantity', 'opening_cost', 'warehouse_code'];

    /**
     * Accounts whose balance is the sum of a sub-ledger (customers, suppliers,
     * stock): their opening balances come from those imports so the
     * sub-ledger and the account agree.
     */
    protected const CONTROL_ROLES = ['receivables' => 'العملاء', 'payables' => 'الموردون', 'inventory' => 'الأصناف', 'grni' => 'الأصناف'];

    protected function definitions(): array
    {
        return [
            'customers' => [
                'label' => 'العملاء', 'model' => Customer::class, 'permission' => ['view' => 'sales.clients.view', 'create' => 'sales.clients.create'],
                'columns' => ['code', 'name', 'company_name', 'customer_type', 'tax_number', 'commercial_registration', 'phone', 'email', 'street_name', 'building_number', 'district', 'city', 'postal_code', 'credit_limit', 'opening_balance'],
                'rules' => ['name' => 'required|string|max:255', 'customer_type' => 'nullable|in:individual,commercial,government', 'tax_number' => ['nullable', 'string', 'max:50', new TaxNumber],
                    'email' => 'nullable|email', 'credit_limit' => 'nullable|numeric|min:0', 'opening_balance' => 'nullable|numeric'],
                'defaults' => ['customer_type' => 'commercial', 'status' => 'active'],
                'key' => 'code', 'number' => 'customer',
            ],
            'suppliers' => [
                'label' => 'الموردون', 'model' => Supplier::class, 'permission' => ['view' => 'purchases.suppliers.view', 'create' => 'purchases.suppliers.create'],
                'columns' => ['name', 'company_name', 'tax_number', 'phone', 'email', 'address', 'opening_balance'],
                'rules' => ['name' => 'required|string|max:255', 'tax_number' => ['nullable', 'string', 'max:50', new TaxNumber], 'email' => 'nullable|email', 'opening_balance' => 'nullable|numeric'],
                'defaults' => ['status' => 'active'],
                'key' => null, 'number' => null,
            ],
            'products' => [
                'label' => 'الأصناف', 'model' => Product::class, 'permission' => ['view' => 'inventory.products.view', 'create' => 'inventory.products.create'],
                'columns' => ['sku', 'barcode', 'name_ar', 'name_en', 'type', 'selling_price', 'purchase_price', 'tax_rate', 'vat_category', 'vat_exemption_code', 'reorder_level', 'opening_quantity', 'opening_cost', 'warehouse_code'],
                'rules' => ['name_ar' => 'required|string|max:255', 'type' => 'nullable|in:product,service', 'selling_price' => 'required|numeric|min:0',
                    'purchase_price' => 'nullable|numeric|min:0', 'tax_rate' => 'nullable|numeric|min:0|max:100', 'reorder_level' => 'nullable|numeric|min:0',
                    'vat_category' => 'nullable|in:S,Z,E,O', 'vat_exemption_code' => ['nullable', Rule::in(collect(config('zatca.exemption_reasons'))->flatMap(fn ($r) => array_keys($r))->all())],
                    'opening_quantity' => 'nullable|numeric|min:0', 'opening_cost' => 'nullable|numeric|min:0', 'warehouse_code' => 'nullable|string|max:50'],
                'defaults' => ['type' => 'product', 'track_inventory' => true, 'is_active' => true, 'tax_rate' => TaxProfile::rate()],
                'key' => 'sku', 'number' => 'product',
            ],
            'employees' => [
                'label' => 'الموظفون', 'model' => Employee::class, 'permission' => ['view' => 'hr.employees.view', 'create' => 'hr.employees.create'], 'handler' => 'importEmployees',
                'export_columns' => ['employee_number', 'name', 'nationality', 'national_id', 'job_title', 'department', 'hire_date', 'status'],
                'columns' => ['employee_number', 'name', 'nationality', 'id_type', 'national_id', 'job_title', 'department', 'hire_date', 'contract_type', 'contract_end',
                    'phone', 'email', 'gosi_number', 'basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowances', 'iban'],
                'rules' => ['employee_number' => 'nullable|string|max:30', 'name' => 'required|string|max:255', 'nationality' => 'required|string|size:2',
                    'id_type' => 'nullable|in:national_id,iqama,border_number', 'national_id' => 'nullable|string|max:20', 'job_title' => 'required|string|max:255',
                    'department' => 'nullable|string|max:255', 'hire_date' => 'required|date', 'contract_type' => 'nullable|in:limited,unlimited', 'contract_end' => 'nullable|date|after:hire_date',
                    'phone' => 'nullable|string|max:20', 'email' => 'nullable|email', 'gosi_number' => 'nullable|string|max:30',
                    'basic_salary' => 'nullable|numeric|min:0', 'housing_allowance' => 'nullable|numeric|min:0', 'transport_allowance' => 'nullable|numeric|min:0',
                    'other_allowances' => 'nullable|numeric|min:0', 'iban' => 'nullable|string|max:34'],
            ],
            'accounts' => [
                'label' => 'دليل الحسابات', 'model' => Account::class, 'permission' => ['view' => 'accounting.accounts.view', 'create' => 'accounting.accounts.create'], 'handler' => 'importAccounts',
                'export_columns' => ['code', 'name_ar', 'name_en', 'type', 'nature', 'is_parent', 'balance'],
                'columns' => ['code', 'name_ar', 'name_en', 'type', 'nature', 'parent_code', 'cash_flow_category'],
                'rules' => ['code' => 'required|string|max:50', 'name_ar' => 'required|string|max:255', 'name_en' => 'nullable|string|max:255',
                    'type' => 'nullable|in:asset,liability,equity,revenue,expense', 'nature' => 'nullable|in:debit,credit', 'parent_code' => 'nullable|string|max:50',
                    'cash_flow_category' => 'nullable|in:operating,investing,financing'],
            ],
            'fixed_assets' => [
                'label' => 'الأصول الثابتة', 'model' => FixedAsset::class, 'permission' => ['view' => 'accounting.fixed_assets.view', 'create' => 'accounting.fixed_assets.create'], 'handler' => 'importFixedAssets',
                'export_columns' => ['code', 'name_ar', 'acquisition_date', 'cost', 'salvage_value', 'useful_life_months', 'accumulated_depreciation', 'accumulated_impairment', 'status'],
                'columns' => ['code', 'name_ar', 'category', 'acquisition_date', 'cost', 'salvage_value', 'useful_life_months', 'opening_accumulated', 'total_units', 'unit_label', 'serial_number', 'location'],
                'rules' => ['code' => 'required|string|max:50', 'name_ar' => 'required|string|max:255', 'category' => 'required|string|max:255', 'acquisition_date' => 'required|date',
                    'cost' => 'required|numeric|gt:0', 'salvage_value' => 'nullable|numeric|min:0', 'useful_life_months' => 'nullable|integer|min:1|max:1200',
                    'opening_accumulated' => 'nullable|numeric|min:0', 'total_units' => 'nullable|numeric|gt:0', 'unit_label' => 'nullable|string|max:20',
                    'serial_number' => 'nullable|string|max:100', 'location' => 'nullable|string|max:255'],
            ],
            'quotations' => [
                'label' => 'عروض الأسعار', 'permission' => ['view' => 'sales.quotations.create', 'create' => 'sales.quotations.create'], 'import_only' => true,
                'columns' => ['quotation_ref', 'customer_code', 'customer_name', 'date', 'valid_until', 'notes', 'code', 'name', 'quantity', 'unit_price', 'discount', 'tax_rate'],
                'rules' => ['quotation_ref' => 'required|string|max:50', 'customer_code' => 'nullable|string|max:50', 'customer_name' => 'nullable|string|max:255',
                    'date' => 'required|date', 'valid_until' => 'nullable|date|after_or_equal:date', 'notes' => 'nullable|string|max:2000',
                    'code' => 'nullable|string|max:100', 'name' => 'nullable|string|max:255', 'quantity' => 'nullable|numeric|gt:0',
                    'unit_price' => 'nullable|numeric|min:0', 'discount' => 'nullable|numeric|min:0', 'tax_rate' => 'nullable|numeric|min:0|max:100'],
            ],
            'categories' => [
                'label' => 'تصنيفات الأصناف', 'model' => Category::class, 'permission' => ['view' => 'inventory.categories.view', 'create' => 'inventory.categories.create'], 'handler' => 'importSimple',
                'columns' => ['name_ar', 'name_en', 'code', 'color'], 'unique' => 'name_ar', 'defaults' => ['is_active' => true],
                'rules' => ['name_ar' => 'required|string|max:255', 'name_en' => 'nullable|string|max:255', 'code' => 'nullable|string|max:50', 'color' => 'nullable|string|max:20'],
            ],
            'units' => [
                'label' => 'وحدات القياس', 'model' => Unit::class, 'permission' => ['view' => 'inventory.products.view', 'create' => 'inventory.products.create'], 'handler' => 'importSimple',
                'columns' => ['name_ar', 'name_en', 'code'], 'unique' => 'name_ar', 'defaults' => [],
                'rules' => ['name_ar' => 'required|string|max:100', 'name_en' => 'nullable|string|max:100', 'code' => 'nullable|string|max:20'],
            ],
            'warehouses' => [
                'label' => 'المستودعات', 'model' => Warehouse::class, 'permission' => ['view' => 'inventory.warehouses.view', 'create' => 'inventory.warehouses.create'], 'handler' => 'importSimple',
                'columns' => ['code', 'name_ar', 'name_en', 'phone', 'address', 'is_main'], 'unique' => 'code', 'defaults' => ['is_active' => true], 'booleans' => ['is_main'],
                'rules' => ['code' => 'required|string|max:50', 'name_ar' => 'required|string|max:255', 'name_en' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:20', 'address' => 'nullable|string|max:255', 'is_main' => 'nullable|in:0,1,yes,no,نعم,لا'],
            ],
            'cost_centers' => [
                'label' => 'مراكز التكلفة', 'model' => CostCenter::class, 'permission' => ['view' => 'accounting.cost_centers.view', 'create' => 'accounting.cost_centers.create'], 'handler' => 'importCostCenters',
                'columns' => ['code', 'name_ar', 'name_en', 'parent_code'],
                'rules' => ['code' => 'required|string|max:50', 'name_ar' => 'required|string|max:255', 'name_en' => 'nullable|string|max:255', 'parent_code' => 'nullable|string|max:50'],
            ],
            'leads' => [
                'label' => 'العملاء المحتملون', 'model' => Lead::class, 'permission' => ['view' => 'crm.leads.view', 'create' => 'crm.leads.create'], 'handler' => 'importSimple',
                'columns' => ['name', 'company_name', 'phone', 'email', 'source', 'expected_value', 'next_follow_up', 'notes'], 'unique' => null, 'defaults' => ['status' => 'new'],
                'rules' => ['name' => 'required|string|max:255', 'company_name' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:255',
                    'source' => ['nullable', Rule::in(array_keys(LeadController::SOURCES))], 'expected_value' => 'nullable|numeric|min:0', 'next_follow_up' => 'nullable|date', 'notes' => 'nullable|string|max:5000'],
            ],
            'price_lists' => [
                'label' => 'قوائم الأسعار', 'permission' => ['view' => 'sales.price_lists.create', 'create' => 'sales.price_lists.create'], 'import_only' => true, 'handler' => 'importPriceLists',
                'columns' => ['list_name', 'valid_from', 'valid_to', 'is_default', 'sku', 'min_quantity', 'price'],
                'rules' => ['list_name' => 'required|string|max:255', 'valid_from' => 'nullable|date', 'valid_to' => 'nullable|date|after_or_equal:valid_from', 'is_default' => 'nullable|in:0,1,yes,no,نعم,لا',
                    'sku' => 'required|string|max:100', 'min_quantity' => 'nullable|numeric|min:0', 'price' => 'required|numeric|min:0'],
            ],
            'bank_accounts' => [
                'label' => 'الحسابات البنكية والصناديق', 'model' => BankAccount::class, 'permission' => ['view' => 'finance.banks.view', 'create' => 'finance.banks.create'], 'handler' => 'importBankAccounts',
                'export_columns' => ['name', 'type', 'bank_name', 'account_number', 'iban', 'currency', 'opening_balance', 'current_balance'],
                'columns' => ['name', 'type', 'bank_name', 'account_number', 'iban', 'currency', 'opening_balance'],
                'rules' => ['name' => 'required|string|max:255', 'type' => 'required|in:bank,cash', 'bank_name' => 'nullable|string|max:100', 'account_number' => 'nullable|string|max:100',
                    'iban' => 'nullable|string|max:50', 'currency' => 'nullable|string|max:10', 'opening_balance' => 'nullable|numeric|min:0'],
            ],
            'sales_invoices' => [
                'label' => 'فواتير مبيعات تاريخية (بلا خصم مخزون)', 'permission' => ['view' => 'sales.invoices.create', 'create' => 'sales.invoices.create'], 'import_only' => true, 'handler' => 'importSalesInvoices',
                'columns' => ['invoice_ref', 'customer_code', 'customer_name', 'invoice_date', 'due_date', 'paid_amount', 'bank_name', 'notes', 'item_name', 'quantity', 'unit_price', 'discount', 'tax_rate'],
                'rules' => ['invoice_ref' => 'required|string|max:50', 'customer_code' => 'nullable|string|max:50', 'customer_name' => 'nullable|string|max:255', 'invoice_date' => 'required|date',
                    'due_date' => 'nullable|date|after_or_equal:invoice_date', 'paid_amount' => 'nullable|numeric|min:0', 'bank_name' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:2000',
                    'item_name' => 'required|string|max:255', 'quantity' => 'required|numeric|gt:0', 'unit_price' => 'required|numeric|min:0', 'discount' => 'nullable|numeric|min:0', 'tax_rate' => 'nullable|numeric|min:0|max:100'],
            ],
            'customer_payments' => [
                'label' => 'سندات قبض تاريخية', 'permission' => ['view' => 'sales.payments.create', 'create' => 'sales.payments.create'], 'import_only' => true, 'handler' => 'importCustomerPayments',
                'columns' => ['customer_code', 'customer_name', 'payment_date', 'amount', 'payment_method', 'bank_name', 'invoice_number', 'reference_number', 'notes'],
                'rules' => ['customer_code' => 'nullable|string|max:50', 'customer_name' => 'nullable|string|max:255', 'payment_date' => 'required|date', 'amount' => 'required|numeric|min:0.01',
                    'payment_method' => 'required|in:cash,card,bank_transfer', 'bank_name' => 'nullable|string|max:255', 'invoice_number' => 'nullable|string|max:50', 'reference_number' => 'nullable|string|max:100', 'notes' => 'nullable|string'],
            ],
            'expenses' => [
                'label' => 'مصروفات (سندات صرف)', 'permission' => ['view' => 'finance.expenses.create', 'create' => 'finance.expenses.create'], 'import_only' => true, 'handler' => 'importExpenses',
                'columns' => ['title', 'category', 'expense_date', 'amount', 'tax_amount', 'payment_method', 'account_code', 'bank_name', 'cost_center_code', 'vendor_name', 'vendor_tax_number', 'reference_number', 'notes'],
                'rules' => ['title' => 'required|string|max:255', 'category' => 'required|string|max:100', 'expense_date' => 'required|date', 'amount' => 'required|numeric|min:0.01', 'tax_amount' => 'nullable|numeric|min:0',
                    'payment_method' => 'required|in:cash,card,bank_transfer', 'account_code' => 'nullable|string|max:50', 'bank_name' => 'nullable|string|max:255', 'cost_center_code' => 'nullable|string|max:50',
                    'vendor_name' => 'nullable|string|max:255', 'vendor_tax_number' => 'nullable|string|max:30', 'reference_number' => 'nullable|string|max:100', 'notes' => 'nullable|string'],
            ],
            'purchase_invoices' => [
                'label' => 'فواتير شراء تاريخية (بلا إدخال مخزون)', 'permission' => ['view' => 'purchases.invoices.create', 'create' => 'purchases.invoices.create'], 'import_only' => true, 'handler' => 'importPurchaseInvoices',
                'columns' => ['invoice_ref', 'supplier_code', 'supplier_name', 'invoice_date', 'due_date', 'paid_amount', 'bank_name', 'notes', 'item_name', 'quantity', 'unit_price', 'discount', 'tax_rate'],
                'rules' => ['invoice_ref' => 'required|string|max:50', 'supplier_code' => 'nullable|string|max:50', 'supplier_name' => 'nullable|string|max:255', 'invoice_date' => 'required|date',
                    'due_date' => 'nullable|date|after_or_equal:invoice_date', 'paid_amount' => 'nullable|numeric|min:0', 'bank_name' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:2000',
                    'item_name' => 'required|string|max:255', 'quantity' => 'required|numeric|gt:0', 'unit_price' => 'required|numeric|min:0', 'discount' => 'nullable|numeric|min:0', 'tax_rate' => 'nullable|numeric|min:0|max:100'],
            ],
            'supplier_payments' => [
                'label' => 'سندات صرف للموردين تاريخية', 'permission' => ['view' => 'purchases.payments.create', 'create' => 'purchases.payments.create'], 'import_only' => true, 'handler' => 'importSupplierPayments',
                'columns' => ['supplier_code', 'supplier_name', 'payment_date', 'amount', 'payment_method', 'bank_name', 'invoice_number', 'reference_number', 'notes'],
                'rules' => ['supplier_code' => 'nullable|string|max:50', 'supplier_name' => 'nullable|string|max:255', 'payment_date' => 'required|date', 'amount' => 'required|numeric|min:0.01',
                    'payment_method' => 'required|in:cash,card,bank_transfer', 'bank_name' => 'nullable|string|max:255', 'invoice_number' => 'nullable|string|max:50', 'reference_number' => 'nullable|string|max:50', 'notes' => 'nullable|string'],
            ],
            'opening_balances' => [
                'label' => 'ميزان المراجعة الافتتاحي', 'permission' => ['view' => 'accounting.journals.create', 'create' => 'accounting.journals.create'], 'import_only' => true,
                'columns' => ['account_code', 'debit', 'credit', 'description'],
                'rules' => ['account_code' => 'required|string|max:50', 'debit' => 'nullable|numeric|min:0', 'credit' => 'nullable|numeric|min:0', 'description' => 'nullable|string|max:255'],
            ],
        ];
    }

    protected function definition(string $type, string $action): array
    {
        $definition = $this->definitions()[$type] ?? abort(404);
        abort_unless(auth()->user()->can($definition['permission'][$action]), 403);

        return $definition;
    }

    public function index(Request $request)
    {
        return Inertia::render('Settings/DataTransfer', [
            'types' => collect($this->definitions())->map(fn ($d, $key) => [
                'key' => $key, 'label' => $d['label'], 'columns' => $d['columns'], 'importable' => empty($d['export_only']), 'opening' => $key === 'opening_balances',
                'can_export' => empty($d['import_only']) && $request->user()->can($d['permission']['view']), 'can_import' => empty($d['export_only']) && $request->user()->can($d['permission']['create']),
            ])->values(),
            'result' => session('import_result'),
        ]);
    }

    public function export(string $type): StreamedResponse
    {
        $definition = $this->definition($type, 'view');
        abort_if(! empty($definition['import_only']), 404);
        $columns = $definition['export_columns'] ?? array_values(array_diff($definition['columns'], self::OPENING_COLUMNS));

        return response()->streamDownload(function () use ($definition, $columns) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $columns);
            $definition['model']::query()->select(array_merge(['id'], $columns))->orderBy('id')->lazy(2000)->each(function ($row) use ($out, $columns) {
                fputcsv($out, array_map(function ($c) use ($row) {
                    $v = $row->getRawOriginal($c);

                    return is_string($v) && preg_match('/^[=+\-@\t\r|]/', $v) ? "'".$v : $v;
                }, $columns));
            });
            fclose($out);
        }, "{$type}-".now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function template(string $type): StreamedResponse
    {
        $definition = $this->definition($type, 'create');

        return response()->streamDownload(function () use ($definition) {
            echo "\xEF\xBB\xBF".implode(',', $definition['columns'])."\n";
        }, "{$type}-template.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Import rows; existing records (matched on the key column) are updated.
     * All rows are validated first: nothing is written unless every row is valid.
     * Opening balances (party balance, opening stock) are posted for new
     * records only, dated opening_date, so re-importing a file to update
     * contact details never books a balance twice.
     */
    public function import(Request $request, string $type)
    {
        $definition = $this->definition($type, 'create');
        abort_if(! empty($definition['export_only']), 404);
        $request->validate([
            'file' => 'required|file|max:10240|mimes:csv,txt,xlsx,xls',
            'opening_date' => 'nullable|date|before_or_equal:today',
        ]);
        $openingDate = Carbon::parse($request->input('opening_date') ?: today());

        $sheet = Excel::toArray(new class {}, $request->file('file'))[0] ?? [];
        $header = array_map(fn ($h) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), array_shift($sheet) ?? []);
        $rows = array_values(array_filter($sheet, fn ($r) => array_filter($r, fn ($v) => $v !== null && $v !== '')));

        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'الملف لا يحتوي بيانات.']);
        }
        if (count($rows) > self::MAX_IMPORT_ROWS) {
            throw ValidationException::withMessages(['file' => 'الحد الأقصى '.self::MAX_IMPORT_ROWS.' صف في الملف الواحد.']);
        }
        $required = array_keys(array_filter($definition['rules'], fn ($r) => in_array('required', is_array($r) ? $r : explode('|', $r), true)));
        if ($missing = array_diff($required, $header)) {
            throw ValidationException::withMessages(['file' => 'أعمدة إلزامية ناقصة: '.implode(', ', $missing).'. حمّل القالب للاطلاع على الأعمدة.']);
        }

        $warehouses = $type === 'products' ? Warehouse::pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [mb_strtolower((string) $code) => $id]) : collect();
        $records = [];
        $errors = [];
        foreach ($rows as $i => $row) {
            $data = [];
            foreach ($definition['columns'] as $column) {
                $index = array_search($column, $header, true);
                if ($index !== false) {
                    $value = $row[$index] ?? null;
                    // Spreadsheets hand codes and SKUs back as numbers; validate them as text.
                    // Excel stores dates as day numbers.
                    if (in_array($column, self::DATE_COLUMNS, true) && is_numeric($value) && (float) $value > 1000) {
                        $value = ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
                    }
                    $data[$column] = is_string($value) ? trim(ltrim($value, "'")) : (is_int($value) || is_float($value) ? (string) $value : $value);
                }
            }
            $data = array_filter($data, fn ($v) => $v !== null && $v !== '');
            $validator = Validator::make($data, $definition['rules']);
            if ($validator->fails()) {
                $errors[] = 'سطر '.($i + 2).': '.implode('، ', $validator->errors()->all());

                continue;
            }
            if ($type === 'products' && ($message = $this->checkOpeningStock($data, $warehouses))) {
                $errors[] = 'سطر '.($i + 2).': '.$message;

                continue;
            }
            $records[$i + 2] = $data;
        }

        if ($errors) {
            // Inertia shares the first message per key: send the row errors as one, a line each.
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        if (! empty($definition['handler'])) {
            return back()->with('success', $this->{$definition['handler']}($records, $request, $openingDate));
        }
        if ($type === 'quotations') {
            $quotations = $this->importQuotations($records);

            return back()->with('success', 'تم إنشاء '.count($quotations).' عرض سعر كمسودة: '.implode('، ', array_map(fn ($q) => $q->quotation_number, $quotations)));
        }
        if ($type === 'opening_balances') {
            $entry = $this->importTrialBalance($records, $openingDate);

            return back()->with('success', "تم ترحيل القيد الافتتاحي {$entry->entry_number} بإجمالي ".number_format((float) $entry->total_debit, 2));
        }

        [$created, $updated, $skipped] = DB::transaction(function () use ($type, $definition, $records, $openingDate) {
            $created = $updated = $skipped = 0;
            foreach ($records as $data) {
                $opening = array_intersect_key($data, array_flip(self::OPENING_COLUMNS));
                $data = array_diff_key($data, $opening);
                $model = $definition['key'] && ! empty($data[$definition['key']])
                    ? $definition['model']::where($definition['key'], $data[$definition['key']])->first()
                    : null;
                if ($model) {
                    $model->update($data);
                    $updated++;
                    $skipped += (int) (array_filter($opening, fn ($v, $k) => $k !== 'warehouse_code' && (float) $v != 0, ARRAY_FILTER_USE_BOTH) !== []);
                } else {
                    if ($definition['number'] && empty($data[$definition['key']])) {
                        $data[$definition['key']] = $this->nextNumber($definition['number']);
                    }
                    if (in_array($type, ['customers', 'suppliers'], true)) {
                        $data['opening_balance'] = $data['current_balance'] = round((float) ($opening['opening_balance'] ?? 0), 2);
                    }
                    $model = $definition['model']::create($data + $definition['defaults']);
                    $this->postOpening($type, $model, $opening, $openingDate);
                    $created++;
                }
            }

            return [$created, $updated, $skipped];
        });

        $message = "تم الاستيراد: {$created} جديد، {$updated} محدّث";
        if ($skipped) {
            $message .= "؛ تُجوهل الرصيد الافتتاحي لـ {$skipped} سجل موجود مسبقاً (عدّله بقيد أو تسوية مخزنية)";
        }

        return back()->with('success', $message);
    }

    /** Validates the opening stock columns of a product row, resolving warehouse_code to an id. */
    protected function checkOpeningStock(array &$data, $warehouses): ?string
    {
        if ((float) ($data['opening_quantity'] ?? 0) <= 0) {
            return null;
        }
        if (($data['type'] ?? 'product') !== 'product') {
            return 'الخدمات لا يُسجّل لها رصيد مخزون افتتاحي.';
        }
        if (! empty($data['warehouse_code'])) {
            $id = $warehouses->get(mb_strtolower((string) $data['warehouse_code']));
            if (! $id) {
                return "رمز المستودع «{$data['warehouse_code']}» غير موجود.";
            }
            $data['warehouse_code'] = $id;
        } elseif ($warehouses->isEmpty()) {
            return 'أنشئ مستودعاً قبل استيراد أرصدة المخزون.';
        }
        if (! isset($data['opening_cost']) && ! isset($data['purchase_price'])) {
            return 'حدد تكلفة الرصيد الافتتاحي (opening_cost أو purchase_price).';
        }

        return null;
    }

    /** Opening receivable / payable or opening stock of a newly imported record, against opening balance equity. */
    protected function postOpening(string $type, $model, array $opening, Carbon $date): void
    {
        $poster = app(DocumentPoster::class);

        if ($type === 'customers') {
            $poster->openingBalance($model, ['role' => 'receivables', 'side' => 'debit', 'party_type' => 'customer', 'party_id' => $model->id],
                (float) $model->opening_balance, $date, 'رصيد افتتاحي للعميل '.$model->name);
        } elseif ($type === 'suppliers') {
            $poster->openingBalance($model, ['role' => 'payables', 'side' => 'credit', 'party_type' => 'supplier', 'party_id' => $model->id],
                (float) $model->opening_balance, $date, 'رصيد افتتاحي للمورد '.$model->name);
        } elseif ($type === 'products' && (float) ($opening['opening_quantity'] ?? 0) > 0 && $model->isStockItem()) {
            $cost = (float) ($opening['opening_cost'] ?? $model->purchase_price);
            $movement = app(StockService::class)->receive([
                'product_id' => $model->id,
                'warehouse_id' => app(DocumentStock::class)->warehouse(isset($opening['warehouse_code']) ? (int) $opening['warehouse_code'] : null),
                'quantity' => (float) $opening['opening_quantity'],
                'unit_cost' => $cost,
                'type' => 'opening',
                'source' => $model,
                'reference' => $model->sku,
                'date' => $date,
            ]);
            $poster->openingBalance($model, ['role' => 'inventory', 'side' => 'debit'], (float) $movement->total_cost, $date, 'رصيد افتتاحي للصنف '.$model->name_ar);
        }
    }

    /**
     * Employees: new ones are created, an existing employee number updates
     * the profile only (pay changes go through the employee file with an
     * effective date). Pay and IBAN are read only for users with salary
     * access. IDs are checked like the employee form.
     */
    protected function importEmployees(array $records, Request $request): string
    {
        $canSalaries = $request->user()->can('hr.salaries.view');
        $pay = ['basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowances', 'iban'];
        $existing = Employee::query()->get(['id', 'employee_number', 'national_id']);
        $departments = Department::query()->pluck('id', 'name');
        $errors = [];
        $seenIds = [];

        foreach ($records as $line => &$row) {
            if (! $canSalaries) {
                $row = array_diff_key($row, array_flip($pay));
            }
            $row['id_type'] ??= strtoupper($row['nationality']) === 'SA' ? 'national_id' : 'iqama';
            $current = ! empty($row['employee_number']) ? $existing->firstWhere('employee_number', (string) $row['employee_number']) : null;
            if (! empty($row['national_id'])) {
                $prefix = ['national_id' => '1', 'iqama' => '2', 'border_number' => '[34]'][$row['id_type']];
                if (! preg_match('/^'.$prefix.'\d{9}$/', (string) $row['national_id'])) {
                    $errors[] = "سطر {$line}: رقم الهوية يجب أن يكون 10 أرقام يبدأ بـ 1 للمواطن و2 للإقامة.";
                } elseif (in_array($row['national_id'], $seenIds, true) || $existing->first(fn ($e) => $e->national_id === (string) $row['national_id'] && $e->id !== $current?->id)) {
                    $errors[] = "سطر {$line}: رقم الهوية {$row['national_id']} مسجل لموظف آخر.";
                }
                $seenIds[] = $row['national_id'];
            }
            if (! empty($row['iban'])) {
                $row['iban'] = strtoupper(str_replace(' ', '', $row['iban']));
                if (! BankSalaryFormats::validIban($row['iban'])) {
                    $errors[] = "سطر {$line}: رقم الآيبان غير صحيح.";
                }
            }
        }
        unset($row);
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        [$created, $updated] = DB::transaction(function () use ($records, $existing, $departments, $pay) {
            $created = $updated = 0;
            foreach ($records as $row) {
                $row['nationality'] = strtoupper($row['nationality']);
                if (! empty($row['department'])) {
                    $row['department_id'] = $departments[$row['department']] ?? null;
                }
                $current = ! empty($row['employee_number']) ? $existing->firstWhere('employee_number', (string) $row['employee_number']) : null;
                if ($current) {
                    $current->update(array_diff_key($row, array_flip($pay)));
                    $updated++;

                    continue;
                }
                $row['employee_number'] ??= $this->nextNumber('employee');
                $row['total_salary'] = round(collect(['basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowances'])->sum(fn ($f) => (float) ($row[$f] ?? 0)), 2);
                Employee::create($row + ['contract_type' => 'unlimited', 'department' => $row['department'] ?? 'عام', 'status' => 'active',
                    'gosi_registered' => true, 'annual_leave_days' => 21, 'basic_salary' => 0]);
                $created++;
            }

            return [$created, $updated];
        });

        return "تم استيراد الموظفين: {$created} جديد، {$updated} محدّث (البيانات الشخصية فقط؛ تعديل الراتب من ملف الموظف بتاريخ سريان)".($request->user()->can('hr.salaries.view') ? '' : '. لم تُستورد الرواتب لعدم وجود صلاحية الرواتب');
    }

    /**
     * Chart of accounts: a new account goes under its parent (by code, in
     * the system or earlier in the file) and takes the parent's type and
     * nature unless given; an existing code only gets its names updated.
     */
    /** Flat master data created straight from the sheet; an existing value of the `unique` column is skipped. */
    protected function importSimple(array $records, Request $request, Carbon $openingDate): string
    {
        $definition = $this->definition($request->route('type'), 'create');
        $model = $definition['model'];
        $unique = $definition['unique'] ?? null;
        $existing = $unique ? $model::query()->pluck($unique)->map(fn ($v) => mb_strtolower((string) $v))->all() : [];
        $created = $skipped = 0;

        DB::transaction(function () use ($records, $definition, $model, $unique, &$existing, &$created, &$skipped) {
            foreach ($records as $row) {
                if ($unique && in_array(mb_strtolower((string) $row[$unique]), $existing, true)) {
                    $skipped++;

                    continue;
                }
                foreach ($definition['booleans'] ?? [] as $flag) {
                    if (isset($row[$flag])) {
                        $row[$flag] = in_array(mb_strtolower((string) $row[$flag]), ['1', 'yes', 'نعم'], true);
                    }
                }
                if (! empty($row['is_main'])) {
                    $model::where('is_main', true)->update(['is_main' => false]);
                }
                $model::create($row + $definition['defaults']);
                if ($unique) {
                    $existing[] = mb_strtolower((string) $row[$unique]);
                }
                $created++;
            }
        });

        return "تم استيراد {$definition['label']}: {$created} جديد".($skipped ? "، {$skipped} موجود مسبقاً (تخطّي)" : '');
    }

    /** Cost centers: parents may appear after their children in the sheet. */
    protected function importCostCenters(array $records): string
    {
        $existing = CostCenter::query()->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [(string) $code => $id])->all();
        $pending = [];
        foreach ($records as $line => $row) {
            if (! isset($existing[(string) $row['code']])) {
                $pending[(string) $row['code']] = $row + ['line' => $line];
            }
        }
        $errors = [];
        foreach ($pending as $code => $row) {
            $parent = $row['parent_code'] ?? null;
            if ($parent && ! isset($existing[(string) $parent]) && ! isset($pending[(string) $parent])) {
                $errors[] = "سطر {$row['line']}: المركز الأب {$parent} غير موجود.";
            }
            if ($parent && (string) $parent === $code) {
                $errors[] = "سطر {$row['line']}: المركز لا يكون أبًا لنفسه.";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        $created = 0;
        DB::transaction(function () use (&$pending, &$existing, &$created) {
            // Parents before children; a cycle would never resolve, so cap the passes.
            for ($pass = 0; $pending && $pass < 50; $pass++) {
                foreach ($pending as $code => $row) {
                    $parent = $row['parent_code'] ?? null;
                    if ($parent && ! isset($existing[(string) $parent])) {
                        continue;
                    }
                    $existing[$code] = CostCenter::create(['code' => $code, 'name_ar' => $row['name_ar'], 'name_en' => $row['name_en'] ?? null,
                        'parent_id' => $parent ? $existing[(string) $parent] : null, 'is_active' => true])->id;
                    unset($pending[$code]);
                    $created++;
                }
            }
        });
        if ($pending) {
            throw ValidationException::withMessages(['file' => 'مراكز التكلفة تشكّل حلقة في الأب والابن: '.implode('، ', array_keys($pending))]);
        }

        return "تم استيراد مراكز التكلفة: {$created} جديد";
    }

    /** One row per price-list item; rows sharing `list_name` form one list (an existing list is skipped). */
    protected function importPriceLists(array $records): string
    {
        $products = Product::query()->pluck('id', 'sku')->mapWithKeys(fn ($id, $sku) => [mb_strtolower((string) $sku) => $id]);
        $existing = PriceList::query()->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $errors = [];
        $lists = [];
        foreach ($records as $line => $row) {
            $productId = $products->get(mb_strtolower((string) $row['sku']));
            if (! $productId) {
                $errors[] = "سطر {$line}: الصنف {$row['sku']} غير موجود.";

                continue;
            }
            $key = mb_strtolower((string) $row['list_name']);
            if (in_array($key, $existing, true)) {
                continue;
            }
            $lists[$key]['head'] ??= $row;
            $lists[$key]['items'][] = ['product_id' => $productId, 'min_quantity' => $row['min_quantity'] ?? 1, 'price' => $row['price']];
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        DB::transaction(function () use ($lists) {
            foreach ($lists as $list) {
                $head = $list['head'];
                $default = isset($head['is_default']) && in_array(mb_strtolower((string) $head['is_default']), ['1', 'yes', 'نعم'], true);
                if ($default) {
                    PriceList::where('is_default', true)->update(['is_default' => false]);
                }
                $priceList = PriceList::create(['name' => $head['list_name'], 'is_default' => $default, 'is_active' => true,
                    'valid_from' => $head['valid_from'] ?? null, 'valid_to' => $head['valid_to'] ?? null]);
                foreach ($list['items'] as $item) {
                    $priceList->items()->create($item);
                }
            }
        });

        return 'تم استيراد قوائم الأسعار: '.count($lists).' قائمة جديدة';
    }

    /** Bank / cash boxes with their own ledger account; the opening balance is posted at the opening date. */
    protected function importBankAccounts(array $records, Request $request, Carbon $openingDate): string
    {
        $existing = BankAccount::query()->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $service = app(BankAccountService::class);
        $created = $skipped = 0;
        DB::transaction(function () use ($records, &$existing, $service, $openingDate, &$created, &$skipped) {
            foreach ($records as $row) {
                if (in_array(mb_strtolower((string) $row['name']), $existing, true)) {
                    $skipped++;

                    continue;
                }
                $service->create($row + ['currency' => 'SAR', 'opening_balance' => 0], $openingDate);
                $existing[] = mb_strtolower((string) $row['name']);
                $created++;
            }
        });

        return "تم استيراد الحسابات البنكية: {$created} جديد".($skipped ? "، {$skipped} موجود مسبقاً (تخطّي)" : '');
    }

    /** Customer by code, else by exact name; null when the row names none. */
    protected function findCustomer($customers, array $row): ?Customer
    {
        return ! empty($row['customer_code'])
            ? $customers->first(fn ($c) => (string) $c->code === (string) $row['customer_code'])
            : $customers->first(fn ($c) => $c->name === ($row['customer_name'] ?? null));
    }

    /**
     * Past invoices (one row per line, grouped by invoice_ref) posted at their own date with
     * no stock movement, so history can be loaded without touching the opening stock.
     */
    protected function importSalesInvoices(array $records): string
    {
        $customers = Customer::query()->get(['id', 'code', 'name']);
        $banks = BankAccount::query()->pluck('id', 'name');
        $errors = [];
        $documents = [];
        foreach (collect($records)->groupBy(fn ($r) => (string) $r['invoice_ref'], true) as $ref => $rows) {
            $first = $rows->first();
            $customer = $this->findCustomer($customers, $first);
            if (! $customer) {
                $errors[] = "الفاتورة {$ref}: العميل ".($first['customer_code'] ?? $first['customer_name'] ?? '(فارغ)').' غير موجود.';

                continue;
            }
            if (! empty($first['bank_name']) && ! $banks->has($first['bank_name'])) {
                $errors[] = "الفاتورة {$ref}: الحساب البنكي {$first['bank_name']} غير موجود.";

                continue;
            }
            $documents[] = [[
                'customer_id' => $customer->id, 'invoice_date' => $first['invoice_date'], 'due_date' => $first['due_date'] ?? $first['invoice_date'],
                'paid_amount' => (float) ($first['paid_amount'] ?? 0), 'bank_account_id' => ! empty($first['bank_name']) ? $banks->get($first['bank_name']) : null,
                'payment_method' => ! empty($first['bank_name']) ? 'bank_transfer' : 'cash', 'reference_number' => $ref,
                'notes' => trim(($first['notes'] ?? '')."\nمستورد - مرجع سابق: {$ref}"),
            ], $rows->map(fn ($r) => ['item_name' => $r['item_name'], 'quantity' => $r['quantity'], 'unit_price' => $r['unit_price'],
                'discount' => $r['discount'] ?? 0, 'tax_rate' => $r['tax_rate'] ?? TaxProfile::rate()])->all()];
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        $service = app(InvoiceService::class);
        $numbers = DB::transaction(fn () => array_map(fn ($d) => $service->create($d[0], $d[1], ['issue_stock' => false, 'check_credit' => false])->invoice_number, $documents));

        return 'تم استيراد '.count($numbers).' فاتورة تاريخية بتواريخها دون أي حركة مخزون: '.implode('، ', array_slice($numbers, 0, 5)).(count($numbers) > 5 ? '…' : '');
    }

    /** Past receipts posted at their own date; with invoice_number they settle that invoice, otherwise the oldest open ones. */
    protected function importCustomerPayments(array $records): string
    {
        $customers = Customer::query()->get(['id', 'code', 'name']);
        $banks = BankAccount::query()->pluck('id', 'name');
        $errors = [];
        $plans = [];
        foreach ($records as $line => $row) {
            $customer = $this->findCustomer($customers, $row);
            if (! $customer) {
                $errors[] = "سطر {$line}: العميل ".($row['customer_code'] ?? $row['customer_name'] ?? '(فارغ)').' غير موجود.';

                continue;
            }
            if (! empty($row['bank_name']) && ! $banks->has($row['bank_name'])) {
                $errors[] = "سطر {$line}: الحساب البنكي {$row['bank_name']} غير موجود.";

                continue;
            }
            $plans[] = [$line, $customer, $row];
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        $count = 0;
        DB::transaction(function () use ($plans, $banks, &$count) {
            foreach ($plans as [$line, $customer, $row]) {
                [$currency, $rate] = app(ExchangeRates::class)->resolve(null, null, $row['payment_date']);
                $allocations = null;
                if (! empty($row['invoice_number'])) {
                    $invoice = Invoice::where('invoice_number', $row['invoice_number'])->where('customer_id', $customer->id)->lockForUpdate()->first();
                    if (! $invoice) {
                        throw ValidationException::withMessages(['file' => "سطر {$line}: الفاتورة {$row['invoice_number']} غير موجودة لهذا العميل."]);
                    }
                    if ((float) $row['amount'] > (float) $invoice->remaining_amount + 0.01) {
                        throw ValidationException::withMessages(['file' => "سطر {$line}: المبلغ أكبر من المتبقي على الفاتورة ({$invoice->remaining_amount})."]);
                    }
                    $allocations = [['invoice_id' => $invoice->id, 'amount' => (float) $row['amount']]];
                }
                $payment = CustomerPayment::create([
                    'customer_id' => $customer->id, 'invoice_id' => $allocations[0]['invoice_id'] ?? null, 'payment_date' => $row['payment_date'], 'amount' => $row['amount'],
                    'payment_method' => $row['payment_method'], 'bank_account_id' => ! empty($row['bank_name']) ? $banks->get($row['bank_name']) : null,
                    'reference_number' => $row['reference_number'] ?? null, 'notes' => trim(($row['notes'] ?? '').' (مستورد)'),
                    'currency_code' => $currency, 'exchange_rate' => $rate,
                    'payment_number' => app(DocumentNumberService::class)->next('customer_payment', Carbon::parse($row['payment_date'])),
                ]);
                app(SalesCycleService::class)->allocatePayment($payment, $allocations);
                Customer::where('id', $customer->id)->decrement('current_balance', ExchangeRates::toBase((float) $payment->amount, $payment->exchange_rate));
                app(DocumentPoster::class)->customerPayment($payment);
                $count++;
            }
        });

        return "تم استيراد {$count} سند قبض بتواريخها وتسويتها على الفواتير المفتوحة";
    }

    /** Past expense vouchers posted at their own date, with the same VAT rules as the voucher form. */
    protected function importExpenses(array $records): string
    {
        $accounts = Account::query()->where('type', 'expense')->where('is_parent', false)->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [(string) $code => $id]);
        $banks = BankAccount::query()->pluck('id', 'name');
        $centers = CostCenter::query()->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [(string) $code => $id]);
        $errors = [];
        $plans = [];
        foreach ($records as $line => $row) {
            $tax = (float) ($row['tax_amount'] ?? 0);
            $problem = match (true) {
                ! empty($row['account_code']) && ! $accounts->has((string) $row['account_code']) => "حساب المصروف {$row['account_code']} غير موجود أو ليس حساب مصروف فرعيًا.",
                ! empty($row['bank_name']) && ! $banks->has($row['bank_name']) => "الحساب البنكي {$row['bank_name']} غير موجود.",
                ! empty($row['cost_center_code']) && ! $centers->has((string) $row['cost_center_code']) => "مركز التكلفة {$row['cost_center_code']} غير موجود.",
                $tax > 0 && empty($row['vendor_tax_number']) => 'الضريبة تتطلب الرقم الضريبي للمورد.',
                $tax > 0 && ! TaxProfile::current()->vatMatches((float) $row['amount'], $tax) => 'الضريبة يجب أن تكون '.TaxProfile::current()->ratesLabel().' من المبلغ قبل الضريبة.',
                ! empty($row['vendor_tax_number']) && ! TaxProfile::current()->validTaxNumber($row['vendor_tax_number']) => TaxProfile::current()->taxNumberHint(),
                default => null,
            };
            if ($problem) {
                $errors[] = "سطر {$line}: {$problem}";

                continue;
            }
            $plans[] = [$row, $tax];
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        DB::transaction(function () use ($plans, $accounts, $banks, $centers) {
            foreach ($plans as [$row, $tax]) {
                $total = round((float) $row['amount'] + $tax, 2);
                $bankId = ! empty($row['bank_name']) ? $banks->get($row['bank_name']) : null;
                $expense = Expense::create([
                    'expense_number' => app(DocumentNumberService::class)->next('expense', Carbon::parse($row['expense_date'])),
                    'account_id' => ! empty($row['account_code']) ? $accounts->get((string) $row['account_code']) : null, 'bank_account_id' => $bankId,
                    'cost_center_id' => ! empty($row['cost_center_code']) ? $centers->get((string) $row['cost_center_code']) : null,
                    'title' => $row['title'], 'category' => $row['category'], 'amount' => $row['amount'], 'tax_amount' => $tax, 'total_amount' => $total,
                    'expense_date' => $row['expense_date'], 'payment_method' => $row['payment_method'], 'reference_number' => $row['reference_number'] ?? null,
                    'vendor_name' => $row['vendor_name'] ?? null, 'vendor_tax_number' => $row['vendor_tax_number'] ?? null,
                    'notes' => trim(($row['notes'] ?? '').' (مستورد)'), 'created_by' => auth()->id(),
                ]);
                if ($bankId) {
                    BankAccount::whereKey($bankId)->decrement('current_balance', $total);
                }
                app(DocumentPoster::class)->expense($expense);
            }
        });

        return 'تم استيراد '.count($plans).' سند مصروف بتواريخها';
    }

    protected function findSupplier($suppliers, array $row): ?Supplier
    {
        return ! empty($row['supplier_code'])
            ? $suppliers->first(fn ($s) => (string) $s->code === (string) $row['supplier_code'])
            : $suppliers->first(fn ($s) => $s->name === ($row['supplier_name'] ?? null));
    }

    /** Past supplier bills (free-text lines, so no stock is received), posted at the bill date. */
    protected function importPurchaseInvoices(array $records): string
    {
        $suppliers = Supplier::query()->get(['id', 'code', 'name']);
        $banks = BankAccount::query()->pluck('id', 'name');
        $warehouse = Warehouse::query()->orderByDesc('is_main')->orderBy('id')->first();
        if (! $warehouse) {
            throw ValidationException::withMessages(['file' => 'أنشئ مستودعًا واحدًا على الأقل قبل استيراد فواتير الشراء.']);
        }
        $errors = [];
        $documents = [];
        foreach (collect($records)->groupBy(fn ($r) => (string) $r['invoice_ref'], true) as $ref => $rows) {
            $first = $rows->first();
            $supplier = $this->findSupplier($suppliers, $first);
            if (! $supplier) {
                $errors[] = "الفاتورة {$ref}: المورد ".($first['supplier_code'] ?? $first['supplier_name'] ?? '(فارغ)').' غير موجود.';

                continue;
            }
            if (! empty($first['bank_name']) && ! $banks->has($first['bank_name'])) {
                $errors[] = "الفاتورة {$ref}: الحساب البنكي {$first['bank_name']} غير موجود.";

                continue;
            }
            if (PurchaseInvoice::where('supplier_id', $supplier->id)->where('supplier_invoice_number', $ref)->exists()) {
                $errors[] = "الفاتورة {$ref}: مسجّلة مسبقًا لهذا المورد.";

                continue;
            }
            $documents[] = [$supplier, $first, $rows];
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        $numbers = DB::transaction(function () use ($documents, $banks, $warehouse) {
            $numbers = [];
            foreach ($documents as [$supplier, $first, $rows]) {
                $subtotal = $tax = 0;
                $items = [];
                foreach ($rows as $r) {
                    $net = (float) $r['quantity'] * (float) $r['unit_price'] - (float) ($r['discount'] ?? 0);
                    $rate = (float) ($r['tax_rate'] ?? TaxProfile::rate());
                    $lineTax = $net * $rate / 100;
                    $subtotal += $net;
                    $tax += $lineTax;
                    $items[] = ['item_name' => $r['item_name'], 'quantity' => $r['quantity'], 'unit_price' => $r['unit_price'], 'discount' => $r['discount'] ?? 0,
                        'tax_rate' => $rate, 'tax_amount' => $lineTax, 'total' => $net + $lineTax, 'unit_factor' => 1];
                }
                $total = round($subtotal + $tax, 2);
                $paid = round(min($total, (float) ($first['paid_amount'] ?? 0)), 2);
                $bankId = ! empty($first['bank_name']) ? $banks->get($first['bank_name']) : null;
                $method = $paid > 0 ? ($bankId ? 'bank_transfer' : 'cash') : 'credit';
                [$currency, $rate] = app(ExchangeRates::class)->resolve(null, null, $first['invoice_date']);
                $invoice = PurchaseInvoice::create([
                    'supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id, 'invoice_date' => $first['invoice_date'], 'due_date' => $first['due_date'] ?? null,
                    'invoice_number' => app(DocumentNumberService::class)->next('purchase_invoice', Carbon::parse($first['invoice_date'])),
                    'supplier_invoice_number' => (string) $first['invoice_ref'], 'payment_method' => $method,
                    'payment_status' => $paid >= $total - 0.005 ? 'paid' : ($paid > 0 ? 'partially_paid' : 'unpaid'),
                    'subtotal' => $subtotal, 'discount' => 0, 'tax_rate' => TaxProfile::rate(), 'tax_amount' => $tax, 'total' => $total,
                    'paid_amount' => $paid, 'remaining_amount' => max(0, round($total - $paid, 2)), 'bank_account_id' => $bankId,
                    'notes' => trim(($first['notes'] ?? '').' (مستورد)'), 'currency_code' => $currency, 'exchange_rate' => $rate,
                ]);
                foreach ($items as $item) {
                    $invoice->items()->create($item);
                }
                $supplier->increment('current_balance', ExchangeRates::toBase((float) $invoice->remaining_amount, $rate));
                if ($paid > 0) {
                    SupplierPayment::create([
                        'supplier_id' => $supplier->id, 'purchase_invoice_id' => $invoice->id, 'amount' => $paid, 'payment_date' => $first['invoice_date'], 'payment_method' => $method,
                        'payment_number' => app(DocumentNumberService::class)->next('supplier_payment', Carbon::parse($first['invoice_date'])),
                        'reference_number' => (string) $first['invoice_ref'], 'bank_account_id' => $bankId, 'notes' => 'سداد مرتبط بفاتورة الشراء '.$invoice->invoice_number,
                        'currency_code' => $currency, 'exchange_rate' => $rate,
                    ]);
                }
                app(DocumentPoster::class)->purchaseInvoice($invoice);
                $numbers[] = $invoice->invoice_number;
            }

            return $numbers;
        });

        return 'تم استيراد '.count($numbers).' فاتورة شراء تاريخية بتواريخها دون إدخال مخزون: '.implode('، ', array_slice($numbers, 0, 5)).(count($numbers) > 5 ? '…' : '');
    }

    /** Past payments to suppliers, posted at their own date; a non-resident supplier (withholding tax) is refused here. */
    protected function importSupplierPayments(array $records): string
    {
        $suppliers = Supplier::query()->get(['id', 'code', 'name', 'is_non_resident']);
        $banks = BankAccount::query()->pluck('id', 'name');
        $errors = [];
        $plans = [];
        foreach ($records as $line => $row) {
            $supplier = $this->findSupplier($suppliers, $row);
            $problem = match (true) {
                ! $supplier => 'المورد '.($row['supplier_code'] ?? $row['supplier_name'] ?? '(فارغ)').' غير موجود.',
                (bool) $supplier->is_non_resident => 'المورد غير مقيم (استقطاع ضريبي): سجّل سند الصرف من الشاشة ليُحتسب الاستقطاع.',
                ! empty($row['bank_name']) && ! $banks->has($row['bank_name']) => "الحساب البنكي {$row['bank_name']} غير موجود.",
                default => null,
            };
            if ($problem) {
                $errors[] = "سطر {$line}: {$problem}";

                continue;
            }
            $plans[] = [$line, $supplier, $row];
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        DB::transaction(function () use ($plans, $banks) {
            foreach ($plans as [$line, $supplier, $row]) {
                [$currency, $rate] = app(ExchangeRates::class)->resolve(null, null, $row['payment_date']);
                $invoice = null;
                if (! empty($row['invoice_number'])) {
                    $invoice = PurchaseInvoice::where('invoice_number', $row['invoice_number'])->where('supplier_id', $supplier->id)->lockForUpdate()->first();
                    if (! $invoice) {
                        throw ValidationException::withMessages(['file' => "سطر {$line}: فاتورة الشراء {$row['invoice_number']} غير موجودة لهذا المورد."]);
                    }
                    if ((float) $row['amount'] > (float) $invoice->remaining_amount + 0.01) {
                        throw ValidationException::withMessages(['file' => "سطر {$line}: المبلغ أكبر من المتبقي على الفاتورة ({$invoice->remaining_amount})."]);
                    }
                }
                $payment = SupplierPayment::create([
                    'supplier_id' => $supplier->id, 'purchase_invoice_id' => $invoice?->id, 'amount' => $row['amount'], 'payment_date' => $row['payment_date'], 'payment_method' => $row['payment_method'],
                    'payment_number' => app(DocumentNumberService::class)->next('supplier_payment', Carbon::parse($row['payment_date'])),
                    'reference_number' => $row['reference_number'] ?? null, 'bank_account_id' => ! empty($row['bank_name']) ? $banks->get($row['bank_name']) : null,
                    'notes' => trim(($row['notes'] ?? '').' (مستورد)'), 'currency_code' => $currency, 'exchange_rate' => $rate, 'wht_rate' => 0, 'wht_amount' => 0,
                ]);
                $supplier->decrement('current_balance', ExchangeRates::toBase((float) $payment->amount, $rate));
                if ($invoice) {
                    $remaining = max(0, round((float) $invoice->remaining_amount - (float) $row['amount'], 2));
                    $invoice->update(['paid_amount' => (float) $invoice->paid_amount + (float) $row['amount'], 'remaining_amount' => $remaining, 'payment_status' => $remaining <= 0 ? 'paid' : 'partially_paid']);
                } else {
                    app(SupplierPaymentAllocator::class)->allocate($payment, null);
                }
                app(DocumentPoster::class)->supplierPayment($payment);
            }
        });

        return 'تم استيراد '.count($plans).' سند صرف للموردين بتواريخها';
    }

    protected function importAccounts(array $records): string
    {
        $accounts = Account::query()->get()->keyBy(fn ($a) => (string) $a->code);
        // The ledger of a box of a branch the user may not work in is not theirs to rename (as in AccountController::update).
        $hidden = BankAccount::hiddenLedgers(collect($records)->map(fn ($row) => $accounts->get((string) $row['code'])?->id)->filter());
        $errors = [];
        $planned = [];
        // Parents first: shorter codes before longer ones.
        uasort($records, fn ($a, $b) => strlen((string) $a['code']) <=> strlen((string) $b['code']) ?: strcmp((string) $a['code'], (string) $b['code']));

        foreach ($records as $line => $row) {
            $code = (string) $row['code'];
            $existing = $accounts->get($code);
            if ($existing && in_array((int) $existing->id, $hidden, true)
                && collect(array_filter(['name_ar' => $row['name_ar'] ?? null, 'name_en' => $row['name_en'] ?? null]))->contains(fn ($name, $field) => (string) $name !== (string) $existing->{$field})) {
                $errors[] = "سطر {$line}: الحساب {$code} مربوط بصندوق أو بنك لفرع آخر.";

                continue;
            }
            if ($existing || isset($planned[$code])) {
                continue;
            }
            $parentCode = isset($row['parent_code']) ? (string) $row['parent_code'] : null;
            $parent = $parentCode ? ($accounts->get($parentCode) ?? $planned[$parentCode] ?? null) : null;
            if ($parentCode && ! $parent) {
                $errors[] = "سطر {$line}: الحساب الأب {$parentCode} غير موجود.";

                continue;
            }
            if ($parent instanceof Account && ($problem = app(ChartPolicy::class)->childProblem($parent))) {
                $errors[] = "سطر {$line}: {$problem}";

                continue;
            }
            if ($parent instanceof Account && ! $parent->is_parent && DB::table('journal_entry_lines')->where('account_id', $parent->id)->exists()) {
                $errors[] = "سطر {$line}: الحساب الأب {$parentCode} عليه قيود؛ لا يمكن أن يصبح حساباً رئيسياً.";

                continue;
            }
            // A box's ledger or a mapped role account, even without postings yet: every posting to it would be refused.
            if ($parent instanceof Account && ! $parent->is_parent && $parent->isPostedBySystem()) {
                $errors[] = "سطر {$line}: الحساب الأب {$parentCode} يرحّل عليه النظام (صندوق أو بنك أو حساب مربوط في ربط الحسابات)؛ لا يمكن أن يصبح حساباً رئيسياً.";

                continue;
            }
            // Nor one a setting posts to (an asset category, a recurring entry that still runs, a customer group), as on the
            // chart screen (AccountController::settingsProblem).
            if ($parent instanceof Account && ! $parent->is_parent && collect($parent->postingSettings(true))->contains(fn ($found) => $found->isNotEmpty())) {
                $errors[] = "سطر {$line}: الحساب الأب {$parentCode} ترحّل عليه الإعدادات (فئة أصول أو قيد متكرر أو مجموعة عملاء)؛ لا يمكن أن يصبح حساباً رئيسياً.";

                continue;
            }
            $type = $row['type'] ?? ($parent['type'] ?? null);
            if (! $type) {
                $errors[] = "سطر {$line}: حدد نوع الحساب (type) لحساب بلا أب.";

                continue;
            }
            if ($parent && $type !== $parent['type']) {
                $errors[] = "سطر {$line}: نوع الحساب يجب أن يطابق نوع الأب ({$parent['type']}).";

                continue;
            }
            $planned[$code] = ['type' => $type, 'nature' => $row['nature'] ?? ($parent['nature'] ?? (in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit'))];
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        [$created, $updated] = DB::transaction(function () use ($records, $accounts, $planned) {
            $created = $updated = 0;
            foreach ($records as $row) {
                $code = (string) $row['code'];
                if ($account = $accounts->get($code)) {
                    $account->update(array_filter(['name_ar' => $row['name_ar'], 'name_en' => $row['name_en'] ?? null]));
                    $updated++;

                    continue;
                }
                $parent = ! empty($row['parent_code']) ? $accounts->get((string) $row['parent_code']) : null;
                if ($parent && ! $parent->is_parent) {
                    $parent->update(['is_parent' => true]);
                }
                $accounts->put($code, Account::create([
                    'code' => $code, 'name_ar' => $row['name_ar'], 'name_en' => $row['name_en'] ?? null, 'parent_id' => $parent?->id,
                    'type' => $planned[$code]['type'], 'nature' => $planned[$code]['nature'], 'is_parent' => false, 'balance' => 0, 'is_active' => true,
                    'cash_flow_category' => $row['cash_flow_category'] ?? null,
                ]));
                $created++;
            }

            return [$created, $updated];
        });

        return "تم استيراد دليل الحسابات: {$created} حساب جديد، {$updated} محدّث الاسم";
    }

    /**
     * Fixed assets in use when the company starts on the system: posted as
     * opening assets (cost against opening balance equity, with their
     * accumulated depreciation so far), depreciating from the go-live month.
     */
    protected function importFixedAssets(array $records, Request $request, Carbon $openingDate): string
    {
        $categories = AssetCategory::query()->get()->keyBy('name_ar');
        $codes = FixedAsset::query()->pluck('code')->map(fn ($c) => (string) $c)->all();
        $errors = [];
        foreach ($records as $line => $row) {
            $category = $categories->get($row['category']);
            if (! $category) {
                $errors[] = "سطر {$line}: فئة الأصول «{$row['category']}» غير موجودة؛ أنشئها من شاشة الأصول الثابتة.";
            } elseif ($category->depreciation_method === 'units_of_production' && empty($row['total_units'])) {
                $errors[] = "سطر {$line}: الفئة تُهلك بوحدات الإنتاج؛ حدد total_units.";
            }
            if (in_array((string) $row['code'], $codes, true)) {
                $errors[] = "سطر {$line}: رمز الأصل {$row['code']} مستخدم.";
            }
            $codes[] = (string) $row['code'];
            if ((float) ($row['opening_accumulated'] ?? 0) > (float) $row['cost'] - (float) ($row['salvage_value'] ?? 0)) {
                $errors[] = "سطر {$line}: المجمع السابق يتجاوز التكلفة ناقص القيمة المتبقية.";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        $depreciation = app(DepreciationService::class);
        DB::transaction(function () use ($records, $categories, $openingDate, $depreciation) {
            foreach ($records as $row) {
                $category = $categories->get($row['category']);
                $accumulated = round((float) ($row['opening_accumulated'] ?? 0), 2);
                $asset = FixedAsset::create([
                    'asset_category_id' => $category->id, 'code' => (string) $row['code'], 'name_ar' => $row['name_ar'],
                    'serial_number' => $row['serial_number'] ?? null, 'location' => $row['location'] ?? null,
                    'acquisition_date' => $row['acquisition_date'], 'depreciation_start_date' => $openingDate->copy()->startOfMonth()->toDateString(),
                    'cost' => (float) $row['cost'], 'salvage_value' => (float) ($row['salvage_value'] ?? 0),
                    'useful_life_months' => (int) ($row['useful_life_months'] ?? $category->useful_life_months),
                    'depreciation_method' => $category->depreciation_method, 'total_units' => $row['total_units'] ?? null, 'unit_label' => $row['unit_label'] ?? null,
                    'opening_accumulated' => $accumulated, 'accumulated_depreciation' => $accumulated, 'acquisition_vat' => 0, 'status' => 'active',
                ]);
                $depreciation->acquire($asset, 'opening');
            }
        });

        return 'تم استيراد '.count($records).' أصل ثابت كأصول افتتاحية بقيودها';
    }

    /**
     * Quotations from one sheet: a row per line, the rows sharing a
     * quotation_ref form one quotation (the reference of the previous
     * system is kept in its notes). All are created as drafts, or none.
     *
     * @return array<int, Quotation>
     */
    protected function importQuotations(array $records): array
    {
        $groups = collect($records)->groupBy(fn ($r) => (string) $r['quotation_ref'], true);
        $customers = Customer::query()->get(['id', 'code', 'name', 'price_list_id']);
        $importer = app(LineImporter::class);
        $errors = [];
        $documents = [];

        foreach ($groups as $ref => $rows) {
            $first = $rows->first();
            $customer = ! empty($first['customer_code'])
                ? $customers->first(fn ($c) => (string) $c->code === (string) $first['customer_code'])
                : $customers->first(fn ($c) => $c->name === ($first['customer_name'] ?? null));
            if (! $customer) {
                $errors[] = "العرض {$ref}: العميل ".($first['customer_code'] ?? $first['customer_name'] ?? '(فارغ)').' غير موجود.';

                continue;
            }
            $result = $importer->items(['code', 'name'], $rows->all(), 'sales', $customer);
            foreach ($result['errors'] as $error) {
                $errors[] = "العرض {$ref}: {$error}";
            }
            if (! $result['lines']) {
                continue;
            }
            $documents[] = [
                'customer_id' => $customer->id,
                'quotation_date' => $first['date'],
                'valid_until' => $first['valid_until'] ?? null,
                'notes' => trim(($first['notes'] ?? '')."\nمرجع العرض السابق: {$ref}"),
                'items' => $result['lines'],
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        return DB::transaction(fn () => array_map(fn ($data) => app(QuotationService::class)->create($data), $documents));
    }

    /**
     * One balanced opening entry from the trial balance at the go-live date.
     * Control accounts are refused: their balances come from the customer,
     * supplier and product imports, which also fill the sub-ledgers.
     */
    protected function importTrialBalance(array $rows, Carbon $date): JournalEntry
    {
        if (JournalEntry::where('source_type', 'opening_trial_balance')->where('status', JournalEntry::STATUS_POSTED)->exists()) {
            throw ValidationException::withMessages(['file' => 'سبق ترحيل ميزان افتتاحي. اعكس القيد السابق من دفتر القيود قبل استيراد ميزان جديد.']);
        }

        $map = app(AccountMap::class);
        $control = collect(self::CONTROL_ROLES)->mapWithKeys(fn ($source, $role) => [(int) $map->find($role) => $source])->except(0);
        $accounts = Account::whereIn('code', array_map(fn ($r) => (string) $r['account_code'], $rows))->get()->keyBy(fn ($a) => (string) $a->code);
        // As on a manual entry (JournalEntryController::guardControlAccounts): no box of a branch the user may not work in.
        $hiddenBoxes = BankAccount::hiddenLedgers($accounts->pluck('id'));

        $errors = [];
        $lines = [];
        foreach ($rows as $line => $row) {
            $code = (string) $row['account_code'];
            $debit = round((float) ($row['debit'] ?? 0), 2);
            $credit = round((float) ($row['credit'] ?? 0), 2);
            $account = $accounts->get($code);

            if (! $account) {
                $errors[] = "سطر {$line}: الحساب {$code} غير موجود في دليل الحسابات.";
            } elseif ($account->is_parent) {
                $errors[] = "سطر {$line}: الحساب {$code} حساب رئيسي؛ استخدم حساباً فرعياً.";
            } elseif ($source = $control->get($account->id)) {
                $errors[] = "سطر {$line}: الحساب {$code} حساب مراقبة؛ يُستورد رصيده من ملف «{$source}».";
            } elseif (in_array((int) $account->id, $hiddenBoxes, true)) {
                $errors[] = "سطر {$line}: الحساب {$code} مربوط بصندوق أو بنك لفرع آخر.";
            } elseif ($debit > 0 && $credit > 0) {
                $errors[] = "سطر {$line}: ضع المبلغ في المدين أو الدائن فقط.";
            } elseif ($debit > 0 || $credit > 0) {
                $lines[] = ['account_id' => $account->id, 'debit' => $debit, 'credit' => $credit, 'description' => $row['description'] ?? 'رصيد افتتاحي'];
            }
        }

        $debits = round(array_sum(array_column($lines, 'debit')), 2);
        $credits = round(array_sum(array_column($lines, 'credit')), 2);
        if (! $errors && ! $lines) {
            $errors[] = 'لا توجد مبالغ في الملف.';
        }
        if (! $errors && $debits !== $credits) {
            $errors[] = 'الميزان غير متوازن: المدين '.number_format($debits, 2).' والدائن '.number_format($credits, 2).' (الفرق '.number_format(abs($debits - $credits), 2).').';
        }
        if ($errors) {
            // Inertia shares the first message per key: send the row errors as one, a line each.
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
        }

        return app(PostingService::class)->post([
            'date' => $date,
            'reference' => 'OB-'.$date->format('Ymd'),
            'description' => 'ميزان المراجعة الافتتاحي في '.$date->format('Y-m-d'),
            'entry_type' => 'opening',
            'source_type' => 'opening_trial_balance',
            // Boxes of other branches were refused above unless the user may work in them: one opening entry for every box is meant.
            'cross_branch' => true,
            'lines' => $lines,
        ]);
    }
}
