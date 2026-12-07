<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CompanySetting;
use App\Services\TenantManager;

/**
 * Resolves the accounts the system posts to automatically ("roles") from the
 * company's settings (acc_{role}_id). Mappings are provisioned with the default
 * chart and editable from the accounting settings screen.
 */
class AccountMap
{
    /** role => [label ar, account type it must belong to] */
    public const ROLES = [
        'default_cash' => ['الصندوق الافتراضي', 'asset'],
        'default_bank' => ['البنك الافتراضي', 'asset'],
        'petty_cash' => ['العهد النقدية', 'asset'],
        'receivables' => ['العملاء (الذمم المدينة)', 'asset'],
        'cheques_under_collection' => ['شيكات تحت التحصيل', 'asset'],
        'employee_advances' => ['سلف الموظفين', 'asset'],
        'retention_receivable' => ['محتجزات لدى العملاء', 'asset'],
        'supplier_advances' => ['دفعات مقدمة للموردين', 'asset'],
        'guarantee_margins' => ['تأمينات خطابات الضمان لدى البنوك', 'asset'],
        'inventory' => ['المخزون', 'asset'],
        'goods_in_transit' => ['بضاعة في الطريق', 'asset'],
        'wip' => ['إنتاج تحت التشغيل', 'asset'],
        'vat_input' => ['ضريبة المدخلات', 'asset'],
        'prepaid_expenses' => ['مصروفات مدفوعة مقدماً', 'asset'],
        'fixed_assets' => ['الأصول الثابتة (افتراضي)', 'asset'],
        'accumulated_depreciation' => ['مجمع الإهلاك', 'asset'],
        'payables' => ['الموردون (الذمم الدائنة)', 'liability'],
        'grni' => ['بضاعة مستلمة لم تفوتر', 'liability'],
        'vat_output' => ['ضريبة المخرجات', 'liability'],
        'salaries_payable' => ['رواتب مستحقة', 'liability'],
        'gosi_payable' => ['التأمينات المستحقة', 'liability'],
        'cheques_payable' => ['شيكات مؤجلة الدفع', 'liability'],
        'customer_advances' => ['دفعات مقدمة من العملاء', 'liability'],
        'retention_payable' => ['محتجزات مقاولي الباطن', 'liability'],
        'wht_payable' => ['ضريبة استقطاع مستحقة للهيئة', 'liability'],
        'contract_liability' => ['التزامات عقود (فوترة زائدة على الإنجاز)', 'liability'],
        'contract_asset' => ['أصول عقود (إيراد غير مفوتر)', 'asset'],
        'contract_loss_provision' => ['مخصص خسائر العقود المتوقعة', 'liability'],
        'accrued_expenses' => ['مصروفات مستحقة', 'liability'],
        'workers_fund' => ['صندوق جزاءات العمال', 'liability'],
        'vat_settlement' => ['ضريبة القيمة المضافة المستحقة للهيئة (التسوية)', 'liability'],
        'zakat_payable' => ['زكاة مستحقة', 'liability'],
        'end_of_service_provision' => ['مخصص نهاية الخدمة', 'liability'],
        'leave_provision' => ['مخصص الإجازات السنوية', 'liability'],
        'long_term_loans' => ['قروض طويلة الأجل', 'liability'],
        'capital' => ['رأس المال', 'equity'],
        'retained_earnings' => ['الأرباح المحتجزة', 'equity'],
        'partners_current' => ['جاري الشركاء', 'equity'],
        'opening_balance_equity' => ['أرصدة افتتاحية', 'equity'],
        'sales_revenue' => ['إيرادات المبيعات', 'revenue'],
        'service_revenue' => ['إيرادات الخدمات', 'revenue'],
        'contract_revenue' => ['إيرادات العقود', 'revenue'],
        'sales_returns' => ['مردودات المبيعات', 'revenue'],
        'sales_discounts' => ['خصم مسموح به', 'revenue'],
        'other_revenue' => ['إيرادات أخرى', 'revenue'],
        'asset_disposal_gain' => ['أرباح بيع أصول', 'revenue'],
        'rental_revenue' => ['إيرادات تأجير المعدات', 'revenue'],
        'cogs' => ['تكلفة البضاعة المباعة', 'expense'],
        'purchases_cogs' => ['المشتريات غير المخزنية', 'expense'],
        'inventory_adjustment' => ['تسويات المخزون', 'expense'],
        'project_costs' => ['تكاليف المشاريع', 'expense'],
        'subcontractor_costs' => ['تكاليف مقاولي الباطن', 'expense'],
        'contract_loss_expense' => ['خسائر العقود المتوقعة', 'expense'],
        'salaries_expense' => ['الرواتب والأجور', 'expense'],
        'gosi_expense' => ['مصروف التأمينات', 'expense'],
        'end_of_service_expense' => ['مصروف نهاية الخدمة', 'expense'],
        'leave_expense' => ['مصروف الإجازات السنوية', 'expense'],
        'rent_expense' => ['الإيجارات', 'expense'],
        'maintenance_expense' => ['مصروفات الصيانة', 'expense'],
        'general_expense' => ['مصروفات عمومية', 'expense'],
        'depreciation_expense' => ['مصروف الإهلاك', 'expense'],
        'impairment_loss' => ['خسائر هبوط قيمة الأصول', 'expense'],
        'marketing_expense' => ['مصروفات التسويق', 'expense'],
        'bank_charges' => ['عمولات بنكية', 'expense'],
        'asset_disposal_loss' => ['خسائر بيع أصول', 'expense'],
        'rounding' => ['فروقات التقريب', 'expense'],
        'cash_over_short' => ['عجز وزيادة الصندوق', 'expense'],
        'fx_difference' => ['أرباح وخسائر فروق العملة', 'expense'],
        'zakat_expense' => ['مصروف الزكاة', 'expense'],
        'equipment_recovery' => ['تكاليف معدات محمّلة على المشاريع', 'expense'],
        'applied_labour' => ['أجور تصنيع محمّلة', 'expense'],
        'applied_overhead' => ['مصروفات تصنيع غير مباشرة محمّلة', 'expense'],
        'production_variance' => ['فروقات التصنيع', 'expense'],
        'scrap_loss' => ['هالك التصنيع غير الطبيعي', 'expense'],
    ];

