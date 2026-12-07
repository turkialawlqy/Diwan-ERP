<?php

namespace App\Http\Controllers\Purchases;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\JournalEntryLine;
use App\Models\SupplierGroup;
use App\Services\Accounting\AccountMap;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Supplier groups; a group may post its suppliers' payables to its own ledger account. */
class SupplierGroupController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:active,inactive,all']);
        $status = $filters['status'] ?? 'active';

        $groups = SupplierGroup::query()->with('account:id,code,name_ar')
            ->withCount(['suppliers', 'suppliers as active_suppliers_count' => fn ($q) => $q->where('status', 'active')])
            ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")))
            ->orderBy('code')->get();

        return Inertia::render('Purchases/SupplierGroups/Index', [
            'groups' => $groups,
            'total' => SupplierGroup::count(),
            'active' => SupplierGroup::where('is_active', true)->count(),
            'filters' => ['search' => $filters['search'] ?? '', 'status' => $status],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Purchases/SupplierGroups/Form', ['group' => null] + $this->lookups());
    }

    public function edit(SupplierGroup $group): Response
    {
        return Inertia::render('Purchases/SupplierGroups/Form', ['group' => $group] + $this->lookups($group));
    }

    public function store(Request $request)
    {
        $group = SupplierGroup::create($this->validated($request));

        if ($json = $this->createdResponse($request, $group, $group->name)) {
            return $json;
        }

        return redirect()->route('purchases.supplier-groups.index')->with('success', 'تمت إضافة مجموعة الموردين');
    }

    public function update(Request $request, SupplierGroup $group)
    {
        $data = $this->validated($request, $group);

        // Suppliers already posted to the account they use now (the group's, else the general payables): moving the
        // group would split their balances. A group that had no account of its own is no exception.
        $general = app(AccountMap::class)->find('payables');
        $current = (int) ($group->account_id ?: $general);
        if ($current && $current !== (int) (($data['account_id'] ?? null) ?: $general)
            && JournalEntryLine::where('account_id', $current)->where('party_type', 'supplier')->whereIn('party_id', $group->suppliers()->pluck('id'))->exists()) {
            throw ValidationException::withMessages(['account_id' => 'لا يمكن تغيير حساب المجموعة بعد وجود حركات لمورديها عليه.']);
        }

        $group->update($data);

        return redirect()->route('purchases.supplier-groups.index')->with('success', 'تم تحديث مجموعة الموردين');
    }

    public function destroy(SupplierGroup $group)
    {
        if ($group->suppliers()->exists()) {
            return back()->with('error', 'لا يمكن حذف مجموعة فيها موردون؛ انقلهم إلى مجموعة أخرى أولاً.');
        }
        $group->delete();

        return redirect()->route('purchases.supplier-groups.index')->with('success', 'تم حذف المجموعة');
    }

    /** Only accounts validated() accepts (SupplierGroup::accountOptions), the group's own included. */
    protected function lookups(?SupplierGroup $group = null): array
    {
        return ['accounts' => SupplierGroup::accountOptions($group)->orderBy('code')->get(['id', 'code', 'name_ar'])];
    }

    protected function validated(Request $request, ?SupplierGroup $group = null): array
    {
        $companyId = app(TenantManager::class)->getTenantId();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('supplier_groups', 'code')->where('company_id', $companyId)->ignore($group?->id)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            // Payments and credit purchases of the group's suppliers in every branch post here: a payables account, never a
            // box's ledger nor another account the system posts to (default cash, input VAT...). They post by themselves,
            // without a cost center (DocumentPoster), so a new choice is active and needs none; the group's own account
            // is left as it is (older data), as in SupplierGroup::accountOptions.
            'account_id' => ['nullable', 'tenant_exists:accounts,id', function ($attribute, $value, $fail) use ($group) {
                $account = $value ? Account::find($value) : null;
                $roles = collect(app(AccountMap::class)->all())->except('payables')->filter()->map(fn ($id) => (int) $id)->all();
                $current = $account && (int) $account->id === (int) $group?->account_id;
                if ($account && ($account->type !== 'liability' || $account->is_parent)) {
                    $fail('اختر حسابًا فرعيًا من الخصوم (ذمم الموردين).');
                } elseif ($account && (BankAccount::boxLedgers([$account->id]) || in_array((int) $account->id, $roles, true))) {
                    $fail('هذا الحساب حساب صندوق أو بنك أو حساب آلي آخر؛ اختر حساب ذمم موردين.');
                } elseif ($account && ! $current && ! $account->is_active) {
                    $fail('هذا الحساب موقوف؛ اختر حسابًا نشطًا.');
                } elseif ($account && ! $current && $account->requires_cost_center) {
                    $fail('هذا الحساب يتطلب مركز تكلفة، والنظام يرحّل ذمم الموردين بلا مركز تكلفة؛ اختر حساب ذمم لا يتطلب مركز تكلفة.');
                }
            }],
            'is_active' => 'boolean',
        ]);
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }
}
