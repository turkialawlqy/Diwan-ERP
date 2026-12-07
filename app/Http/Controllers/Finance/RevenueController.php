<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CostCenter;
use App\Models\Project;
use App\Models\Revenue;
use App\Rules\BranchBox;
use App\Services\Accounting\DimensionPolicy;
use App\Services\Accounting\DocumentPoster;
use App\Services\Accounting\FiscalCalendar;
use App\Services\Tax\TaxProfile;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RevenueController extends Controller
{
    public function index(Request $request): Response
    {
        $query = Revenue::with(['account', 'bankAccount', 'creator'])->latest('revenue_date');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('revenue_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }

        $revenues = $query->inActiveYear('revenue_date')->paginate(15)->withQueryString();

        $stats = [
            'total_revenues' => Revenue::sum('total_amount'),
            'total_tax' => Revenue::sum('tax_amount'),
            'count' => Revenue::count(),
            'categories' => Revenue::distinct()->pluck('category'),
        ];

        $revenueAccounts = Account::where('type', 'revenue')->where('is_parent', false)->get(['id', 'code', 'name_ar', 'requires_cost_center']);
        $bankAccounts = BankAccount::withLedgerBalances(BankAccount::where('is_active', true)->get(['id', 'name', 'type', 'account_id', 'current_balance']));

        return Inertia::render('Finance/Revenues/Index', [
            'revenues' => $revenues,
            'stats' => $stats,
            'revenueAccounts' => $revenueAccounts,
            'bankAccounts' => $bankAccounts,
            'filters' => $request->only(['search', 'category']),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Finance/Revenues/Form', [
            'costCenters' => CostCenter::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name_ar']),
            'projects' => Project::orderBy('name')->get(['id', 'name']),
            'dimensionPolicy' => app(DimensionPolicy::class)->modes(),
            'revenueAccounts' => Account::where('type', 'revenue')->where('is_parent', false)->get(['id', 'code', 'name_ar', 'requires_cost_center']),
            'bankAccounts' => BankAccount::withLedgerBalances(BankAccount::where('is_active', true)->get(['id', 'name', 'type', 'account_id', 'current_balance'])),
        ]);
    }

    public function store(Request $request, ?Revenue $replace = null)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            // What the form lists: a posting (non-parent) revenue account of the company.
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where(fn ($q) => $q->where('company_id', app(TenantManager::class)->getTenantId())->where('type', 'revenue')->where('is_parent', false))],
            // A box of the voucher's branch (a new voucher: the top bar's).
            'bank_account_id' => ['nullable', BranchBox::of($replace?->branch_id)],
            'cost_center_id' => 'nullable|tenant_exists:cost_centers,id',
            'project_id' => 'nullable|tenant_exists:projects,id',
            'category' => 'required|string|max:100',
            'amount' => 'required|numeric|min:0.01',
            'tax_amount' => 'nullable|numeric|min:0',
            'taxable' => 'boolean',
            'revenue_date' => 'required|date',
            'payment_method' => 'required|string',
            'reference_number' => 'nullable|string|max:100',
            'customer_name' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ], ['account_id.exists' => 'اختر حساب إيرادات فرعيًا.']);

        // No VAT unless the voucher is marked taxable (government fees, salaries,
        // unregistered vendors carry none).
        $tax = ($validated['taxable'] ?? false) ? (float) ($validated['tax_amount'] ?? round($validated['amount'] * TaxProfile::rate() / 100, 2)) : 0.0;
        if ($tax > 0 && ! TaxProfile::current()->vatMatches((float) $validated['amount'], $tax)) {
            throw ValidationException::withMessages(['tax_amount' => 'الضريبة يجب أن تكون '.TaxProfile::current()->ratesLabel().' من المبلغ قبل الضريبة.']);
        }
        $total = $validated['amount'] + $tax;

        $revenue = DB::transaction(function () use ($validated, $tax, $total, $replace) {
            // Editing: undo the old voucher (entry and box balance), keep its record and number.
            if ($replace) {
                if (app(FiscalCalendar::class)->closedFor($replace->revenue_date, (int) $replace->company_id, $replace->branch_id)) {
                    throw ValidationException::withMessages(['revenue_date' => 'السند في فترة محاسبية مقفلة: لا يُعدَّل ولا يُحذف. سجّل سندًا مقابلًا في الفترة الحالية.']);
                }
                $this->undo($replace, 'تعديل سند رقم '.$replace->revenue_number);
            }
            $revenueNumber = $replace?->revenue_number ?? $this->nextNumber('revenue', $validated['revenue_date'] ?? null);

            $attributes = [
                'revenue_number' => $revenueNumber,
                'account_id' => $validated['account_id'] ?? null,
                'bank_account_id' => $validated['bank_account_id'] ?? null,
                'cost_center_id' => $validated['cost_center_id'] ?? null,
                'project_id' => $validated['project_id'] ?? null,
                'title' => $validated['title'],
                'category' => $validated['category'],
                'amount' => $validated['amount'],
                'tax_amount' => $tax,
                'total_amount' => $total,
                'revenue_date' => $validated['revenue_date'],
                'payment_method' => $validated['payment_method'],
                'reference_number' => $validated['reference_number'] ?? null,
                'customer_name' => $validated['customer_name'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $replace?->created_by ?? auth()->id(),
            ];
            $revenue = $replace ? tap($replace)->update($attributes) : Revenue::create($attributes);

            // Add to bank account balance if specified
            if (! empty($validated['bank_account_id'])) {
                $bank = BankAccount::find($validated['bank_account_id']);
                if ($bank) {
                    $bank->increment('current_balance', $total);
                }
            }

            app(DocumentPoster::class)->revenue($revenue);

            return $revenue;
        });
        $revenueNumber = $revenue->revenue_number;

        return redirect()->route('finance.revenues.index')
            ->with('success', $replace ? "تم تعديل سند الإيراد رقم {$revenueNumber}" : "تم تسجيل سند الإيراد بنجاح برقم {$revenueNumber}");
    }

    public function destroy(Revenue $revenue)
    {
        // A closed period keeps its vouchers: the VAT return of that period is read from them.
        if (app(FiscalCalendar::class)->closedFor($revenue->revenue_date, (int) $revenue->company_id, $revenue->branch_id)) {
            return back()->with('error', 'السند في فترة محاسبية مقفلة: لا يُعدَّل ولا يُحذف. سجّل سندًا مقابلًا في الفترة الحالية.');
        }
        // Cancelling a voucher reverses its journal entry; the audit log keeps the record.
        DB::transaction(function () use ($revenue) {
            $this->undo($revenue, 'إلغاء سند رقم '.$revenue->revenue_number);
            $revenue->delete();
        });

        return redirect()->route('finance.revenues.index')
            ->with('success', 'تم حذف سند الإيراد بنجاح');
    }

    public function edit(Revenue $revenue): Response
    {
        return $this->create()->with('revenue', $revenue);
    }

    public function update(Request $request, Revenue $revenue)
    {
        return $this->store($request, $revenue);
    }

    /** Reverse the voucher's entry and give its amount back to the cash / bank box. */
    protected function undo(Revenue $revenue, string $description): void
    {
        app(DocumentPoster::class)->reverse($revenue, $description);
        if ($revenue->bank_account_id && ($bank = BankAccount::find($revenue->bank_account_id))) {
            $bank->decrement('current_balance', $revenue->total_amount);
        }
    }
}