    /** Roles a document without a box pays from or collects into (DocumentPoster::cashAccount), and the custody cash. */
    public const CASH_ROLES = ['default_cash', 'default_bank', 'petty_cash'];

    /**
     * Roles whose account may require a cost center: each posting the system makes to them by itself carries the cost
     * center of the record it comes from, or it makes none. Every other role gets lines without one from some document
     * (receivables, VAT and stock on every invoice; the cash roles on vouchers without a box; sales revenue on debit
     * notes and POS sales; the cost of sales on returns; provisions, rounding, closing...), and a cost center required
     * on its account would refuse each of them (PostingService). A new role stays out unless all its postings carry one.
     */
    public const COST_CENTER_ROLES = [
        // The project's (every project gets its own).
        'contract_revenue', 'contract_asset', 'contract_liability', 'customer_advances', 'retention_receivable',
        'supplier_advances', 'retention_payable', 'subcontractor_costs', 'project_costs', 'contract_loss_expense', 'contract_loss_provision',
        // The equipment's.
        'rent_expense', 'maintenance_expense', 'equipment_recovery',
        // The employee's (a payroll's lines by cost center, a settlement).
        'salaries_expense', 'gosi_expense',
        // The expense voucher's, chosen on its form.
        'general_expense',
        // Posted to by people only.
        'service_revenue', 'sales_discounts', 'marketing_expense', 'prepaid_expenses', 'long_term_loans', 'partners_current', 'capital',
    ];

    protected const TYPE_LABELS = ['asset' => 'أصول', 'liability' => 'خصوم', 'equity' => 'حقوق ملكية', 'revenue' => 'إيرادات', 'expense' => 'مصروفات'];

    protected array $cache = [];

    public function __construct(protected TenantManager $tenantManager) {}

