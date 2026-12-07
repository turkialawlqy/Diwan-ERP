<?php

namespace App\Services\Accounting;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Supplier;
use App\Models\SupplierGroup;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which control account a party posts to: the account of the customer's (supplier's)
 * group when it has one, else the general "receivables" ("payables") account. Used by
 * PostingService for every line {role: receivables|payables, party_type: customer|supplier},
 * by the journal entry form (a party is only accepted on its own control account) and by
 * the reports that must add up all the control accounts of a sub-ledger.
 */
class PartyAccounts
{
    /** kind => [party model, group model, the party's group column, AccountMap role]. A new party type goes here. */
    public const KINDS = [
        'customer' => [Customer::class, CustomerGroup::class, 'customer_group_id', 'receivables'],
        'supplier' => [Supplier::class, SupplierGroup::class, 'supplier_group_id', 'payables'],
    ];

    public function __construct(protected AccountMap $map) {}

    /** The group account of the party, or null when it posts to the general account. */
    public function groupAccountFor(string $kind, int $partyId, int $companyId): ?int
    {
        [$party, $group, $column] = self::KINDS[$kind];
        $groupId = $party::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($partyId)->value($column);
        if (! $groupId) {
            return null;
        }
        $accountId = $group::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($groupId)->value('account_id');

        return $accountId ? (int) $accountId : null;
    }

    /** The control account the party posts to: its group's, else the general one (null when neither is set). */
    public function accountFor(string $kind, int $partyId, int $companyId): ?int
    {
        return $this->groupAccountFor($kind, $partyId, $companyId) ?: $this->map->find(self::KINDS[$kind][3], $companyId);
    }

    /** The control account of a group (its own, else the general one). */
    public function accountOfGroup(string $kind, ?int $groupId, int $companyId): ?int
    {
        $accountId = $groupId ? self::KINDS[$kind][1]::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($groupId)->value('account_id') : null;

        return $accountId ? (int) $accountId : $this->map->find(self::KINDS[$kind][3], $companyId);
    }

    /** The general account plus every group account (the whole sub-ledger). @return array<int, int> */
    public function accountIds(string $kind, ?int $companyId = null): array
    {
        [, $group, , $role] = self::KINDS[$kind];
        $ids = $companyId
            ? $group::withoutGlobalScopes()->where('company_id', $companyId)->whereNotNull('account_id')->pluck('account_id')->all()
            : $group::query()->whereNotNull('account_id')->pluck('account_id')->all();
        if ($general = $this->map->find($role, $companyId)) {
            $ids[] = $general;
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Only the parties that post to $accountId (the pickers of a journal line on that control account). */
    public function restrictToAccount(Builder $query, string $kind, int $accountId, int $companyId): Builder
    {
        [, $group, $column, $role] = self::KINDS[$kind];
        $own = $group::withoutGlobalScopes()->where('company_id', $companyId)->where('account_id', $accountId)->pluck('id')->all();
        $withAccount = $group::withoutGlobalScopes()->where('company_id', $companyId)->whereNotNull('account_id')->pluck('id')->all();
        $general = (int) $this->map->find($role, $companyId) === $accountId;

        return $query->where(fn ($q) => $q->whereIn($column, $own ?: [0])
            ->when($general, fn ($q) => $q->orWhereNull($column)->orWhereNotIn($column, $withAccount ?: [0])));
    }

    public function receivableFor(int $customerId, int $companyId): ?int
    {
        return $this->groupAccountFor('customer', $customerId, $companyId);
    }

    public function payableFor(int $supplierId, int $companyId): ?int
    {
        return $this->groupAccountFor('supplier', $supplierId, $companyId);
    }

    /** @return array<int, int> */
    public function receivableAccountIds(?int $companyId = null): array
    {
        return $this->accountIds('customer', $companyId);
    }

    /** @return array<int, int> */
    public function payableAccountIds(?int $companyId = null): array
    {
        return $this->accountIds('supplier', $companyId);
    }
}
