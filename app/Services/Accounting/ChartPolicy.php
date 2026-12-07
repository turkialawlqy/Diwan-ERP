<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CompanySetting;
use App\Services\TenantManager;
use Illuminate\Support\Facades\DB;

/**
 * Level rules of the chart of accounts, two company settings, both off until the company turns them on:
 *  - strict leaves: a posting account never gets sub-accounts by itself; it must first be made a group account on
 *    purpose (which the chart screen refuses once it holds postings);
 *  - minimum posting level: posting accounts live at this depth or deeper (level 1 = the top accounts). A shallower
 *    account takes no new posting, whoever posts: a manual entry, a document, an import.
 * Group accounts take no posting whatever the settings (PostingService::lineProblem). Nothing already posted is
 * touched: what breaks the rules is listed by conflicts(), to be fixed by hand.
 */
class ChartPolicy
{
    /** Entries the system makes to undo or close what is already in the books: they follow the lines they mirror. */
    public const EXEMPT_ENTRY_TYPES = ['closing', 'reversal'];

    public function __construct(protected TenantManager $tenants) {}

    protected function setting(string $key, ?int $companyId): ?string
    {
        return CompanySetting::withoutGlobalScopes()->where('company_id', $companyId ?? $this->tenants->getTenantId())->where('key', $key)->value('value');
    }

    public function strictLeaves(?int $companyId = null): bool
    {
        return $this->setting('chart_strict_leaves', $companyId) === '1';
    }

    public function minPostingLevel(?int $companyId = null): ?int
    {
        $value = (int) $this->setting('chart_min_posting_level', $companyId);

        return $value > 1 ? $value : null;
    }

    /** @return array{strict_leaves: bool, min_posting_level: ?int} */
    public function settings(?int $companyId = null): array
    {
        return ['strict_leaves' => $this->strictLeaves($companyId), 'min_posting_level' => $this->minPostingLevel($companyId)];
    }

    public function set(bool $strictLeaves, ?int $minPostingLevel, int $companyId): void
    {
        foreach (['chart_strict_leaves' => $strictLeaves ? '1' : '0', 'chart_min_posting_level' => (string) ($minPostingLevel && $minPostingLevel > 1 ? $minPostingLevel : '')] as $key => $value) {
            CompanySetting::updateOrCreate(['company_id' => $companyId, 'key' => $key], ['group' => 'accounting', 'value' => $value, 'type' => 'string']);
        }
    }

    /** account id => level (1 = no parent). */
    public function levels(int $companyId): array
    {
        $parents = DB::table('accounts')->where('company_id', $companyId)->pluck('parent_id', 'id')->all();
        $levels = [];
        foreach ($parents as $id => $parentId) {
            $level = 1;
            for ($seen = [$id => true]; $parentId && array_key_exists($parentId, $parents) && ! isset($seen[$parentId]); $parentId = $parents[$parentId]) {
                $seen[$parentId] = true;
                $level++;
            }
            $levels[(int) $id] = $level;
        }

        return $levels;
    }

    /** The level an account under $parentId would have. */
    public function levelUnder(?int $parentId, int $companyId): int
    {
        return $parentId ? ($this->levels($companyId)[$parentId] ?? 0) + 1 : 1;
    }

    /** Why a posting account may not sit at $level, or null. */
    public function levelProblem(int $level, ?int $companyId = null): ?string
    {
        $min = $this->minPostingLevel($companyId);

        return $min && $level < $min ? "الحسابات الفرعية (القابلة للترحيل) تبدأ من المستوى {$min} حسب ضوابط دليل الحسابات، وهذا الحساب في المستوى {$level}. اجعله حساباً رئيسياً أو ضعه تحت حساب أعمق." : null;
    }

    /** Why $parent may not receive a sub-account, or null. */
    public function childProblem(Account $parent, ?int $companyId = null): ?string
    {
        return ! $parent->is_parent && $this->strictLeaves($companyId ?? $parent->company_id)
            ? "الحساب «{$parent->code} - {$parent->name_ar}» حساب فرعي نهائي، وضوابط دليل الحسابات تمنع إنشاء حسابات تحته. حوّله إلى حساب رئيسي أولاً إن لم تكن عليه حركات."
            : null;
    }

    /**
     * Posting accounts among $accountIds that sit above the minimum level: [id => level]. Empty when the rule is off.
     *
     * @param  array<int, int>  $accountIds
     */
    public function shallow(array $accountIds, int $companyId, ?int $min = null): array
    {
        $min ??= $this->minPostingLevel($companyId);
        if (! $min || ! $accountIds) {
            return [];
        }
        $levels = $this->levels($companyId);

        return array_filter(array_intersect_key($levels, array_flip(array_map('intval', $accountIds))), fn ($level) => $level < $min);
    }

    /**
     * Accounts the system posts to by itself (mapped roles, box ledgers, group and settings accounts) that a minimum
     * level of $min would lock: saving the setting is refused while there are any, or documents would stop posting.
     *
     * @return array<int, string> "code - name"
     */
    public function systemAccountsAbove(int $min, int $companyId): array
    {
        $ids = collect(app(AccountMap::class)->all($companyId))->filter()->values()
            ->merge(BankAccount::withoutGlobalScopes()->where('company_id', $companyId)->whereNotNull('account_id')->pluck('account_id'))
            ->merge(DB::table('customer_groups')->where('company_id', $companyId)->whereNotNull('account_id')->pluck('account_id'))
            ->merge(DB::table('supplier_groups')->where('company_id', $companyId)->whereNotNull('account_id')->pluck('account_id'))
            ->map(fn ($id) => (int) $id)->unique()->all();
        $shallow = $this->shallow($ids, $companyId, $min);

        return Account::withoutGlobalScopes()->whereIn('id', array_keys($shallow))->orderBy('code')->get(['code', 'name_ar'])->map(fn ($a) => "{$a->code} - {$a->name_ar}")->all();
    }

    /**
     * What in the chart breaks the level rules today, never changed by the system.
     *
     * @return array<int, array{code: string, name: string, level: int, problem: string, lines: int}>
     */
    public function conflicts(?int $companyId = null): array
    {
        $companyId ??= $this->tenants->getTenantId();
        $levels = $this->levels($companyId);
        $min = $this->minPostingLevel($companyId);
        $accounts = Account::withoutGlobalScopes()->where('company_id', $companyId)->orderBy('code')->get(['id', 'code', 'name_ar', 'is_parent', 'parent_id']);
        $lines = DB::table('journal_entry_lines')->where('company_id', $companyId)->groupBy('account_id')->selectRaw('account_id, COUNT(*) as n')->pluck('n', 'account_id');
        $hasChildren = $accounts->pluck('parent_id')->filter()->flip();

        $rows = [];
        foreach ($accounts as $account) {
            $count = (int) ($lines[$account->id] ?? 0);
            $level = $levels[$account->id] ?? 1;
            $problems = [];
            if ($account->is_parent && $count) {
                $problems[] = 'حساب رئيسي عليه حركات مباشرة';
            }
            if (! $account->is_parent && $hasChildren->has($account->id)) {
                $problems[] = 'حساب فرعي له حسابات تحته';
            }
            if (! $account->is_parent && $min && $level < $min) {
                $problems[] = "حساب فرعي في المستوى {$level} والحد الأدنى {$min}".($count ? '' : ' (بلا حركات)');
            }
            foreach ($problems as $problem) {
                $rows[] = ['code' => $account->code, 'name' => $account->name_ar, 'level' => $level, 'problem' => $problem, 'lines' => $count];
            }
        }

        return $rows;
    }
}
