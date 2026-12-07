<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\DimensionPolicy;
use App\Services\Accounting\PartyAccounts;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\SourceDocument;
use App\Services\TenantManager;
use App\Services\Workflow\ApprovalGate;
use App\Support\PickerOptions;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class JournalEntryController extends Controller
{
    /** Control accounts whose lines must name the customer / supplier, so the sub-ledgers stay equal to the GL. */
    protected const PARTY_ROLES = ['receivables' => 'customer', 'payables' => 'supplier'];

    /** Accounts kept by documents (stock movements, receipts); manual postings need accounting.journals.manage. */
    protected const DOCUMENT_ROLES = ['inventory', 'grni'];

    public function __construct(protected PostingService $posting, protected AccountMap $map) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|in:draft,posted,reversed',
            'entry_type' => 'nullable|string|max:20',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'created_by' => 'nullable|integer',
            'source' => 'nullable|string|max:120',
        ]);

        $query = JournalEntry::with(['lines.account:id,code,name_ar', 'creator:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['entry_type'] ?? null, fn ($q, $v) => $q->where('entry_type', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('date', '<=', $v.' 23:59:59'))
            ->when($filters['created_by'] ?? null, fn ($q, $v) => $q->where('created_by', $v))
            ->when($filters['source'] ?? null, fn ($q, $v) => $v === 'none' ? $q->whereNull('source_type') : $q->where('source_type', $v))
            ->when($filters['search'] ?? null, function ($q, $search) {
                $q->where(fn ($q) => $q->where('entry_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('reference', 'like', "%{$search}%"));
            })
            ->inActiveYear('date', ! ($filters['from'] ?? null) && ! ($filters['to'] ?? null))
            ->orderByDesc('date')
            ->orderByDesc('id');

        $entries = $query->paginate($this->perPage($request, 15))->withQueryString();
        $sources = app(SourceDocument::class);
        $entries->getCollection()->transform(function ($entry) use ($sources) {
            $entry->source = $sources->describe($entry->source_type, $entry->source_id);

            return $entry;
        });

        $stats = [
            'total_entries' => JournalEntry::count(),
            'total_volume' => (float) JournalEntry::where('status', JournalEntry::STATUS_POSTED)->sum('total_debit'),
            'posted_count' => JournalEntry::where('status', JournalEntry::STATUS_POSTED)->count(),
            'draft_count' => JournalEntry::where('status', JournalEntry::STATUS_DRAFT)->count(),
            // Entries by kind (manual, system, opening, closing...) for the active filters' year.
            'by_type' => JournalEntry::query()->inActiveYear('date', ! ($filters['from'] ?? null) && ! ($filters['to'] ?? null))
                ->selectRaw('entry_type, COUNT(*) as n')->groupBy('entry_type')->pluck('n', 'entry_type'),
        ];

        return Inertia::render('Accounting/Journals/Index', [
            'entries' => $entries,
            'stats' => $stats,
            'filters' => $filters,
            'creators' => User::whereIn('id', JournalEntry::query()->whereNotNull('created_by')->distinct()->pluck('created_by'))->orderBy('name')->get(['id', 'name']),
            'sourceTypes' => JournalEntry::query()->whereNotNull('source_type')->distinct()->pluck('source_type')
                ->map(fn ($t) => ['value' => $t, 'label' => $sources->describe($t, null)['label']])->values(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Accounting/Journals/Form', [
            'accounts' => Account::where('is_parent', false)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name_ar', 'type', 'requires_cost_center']),
            'costCenters' => CostCenter::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name_ar']),
            'projects' => Project::orderBy('name')->get(['id', 'name']),
            'dimensionPolicy' => app(DimensionPolicy::class)->modes(),
            'customers' => PickerOptions::from(Customer::orderBy('name'), ['id', 'name', 'code', 'customer_group_id']),
            'suppliers' => PickerOptions::from(Supplier::orderBy('name'), ['id', 'name', 'supplier_group_id']),
            'partyAccounts' => $this->partyAccounts(),
            'partyGroups' => $this->partyGroups(),
            'bankAccounts' => BankAccount::where('is_active', true)->whereNotNull('account_id')->orderBy('name')->get(['id', 'name', 'type', 'account_id']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'reference' => 'nullable|string|max:100',
            'description' => 'required|string|max:1000',
            'entry_type' => 'nullable|in:manual,opening,adjustment',
            'save_as' => 'nullable|in:draft,posted',
            'lines' => 'required|array|min:2|max:500',
            'lines.*.account_id' => 'required|tenant_exists:accounts,id',
            'lines.*.cost_center_id' => 'nullable|tenant_exists:cost_centers,id',
            'lines.*.project_id' => 'nullable|tenant_exists:projects,id',
            'lines.*.description' => 'nullable|string|max:500',
            'lines.*.debit' => 'required|numeric|min:0',
            'lines.*.credit' => 'required|numeric|min:0',
            'lines.*.party_type' => 'nullable|in:customer,supplier,bank',
            'lines.*.party_id' => 'nullable|integer',
        ]);
        $this->guardPartiesBelongToCompany($validated['lines']);
        $this->guardControlAccounts($validated['lines'], $request);

        $status = ($validated['save_as'] ?? 'posted') === 'draft' ? JournalEntry::STATUS_DRAFT : JournalEntry::STATUS_POSTED;

        if ($status === JournalEntry::STATUS_POSTED && ! $request->user()->can('accounting.journals.post')) {
            abort(403, 'ليس لديك صلاحية ترحيل القيود. احفظ القيد كمسودة.');
        }

        if ($status === JournalEntry::STATUS_POSTED) {
            app(ApprovalGate::class)->check('journal', ApprovalGate::keyFor(['d' => $validated['date'], 'desc' => $validated['description'], 'lines' => collect($validated['lines'])->map(fn ($l) => [$l['account_id'] ?? null, (float) ($l['debit'] ?? 0), (float) ($l['credit'] ?? 0)])->all()]), (float) collect($validated['lines'])->sum(fn ($l) => (float) ($l['debit'] ?? 0)), 'قيد يدوي: '.$validated['description']);
        }

        $entry = $this->posting->post([
            'date' => $validated['date'],
            'reference' => $validated['reference'] ?? null,
            'description' => $validated['description'],
            'entry_type' => $validated['entry_type'] ?? 'manual',
            'status' => $status,
            // guardControlAccounts let through only boxes of branches the user may work in: moving cash between two of them is meant.
            'cross_branch' => true,
            'lines' => collect($validated['lines'])->map(fn ($line) => [
                'account_id' => (int) $line['account_id'],
                'cost_center_id' => $line['cost_center_id'] ?? null,
                'project_id' => $line['project_id'] ?? null,
                // Hand-made opening entries are exempt from the dimension policy.
                'dimensions' => ($validated['entry_type'] ?? 'manual') !== 'opening',
                'description' => $line['description'] ?? $validated['description'],
                'debit' => (float) $line['debit'],
                'credit' => (float) $line['credit'],
                'party_type' => ! empty($line['party_id']) ? $line['party_type'] : null,
                'party_id' => ! empty($line['party_id']) ? (int) $line['party_id'] : null,
            ])->all(),
        ]);

        return redirect()->route('accounting.journals.index')
            ->with('success', $status === JournalEntry::STATUS_DRAFT
                ? "تم حفظ القيد كمسودة برقم {$entry->entry_number}"
                : "تم ترحيل القيد اليومي بنجاح برقم {$entry->entry_number}");
    }

    public function show(JournalEntry $entry): Response
    {
        $entry->load(['lines.account', 'lines.costCenter', 'creator', 'branch', 'reversalOf:id,entry_number', 'reversedBy:id,entry_number']);

        // Names of the auxiliary accounts (customer / supplier / bank) the lines point at.
        $names = [];
        foreach (['customer' => Customer::class, 'supplier' => Supplier::class, 'bank' => BankAccount::class] as $type => $model) {
            $ids = $entry->lines->where('party_type', $type)->pluck('party_id')->filter()->unique();
            if ($ids->isNotEmpty()) {
                $names[$type] = $model::withoutGlobalScopes()->where('company_id', $entry->company_id)->whereIn('id', $ids)->pluck('name', 'id');
            }
        }

        return Inertia::render('Accounting/Journals/Show', [
            'entry' => $entry,
            'parties' => $names,
            'source' => app(SourceDocument::class)->describe($entry->source_type, $entry->source_id),
        ]);
    }

    /**
     * Post a draft entry.
     */
    public function post(Request $request, JournalEntry $entry)
    {
        $this->guardControlAccounts($entry->lines()->get(['account_id', 'party_type', 'party_id'])->toArray(), $request);
        $this->posting->postDraft($entry, crossBranch: true);

        return back()->with('success', "تم ترحيل القيد {$entry->entry_number}");
    }

    /**
     * Reverse a posted entry. Entries generated by documents must be cancelled
     * from their document so the document and the ledger stay consistent.
     */
    public function reverse(Request $request, JournalEntry $entry)
    {
        $validated = $request->validate([
            'date' => 'nullable|date',
            'reason' => 'nullable|string|max:255',
        ]);

        if (! in_array($entry->entry_type, ['manual', 'opening', 'adjustment', 'recurring'], true)) {
            return back()->with('error', 'هذا القيد ناتج عن مستند (فاتورة/سند). قم بإلغاء المستند نفسه.');
        }

        $reason = $validated['reason'] ?? null;

        $reversal = $this->posting->reverse(
            $entry,
            $validated['date'] ?? null,
            $reason ? 'عكس القيد '.$entry->entry_number.' - '.$reason : null,
        );

        return redirect()->route('accounting.journals.show', $reversal->id)
            ->with('success', "تم عكس القيد بالقيد رقم {$reversal->entry_number}");
    }

    /**
     * Delete a draft entry (posted entries are never deleted).
     */
    public function destroy(JournalEntry $entry)
    {
        if ($entry->status !== JournalEntry::STATUS_DRAFT) {
            return back()->with('error', 'لا يمكن حذف قيد مرحّل. استخدم عكس القيد.');
        }

        $entry->lines()->delete();
        $entry->delete();

        return redirect()->route('accounting.journals.index')->with('success', 'تم حذف مسودة القيد');
    }

    /**
     * Control accounts that take an auxiliary account (the customer, supplier, or bank / cash box behind them):
     * account id => customer | supplier | bank.
     *
     * @return array<string, string>
     */
    protected function partyAccounts(): array
    {
        $map = [];
        foreach (app(PartyAccounts::class)->receivableAccountIds() as $id) {
            $map[(string) $id] = 'customer';
        }
        foreach (app(PartyAccounts::class)->payableAccountIds() as $id) {
            $map[(string) $id] ??= 'supplier';
        }
        foreach (BankAccount::whereNotNull('account_id')->pluck('account_id') as $id) {
            $map[(string) $id] ??= 'bank';
        }

        return $map;
    }

    /**
     * What the form needs to offer, on a control account, only the parties that post to it: per party type the general
     * account and each group's own account (PartyAccounts; the server checks the same in guardControlAccounts).
     *
     * @return array<string, array{general: ?int, groups: array<int, int>}>
     */
    protected function partyGroups(): array
    {
        $out = [];
        foreach (PartyAccounts::KINDS as $kind => [, $group, , $role]) {
            $out[$kind] = [
                'general' => $this->map->find($role),
                'groups' => $group::whereNotNull('account_id')->pluck('account_id', 'id')->map(fn ($id) => (int) $id)->all(),
            ];
        }

        return $out;
    }

    /**
     * Receivable / payable lines must name their customer / supplier, one that posts to that very control account
     * (its group's, else the general one), and inventory / GRNI are only adjusted manually with a dedicated permission.
     */
    /** A line's customer / supplier / bank must be one of this company's (the id comes from the browser). */
    protected function guardPartiesBelongToCompany(array $lines): void
    {
        $companyId = app(TenantManager::class)->getTenantId();
        $models = ['customer' => Customer::class, 'supplier' => Supplier::class, 'bank' => BankAccount::class];
        foreach ($lines as $i => $line) {
            if (empty($line['party_id'])) {
                continue;
            }
            $model = $models[$line['party_type'] ?? ''] ?? null;
            $query = $model ? $model::withoutGlobalScopes()->where('company_id', $companyId) : null;
            // A box of a branch the user may not work in answers as one that does not exist.
            if ($model === BankAccount::class && ($user = auth()->user())) {
                $query->inBranchesOf($user);
            }
            if (! $query || ! $query->whereKey($line['party_id'])->exists()) {
                throw ValidationException::withMessages(["lines.{$i}.party_id" => 'الطرف المحدد في السطر غير موجود في منشأتك.']);
            }
        }
    }

    protected function guardControlAccounts(array $lines, Request $request): void
    {
        $parties = collect($this->partyAccounts())->mapWithKeys(fn ($type, $id) => [(int) $id => $type])->reject(fn ($type) => $type === 'bank');
        $documentAccounts = collect(self::DOCUMENT_ROLES)->map(fn ($role) => (int) $this->map->find($role))->filter()->all();
        $otherBranchBoxes = BankAccount::hiddenLedgers(array_column($lines, 'account_id'));
        $partyAccounts = app(PartyAccounts::class);
        $companyId = (int) app(TenantManager::class)->getTenantId();
        $errors = [];

        foreach (array_values($lines) as $i => $line) {
            $accountId = (int) $line['account_id'];
            $partyId = (int) ($line['party_id'] ?? 0);
            $partyType = $line['party_type'] ?? null;

            if ($expected = $parties->get($accountId)) {
                if (! $partyId || $partyType !== $expected) {
                    $errors["lines.{$i}.party_id"] = $expected === 'customer' ? 'اختر العميل لسطر حساب العملاء.' : 'اختر المورد لسطر حساب الموردين.';
                }
            }
            if ($partyId && $partyType === 'bank') {
                if (! BankAccount::whereKey($partyId)->where('account_id', $accountId)->exists()) {
                    $errors["lines.{$i}.party_id"] = 'الحساب المساعد لا يتبع حساب البنك/الصندوق المختار.';
                }
            } elseif ($partyId && ! ($partyType === 'customer' ? Customer::whereKey($partyId)->exists() : Supplier::whereKey($partyId)->exists())) {
                $errors["lines.{$i}.party_id"] = 'الطرف المحدد غير موجود.';
            } elseif ($partyId && $expected && $partyType === $expected && ($own = $partyAccounts->accountFor($expected, $partyId, $companyId)) && $own !== $accountId) {
                // A party of another group: its balance lives on another control account, and this line would split it.
                $account = Account::whereKey($own)->first(['code', 'name_ar']);
                $errors["lines.{$i}.party_id"] = ($expected === 'customer' ? 'هذا العميل' : 'هذا المورد').' لا يتبع الحساب الرقابي المختار؛ حسابه حسب مجموعته: '.($account ? $account->code.' - '.$account->name_ar : $own).'.';
            }
            if (in_array($accountId, $documentAccounts, true) && ! $request->user()->can('accounting.journals.manage')) {
                $errors["lines.{$i}.account_id"] = 'حساب المخزون والبضاعة المستلمة غير المفوترة يُحدَّث من المستندات. القيد اليدوي عليه يحتاج صلاحية «إدارة القيود».';
            }
            // A box's ledger account is that box's balance: a box of a branch the user may not work in is not theirs to move.
            if (in_array($accountId, $otherBranchBoxes, true)) {
                $errors["lines.{$i}.account_id"] = 'هذا الحساب مربوط بصندوق أو بنك لفرع آخر.';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
