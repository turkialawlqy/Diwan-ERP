<?php

namespace App\Services\Accounting;

use App\Models\JournalEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Moving a customer or supplier to another group. When the new group posts to another control account, what the
 * party owes (is owed) is moved there by a reclassification entry per branch, dated today and naming the party on
 * both lines: the sub-ledger keeps equalling the general ledger, the party's balance does not change, and every
 * earlier movement stays where it was posted.
 */
class PartyGroupChange
{
    public function __construct(protected PartyAccounts $parties, protected PostingService $posting) {}

    /**
     * Save the party's new group and reclassify its balance when the control account changes.
     *
     * @return array<int, JournalEntry> the reclassification entries (none when the account stays the same)
     */
    public function move(string $kind, Model $party, ?int $groupId): array
    {
        [, , $column] = PartyAccounts::KINDS[$kind];
        $companyId = (int) $party->company_id;
        $groupId = $groupId ?: null;
        if ((int) $party->{$column} === (int) $groupId) {
            return [];
        }

        return DB::transaction(function () use ($kind, $party, $groupId, $column, $companyId) {
            $from = $this->parties->accountFor($kind, (int) $party->getKey(), $companyId);
            $to = $this->parties->accountOfGroup($kind, $groupId, $companyId);

            $party->forceFill([$column => $groupId])->save();
            if (! $from || ! $to || $from === $to) {
                return [];
            }

            $balances = DB::table('journal_entry_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('e.company_id', $companyId)->whereIn('e.status', [JournalEntry::STATUS_POSTED, JournalEntry::STATUS_REVERSED])
                ->where('l.account_id', $from)->where('l.party_type', $kind)->where('l.party_id', $party->getKey())
                ->groupBy('e.branch_id')->selectRaw('e.branch_id, SUM(l.debit - l.credit) as balance')->get();

            $entries = [];
            foreach ($balances as $row) {
                $balance = round((float) $row->balance, 2);
                if (abs($balance) < 0.005) {
                    continue;
                }
                $tag = ['party_type' => $kind, 'party_id' => (int) $party->getKey()];
                $description = ($kind === 'customer' ? 'إعادة تصنيف رصيد العميل ' : 'إعادة تصنيف رصيد المورد ').$party->name.' لتغيير مجموعته';
                $entries[] = $this->posting->post([
                    'company_id' => $companyId,
                    'date' => now(),
                    'entry_type' => 'system',
                    'description' => $description,
                    'source' => $party,
                    'cross_branch' => true,
                    'lines' => [
                        ['account_id' => $to, 'debit' => $balance, 'description' => $description] + $tag,
                        ['account_id' => $from, 'credit' => $balance, 'description' => $description] + $tag,
                    ],
                ] + ($row->branch_id ? ['branch_id' => (int) $row->branch_id] : ['no_branch' => true]));
            }

            return $entries;
        });
    }
}
