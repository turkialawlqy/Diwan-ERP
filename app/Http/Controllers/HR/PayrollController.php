<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeAdjustment;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Rules\BranchBox;
use App\Services\HR\PayrollService;
use App\Services\Settings\CompanyPolicy;
use App\Services\Tax\CountryFeatures;
use App\Services\Tax\TaxProfile;
use App\Services\TenantManager;
use App\Services\Workflow\ApprovalGate;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PayrollController extends Controller
{
    public function __construct(protected PayrollService $payrolls) {}

    public function index(Request $request): Response
    {
        return Inertia::render('HR/Payroll/Index', [
            'payrolls' => Payroll::with('branchScope:id,name_ar')->withCount('items')->orderByDesc('year')->orderByDesc('month')->orderBy('scope_branch_id')->paginate($this->perPage($request)),
            'branches' => Branch::where('is_active', true)->orderBy('id')->get(['id', 'name_ar']),
            'stats' => [
                'employees' => Employee::where('status', 'active')->count(),
                'monthly_wages' => (float) Employee::where('status', 'active')->sum('total_salary'),
                'last_net' => (float) Payroll::orderByDesc('year')->orderByDesc('month')->value('net_total'),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year' => 'required|integer|min:2020|max:2100',
            'notes' => 'nullable|string|max:500',
            // Empty: one run for the whole company; a branch: a run of that branch's employees only.
            'branch_id' => 'nullable|tenant_exists:branches,id',
        ]);
        $payroll = $this->payrolls->generate((int) $validated['year'], (int) $validated['month'], $validated['notes'] ?? null, ((int) ($validated['branch_id'] ?? 0)) ?: null);

        return redirect()->route('hr.payroll.show', $payroll->id)->with('success', "تم إعداد مسير الرواتب {$payroll->payroll_number} كمسودة");
    }

    public function show(Request $request, Payroll $payroll): Response
    {
        $search = trim((string) $request->input('search'));

        return Inertia::render('HR/Payroll/Show', [
            'payroll' => $payroll,
            // A page of lines at a time (a run of thousands is not sent whole), with the totals of the whole run.
            'items' => PayrollItem::with('employee:id,name,employee_number,nationality,iban')->where('payroll_id', $payroll->id)
                ->when($search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('name', 'like', "%{$search}%")->orWhere('employee_number', 'like', "%{$search}%")))
                ->orderBy('id')->paginate(min(200, max(10, (int) $request->input('per_page', 100))))->withQueryString(),
            'totals' => PayrollItem::where('payroll_id', $payroll->id)->selectRaw('COUNT(*) as lines, COALESCE(SUM(basic_salary), 0) as basic_salary, COALESCE(SUM(allowances), 0) as allowances,
                COALESCE(SUM(overtime), 0) as overtime, COALESCE(SUM(bonuses), 0) as bonuses, COALESCE(SUM(absence_deduction), 0) as absence_deduction,
                COALESCE(SUM(gross_salary), 0) as gross_salary, COALESCE(SUM(other_deductions), 0) as other_deductions')->first(),
            'search' => $search,
            'adjustments' => EmployeeAdjustment::with('employee:id,name')->where('year', $payroll->year)->where('month', $payroll->month)->get(),
            'employees' => Employee::where('status', '!=', 'terminated')->orderBy('name')->get(['id', 'name']),
            'bankAccounts' => BankAccount::where('is_active', true)->get(['id', 'name', 'type']),
            'attendanceGaps' => $payroll->status === 'draft' ? $this->payrolls->attendanceGaps($payroll) : [],
        ]);
    }

    public function recalculate(Payroll $payroll)
    {
        $this->payrolls->recalculate($payroll);

        return back()->with('success', 'تم إعادة احتساب المسير');
    }

    public function approve(Payroll $payroll)
    {
        // Worked out again before anything else, so that the approval asked for is for the amount really posted.
        $this->payrolls->assertFresh($payroll);
        $payroll->refresh();
        app(ApprovalGate::class)->check('payroll', ApprovalGate::keyOf($payroll), (float) $payroll->net_total, "مسير رواتب {$payroll->month}/{$payroll->year}");
        $this->payrolls->approve($payroll);

        return back()->with('success', 'تم اعتماد المسير وقيد الاستحقاق');
    }

    public function unapprove(Payroll $payroll)
    {
        $this->payrolls->unapprove($payroll);

        return back()->with('success', 'أُلغي اعتماد المسير وعُكس قيده؛ يمكنك تعديله وإعادة اعتماده.');
    }

    public function unpay(Payroll $payroll)
    {
        $this->payrolls->unpay($payroll);

        return back()->with('success', 'أُلغي صرف المسير وعُكس قيد الصرف؛ المسير معتمد بانتظار الصرف.');
    }

    public function destroy(Payroll $payroll)
    {
        $this->payrolls->deleteDraft($payroll);

        return redirect()->route('hr.payroll.index')->with('success', 'حُذفت مسودة المسير');
    }

    public function pay(Request $request, Payroll $payroll)
    {
        $validated = $request->validate(['date' => 'required|date', 'bank_account_id' => ['nullable', BranchBox::of($payroll->branch_id)], 'amount' => 'nullable|numeric|gt:0']);
        $this->payrolls->pay($payroll, $validated['bank_account_id'] ?? null, $validated['date'], isset($validated['amount']) ? (float) $validated['amount'] : null);

        return back()->with('success', $payroll->refresh()->status === 'paid' ? 'تم صرف الرواتب' : 'سُجّلت دفعة من صافي المسير؛ الباقي بانتظار الصرف.');
    }

    public function storeAdjustment(Request $request, Payroll $payroll)
    {
        if ($payroll->status !== 'draft') {
            throw ValidationException::withMessages(['payroll' => 'المسير معتمد؛ سجّل التعديل في الشهر التالي.']);
        }
        $validated = $request->validate([
            'employee_id' => 'required|tenant_exists:employees,id',
            'type' => 'required|in:bonus,commission,overtime_hours,penalty,deduction',
            'amount' => 'required|numeric|gt:0',
            'description' => 'nullable|string|max:500',
        ]);
        // Art. 66: a fine for one violation may not exceed five days' wage.
        if ($validated['type'] === 'penalty') {
            $employee = Employee::findOrFail($validated['employee_id']);
            $daily = ((float) $employee->basic_salary + (float) $employee->housing_allowance + (float) $employee->transport_allowance + (float) $employee->other_allowances)
                / (int) CompanyPolicy::get('hr.month_days', 30);
            if ((float) $validated['amount'] > round($daily * 5, 2) + 0.005) {
                throw ValidationException::withMessages(['amount' => 'الجزاء عن المخالفة الواحدة لا يتجاوز أجر خمسة أيام ('.number_format($daily * 5, 2).') وفق المادة 66.']);
            }
        }
        EmployeeAdjustment::create($validated + ['year' => $payroll->year, 'month' => $payroll->month, 'created_by' => auth()->id()]);
        $this->payrolls->recalculateEmployee($payroll, (int) $validated['employee_id']);

        return back()->with('success', 'تم تسجيل التعديل وإعادة الاحتساب');
    }

    public function destroyAdjustment(Payroll $payroll, EmployeeAdjustment $adjustment)
    {
        abort_unless($payroll->status === 'draft' && $adjustment->year == $payroll->year && $adjustment->month == $payroll->month, 422);
        $adjustment->delete();
        $this->payrolls->recalculateEmployee($payroll, (int) $adjustment->employee_id);

        return back()->with('success', 'تم حذف التعديل');
    }

    /**
     * Salary file for Mudad (?format=mudad) or the company's bank
     * (?format=bank). Refused with the list of employees to fix when the
     * file would be rejected on upload.
     */
    public function wps(Request $request, Payroll $payroll)
    {
        $bank = $request->query('format') === 'bank';
        // Mudad is the Saudi wage-protection file; the bank file is for every country.
        abort_if(! $bank && ! CountryFeatures::has('wps', TaxProfile::forBranch($payroll->branch_id ?: null)), 404);
        // The file pays what was approved: a draft can still change after the bank has the file.
        if ($payroll->status === 'draft') {
            return back()->withErrors(['wps' => 'اعتمد المسير أولاً؛ ملف الرواتب يُصدَّر من مسير معتمد حتى لا يختلف المدفوع عن المرحَّل.']);
        }
        if ($issues = $this->payrolls->wpsIssues($payroll)) {
            return back()->withErrors(['wps' => implode("\n", array_slice($issues, 0, 30))]);
        }

        $csv = $bank ? $this->payrolls->bankFile($payroll) : $this->payrolls->wpsFile($payroll);
        $name = ($bank ? 'BANK-' : 'WPS-').$payroll->payroll_number.'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    public function payslip(Payroll $payroll, PayrollItem $item)
    {
        abort_unless((int) $item->payroll_id === (int) $payroll->id, 404);

        return Inertia::render('HR/Payroll/Payslip', [
            'payroll' => $payroll,
            'item' => $item->load('employee:id,name,employee_number,job_title,national_id,iban,bank_name,hire_date'),
            'company' => app(TenantManager::class)->getCompany()?->only(['name', 'tax_number', 'commercial_registration']),
            'pdfUrl' => route('documents.pdf', ['type' => 'payslip', 'id' => $item->id]),
        ]);
    }
}