    /**
     * Why $account cannot serve $role, or null: it must be a posting (non-parent) account of the role's type,
     * and a new choice must be active and pass boxProblem().
     */
    public function problem(string $role, ?Account $account, ?int $companyId = null): ?string
    {
        if (! $account) {
            return null;
        }
        if ($account->is_parent) {
            return 'يجب اختيار حساب فرعي.';
        }
        $type = self::ROLES[$role][1] ?? null;
        if ($type && $account->type !== $type) {
            return 'حساب «'.self::ROLES[$role][0].'» يجب أن يكون من نوع '.self::TYPE_LABELS[$type].'.';
        }
        // The account already mapped is left alone (existing data), like boxProblem().
        $current = (int) $account->id === (int) $this->find($role, $companyId);
        // Every posting the role gets would be refused («موقوف»).
        if (! $account->is_active && ! $current) {
            return 'هذا الحساب موقوف؛ اختر حسابًا نشطًا.';
        }
        // The system posts to the role without a cost center (all but COST_CENTER_ROLES): each such posting would be
        // refused, as vouchers without a box, transfers and POS on a cash role, every credit invoice on the receivables.
        if ($account->requires_cost_center && ! $current && ! in_array($role, self::COST_CENTER_ROLES, true)) {
            return in_array($role, self::CASH_ROLES, true)
                ? 'الصندوق والبنك الافتراضيان والعهد النقدية يرحّل عليها النظام بلا مركز تكلفة؛ اختر حسابًا لا يتطلب مركز تكلفة.'
                : 'يرحّل النظام على حساب «'.(self::ROLES[$role][0] ?? $role).'» بلا مركز تكلفة؛ اختر حسابًا لا يتطلب مركز تكلفة.';
        }

        return $this->boxProblem($role, (int) $account->id, $companyId);
    }

    /**
     * Every branch posts to a role account, so a new choice is never the ledger of a box that has a branch: that box
     * would take every branch's postings (box-less cash, VAT, receivables...). A cash role may take the ledger of a
     * box shared by all branches; any other role no box's ledger at all. The account already mapped is left alone
     * (existing data: see BankAccount::ledgerBranches).
     */
    public function boxProblem(string $role, int $accountId, ?int $companyId = null): ?string
    {
        if ($accountId === (int) $this->find($role, $companyId)) {
            return null;
        }
        $cash = in_array($role, self::CASH_ROLES, true);
        if (! BankAccount::boxLedgers([$accountId], $cash, $companyId)) {
            return null;
        }
        $label = self::ROLES[$role][0] ?? $role;

        return $cash
            ? "كل الفروع ترحّل على حساب «{$label}»: لا يكون حساب صندوق أو بنك لفرع واحد."
            : "حساب «{$label}» لا يكون حساب صندوق أو بنك.";
    }

    /**
     * Account id for a role; throws a user-facing error when not configured.
     */
    public function id(string $role, ?int $companyId = null): int
    {
        $id = $this->find($role, $companyId);

        if (! $id) {
            $label = self::ROLES[$role][0] ?? $role;
            throw new AccountingException("لم يتم ربط حساب «{$label}» في إعدادات المحاسبة. يرجى ضبطه من شاشة ربط الحسابات.");
        }

        return $id;
    }

    public function find(string $role, ?int $companyId = null): ?int
    {
        $companyId ??= $this->tenantManager->getTenantId();
        $key = "{$companyId}:{$role}";

        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $value = CompanySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('key', "acc_{$role}_id")
            ->value('value');

        $id = $value ? Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_parent', false)
            ->whereKey((int) $value)
            ->value('id') : null;

        return $this->cache[$key] = $id ? (int) $id : null;
    }

    public function set(string $role, ?int $accountId, int $companyId): void
    {
        CompanySetting::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $companyId, 'key' => "acc_{$role}_id"],
            ['group' => 'accounting', 'value' => (string) ($accountId ?? ''), 'type' => 'integer'],
        );

        unset($this->cache["{$companyId}:{$role}"]);
    }

    /**
     * role => account id (or null) for the mapping screen.
     */
    public function all(?int $companyId = null): array
    {
        $companyId ??= $this->tenantManager->getTenantId();
        $this->preload($companyId);

        return collect(array_keys(self::ROLES))
            ->mapWithKeys(fn ($role) => [$role => $this->find($role, $companyId)])
            ->all();
    }

    /** Reads every role not yet known in two queries, the same answers find() would give one by one. */
    protected function preload(int $companyId): void
    {
        $missing = array_filter(array_keys(self::ROLES), fn ($role) => ! array_key_exists("{$companyId}:{$role}", $this->cache));
        if (! $missing) {
            return;
        }

        $values = CompanySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('key', array_map(fn ($role) => "acc_{$role}_id", $missing))
            ->pluck('value', 'key');

        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_parent', false)
            ->whereIn('id', $values->filter()->map(fn ($value) => (int) $value)->values()->all())
            ->pluck('id')
            ->flip();

        foreach ($missing as $role) {
            $id = (int) ($values["acc_{$role}_id"] ?? 0);
            $this->cache["{$companyId}:{$role}"] = $id && isset($accounts[$id]) ? $id : null;
        }
    }

    public function flush(): void
    {
        $this->cache = [];
    }
}
