<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\LetterOfGuarantee;
use App\Models\Project;
use App\Rules\BranchBox;
use App\Services\Projects\Guarantees;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Letters of guarantee (bid, performance, advance payment, retention): the register, and — for a letter recorded with
 * its bank account — its cash margin, commission, extensions, release and liquidation in the books.
 */
class GuaranteeController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate(['status' => 'nullable|in:active,released,expired,liquidated', 'type' => 'nullable|in:bid,performance,advance_payment,retention']);

        return Inertia::render('Projects/Guarantees', [
            'guarantees' => LetterOfGuarantee::with(['project:id,code,name', 'events' => fn ($q) => $q->orderBy('id')])
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
                ->orderBy('expiry_date')->paginate($this->perPage($request))->withQueryString(),
            'totals' => LetterOfGuarantee::where('status', 'active')->selectRaw('type, SUM(amount) as amount, SUM(cash_margin) as margin')->groupBy('type')->get(),
            'projects' => Project::whereIn('status', ['planning', 'active', 'on_hold'])->orderBy('code')->get(['id', 'code', 'name']),
            'bankAccounts' => BankAccount::where('is_active', true)->get(['id', 'name', 'type']),
            'filters' => $filters,
        ]);
    }

    public function store(Request $request, Guarantees $guarantees)
    {
        $guarantees->issue($this->validated($request));

        return back()->with('success', 'تم تسجيل خطاب الضمان');
    }

    public function update(Request $request, LetterOfGuarantee $guarantee, Guarantees $guarantees)
    {
        $guarantees->update($guarantee, $this->validated($request), $request->validate(['status' => 'required|in:active,released,expired,liquidated'])['status']);

        return back()->with('success', 'تم تحديث خطاب الضمان');
    }

    public function extend(Request $request, LetterOfGuarantee $guarantee, Guarantees $guarantees)
    {
        $guarantees->extend($guarantee, $request->validate([
            'date' => 'required|date',
            'expiry_date' => 'required|date',
            'commission' => 'nullable|numeric|min:0',
            'bank_account_id' => ['nullable', BranchBox::of(fn () => $guarantee->project?->branch_id)],
            'notes' => 'nullable|string|max:1000',
        ]));

        return back()->with('success', 'تم تمديد خطاب الضمان');
    }

    public function release(Request $request, LetterOfGuarantee $guarantee, Guarantees $guarantees)
    {
        $v = $request->validate(['date' => 'required|date', 'notes' => 'nullable|string|max:1000']);
        $guarantees->release($guarantee, $v['date'], $v['notes'] ?? null);

        return back()->with('success', 'تم الإفراج عن خطاب الضمان');
    }

    public function liquidate(Request $request, LetterOfGuarantee $guarantee, Guarantees $guarantees)
    {
        $v = $request->validate(['date' => 'required|date', 'amount' => 'nullable|numeric|gt:0', 'notes' => 'nullable|string|max:1000']);
        $guarantees->liquidate($guarantee, $v['date'], isset($v['amount']) ? (float) $v['amount'] : null, $v['notes'] ?? null);

        return back()->with('success', 'تم تسجيل تسييل خطاب الضمان');
    }

    protected function validated(Request $request): array
    {
        return $request->validate([
            // A project the user can see: his company's and his branch's.
            'project_id' => ['nullable', 'integer', fn ($attribute, $value, $fail) => Project::whereKey($value)->exists() || $fail('المشروع غير موجود أو ليس في فرعك.')],
            'type' => 'required|in:bid,performance,advance_payment,retention',
            'number' => 'required|string|max:100',
            'bank_name' => 'required|string|max:255',
            'beneficiary' => 'required|string|max:255',
            'amount' => 'required|numeric|gt:0',
            'cash_margin' => 'nullable|numeric|min:0|lte:amount',
            // The bank the margin and the commission were taken from: with it the letter is posted to the books.
            'bank_account_id' => ['nullable', BranchBox::of(fn () => $request->filled('project_id') ? Project::whereKey($request->input('project_id'))->value('branch_id') : null)],
            'commission' => 'nullable|numeric|min:0',
            'issue_date' => 'required|date',
            'expiry_date' => 'required|date|after:issue_date',
            'notes' => 'nullable|string|max:2000',
        ]);
    }
}
