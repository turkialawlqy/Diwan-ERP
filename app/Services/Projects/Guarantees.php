<?php

namespace App\Services\Projects;

use App\Models\GuaranteeEvent;
use App\Models\LetterOfGuarantee;
use App\Models\Project;
use App\Services\Accounting\DocumentPoster;
use App\Services\Accounting\PostingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The life of a letter of guarantee in the books. A letter recorded with the bank it was issued from is posted:
 *
 *   issue      Dr cash margin held by the bank (guarantee_margins) + Dr bank commission   Cr the bank
 *   extension  a new expiry date, and the commission of the extension                    Dr commission  Cr the bank
 *   release    the letter came back: the margin returns                                  Dr the bank    Cr guarantee_margins
 *   liquidation the beneficiary called it: the bank pays the amount out of the margin and the account
 *              Dr project costs (or general expenses)   Cr guarantee_margins   Cr the bank
 *
 * A letter recorded without a bank account stays a register entry, as before. Commission of a project's letter is a
 * cost of that project.
 */
class Guarantees
{
    public function __construct(protected PostingService $posting, protected DocumentPoster $poster) {}

    public function issue(array $data): LetterOfGuarantee
    {
        return DB::transaction(function () use ($data) {
            $commission = round((float) ($data['commission'] ?? 0), 2);
            $margin = round((float) ($data['cash_margin'] ?? 0), 2);
            $bank = $data['bank_account_id'] ?? null;
            if ($commission > 0 && ! $bank) {
                throw ValidationException::withMessages(['bank_account_id' => 'اختر الحساب البنكي الذي خُصمت منه العمولة.']);
            }
            $letter = LetterOfGuarantee::create(collect($data)->except(['commission'])->all() + ['status' => 'active']);
            $entry = null;
            if ($bank && ($margin > 0 || $commission > 0)) {
                $entry = $this->post($letter, $data['issue_date'], "إصدار خطاب ضمان {$letter->number} - {$letter->bank_name}", array_filter([
                    $margin > 0 ? ['role' => 'guarantee_margins', 'debit' => $margin] : null,
                    $commission > 0 ? $this->commissionLine($letter, $commission) : null,
                    ['account_id' => $this->poster->cashAccount((int) $bank, 'bank_transfer'), 'credit' => round($margin + $commission, 2)],
                ]));
                $letter->update(['margin_held' => $margin, 'commission_total' => $commission]);
            }
            $this->event($letter, 'issue', $data['issue_date'], $margin, $commission, $entry?->id);

            return $letter;
        });
    }

    /** Details of the register may be corrected; what was posted (bank, margin) is not changed here. */
    public function update(LetterOfGuarantee $letter, array $data, ?string $status): void
    {
        DB::transaction(function () use ($letter, $data, $status) {
            $letter = LetterOfGuarantee::whereKey($letter->id)->lockForUpdate()->firstOrFail();
            $posted = $this->posted($letter);
            unset($data['commission']);
            if ($posted) {
                if (round((float) ($data['cash_margin'] ?? 0), 2) !== round((float) $letter->cash_margin, 2) || (int) ($data['bank_account_id'] ?? 0) !== (int) $letter->bank_account_id) {
                    throw ValidationException::withMessages(['cash_margin' => 'الهامش النقدي والحساب البنكي مقيَّدان في الدفاتر ولا يُعدَّلان من هنا.']);
                }
                if ($status && $status !== $letter->status) {
                    throw ValidationException::withMessages(['status' => 'هذا الخطاب مقيَّد في الدفاتر: استخدم «إفراج» أو «تسييل» لتغيير حالته.']);
                }
            }
            if ($data['expiry_date'] !== $letter->expiry_date->toDateString() && $letter->events()->where('kind', 'extension')->exists()) {
                throw ValidationException::withMessages(['expiry_date' => 'تاريخ الانتهاء يُغيَّر بتمديد جديد بعد أن مُدِّد الخطاب.']);
            }
            $letter->update($data + ($status ? ['status' => $status] : []));
        });
    }

    public function extend(LetterOfGuarantee $letter, array $data): void
    {
        DB::transaction(function () use ($letter, $data) {
            $letter = LetterOfGuarantee::whereKey($letter->id)->lockForUpdate()->firstOrFail();
            if (! in_array($letter->status, ['active', 'expired'], true)) {
                throw ValidationException::withMessages(['expiry_date' => 'لا يُمدَّد خطاب أُفرج عنه أو سُيِّل.']);
            }
            if ($data['expiry_date'] <= $letter->expiry_date->toDateString()) {
                throw ValidationException::withMessages(['expiry_date' => 'تاريخ الانتهاء الجديد يجب أن يكون بعد '.$letter->expiry_date->toDateString().'.']);
            }
            $commission = round((float) ($data['commission'] ?? 0), 2);
            $bank = $data['bank_account_id'] ?? $letter->bank_account_id;
            $entry = null;
            if ($commission > 0) {
                if (! $bank) {
                    throw ValidationException::withMessages(['bank_account_id' => 'اختر الحساب البنكي الذي خُصمت منه العمولة.']);
                }
                $entry = $this->post($letter, $data['date'], "عمولة تمديد خطاب ضمان {$letter->number} إلى {$data['expiry_date']}", [
                    $this->commissionLine($letter, $commission),
                    ['account_id' => $this->poster->cashAccount((int) $bank, 'bank_transfer'), 'credit' => $commission],
                ]);
            }
            $letter->update([
                'original_expiry_date' => $letter->original_expiry_date ?: $letter->expiry_date, 'expiry_date' => $data['expiry_date'], 'status' => 'active',
                'commission_total' => round((float) $letter->commission_total + $commission, 2), 'bank_account_id' => $letter->bank_account_id ?: ($commission > 0 ? $bank : null),
            ]);
            $this->event($letter, 'extension', $data['date'], 0, $commission, $entry?->id, $data['expiry_date'], $data['notes'] ?? null);
        });
    }

    public function release(LetterOfGuarantee $letter, string $date, ?string $notes = null): void
    {
        DB::transaction(function () use ($letter, $date, $notes) {
            $letter = LetterOfGuarantee::whereKey($letter->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($letter);
            $margin = round((float) $letter->margin_held, 2);
            $entry = $margin > 0 ? $this->post($letter, $date, "الإفراج عن خطاب ضمان {$letter->number} واسترداد هامشه", [
                ['account_id' => $this->poster->cashAccount((int) $letter->bank_account_id, 'bank_transfer'), 'debit' => $margin],
                ['role' => 'guarantee_margins', 'credit' => $margin],
            ]) : null;
            $letter->update(['status' => 'released', 'margin_held' => 0, 'closed_on' => $date]);
            $this->event($letter, 'release', $date, $margin, 0, $entry?->id, null, $notes);
        });
    }

    public function liquidate(LetterOfGuarantee $letter, string $date, ?float $amount = null, ?string $notes = null): void
    {
        DB::transaction(function () use ($letter, $date, $amount, $notes) {
            $letter = LetterOfGuarantee::with('project')->whereKey($letter->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($letter);
            $amount = round($amount ?? (float) $letter->amount, 2);
            if ($amount <= 0 || $amount > (float) $letter->amount + 0.004) {
                throw ValidationException::withMessages(['amount' => 'المبلغ المسيَّل بين صفر وقيمة الخطاب '.number_format((float) $letter->amount, 2).'.']);
            }
            $entry = null;
            if ($letter->bank_account_id) {
                $margin = round((float) $letter->margin_held, 2);
                $bank = $this->poster->cashAccount((int) $letter->bank_account_id, 'bank_transfer');
                $fromBank = round($amount - $margin, 2);   // negative: the margin was more than what was called, the rest returns
                $entry = $this->post($letter, $date, "تسييل خطاب ضمان {$letter->number} لصالح {$letter->beneficiary}", array_filter([
                    ['role' => $letter->project ? 'project_costs' : 'general_expense', 'debit' => $amount, 'description' => "خطاب ضمان مسيَّل {$letter->number}"] + $this->dimensions($letter),
                    $margin > 0 ? ['role' => 'guarantee_margins', 'credit' => $margin] : null,
                    $fromBank > 0 ? ['account_id' => $bank, 'credit' => $fromBank] : null,
                    $fromBank < 0 ? ['account_id' => $bank, 'debit' => -$fromBank] : null,
                ]));
            }
            $letter->update(['status' => 'liquidated', 'margin_held' => 0, 'closed_on' => $date]);
            $this->event($letter, 'liquidation', $date, $amount, 0, $entry?->id, null, $notes);
        });
    }

    /** Whether the letter has entries in the ledger. */
    public function posted(LetterOfGuarantee $letter): bool
    {
        return $letter->events()->whereNotNull('journal_entry_id')->exists();
    }

    protected function assertOpen(LetterOfGuarantee $letter): void
    {
        if (! in_array($letter->status, ['active', 'expired'], true)) {
            throw ValidationException::withMessages(['status' => 'هذا الخطاب أُفرج عنه أو سُيِّل من قبل.']);
        }
    }

    /** Commission is a bank charge, and a cost of the project the letter was issued for. */
    protected function commissionLine(LetterOfGuarantee $letter, float $amount): array
    {
        return ['role' => 'bank_charges', 'debit' => $amount, 'description' => "عمولة خطاب ضمان {$letter->number}"] + $this->dimensions($letter);
    }

    protected function dimensions(LetterOfGuarantee $letter): array
    {
        $project = $letter->project_id ? Project::find($letter->project_id) : null;

        return $project ? ['cost_center_id' => $project->cost_center_id, 'project_id' => $project->id] : [];
    }

    protected function post(LetterOfGuarantee $letter, string $date, string $description, array $lines)
    {
        $branch = $letter->project_id ? Project::whereKey($letter->project_id)->value('branch_id') : null;

        return $this->posting->post(['date' => $date, 'reference' => $letter->number, 'description' => $description, 'source' => $letter, 'lines' => array_values($lines)] + ($branch ? ['branch_id' => $branch] : []));
    }

    protected function event(LetterOfGuarantee $letter, string $kind, string $date, float $amount, float $commission, ?int $entryId, ?string $expiry = null, ?string $notes = null): void
    {
        GuaranteeEvent::create(['letter_of_guarantee_id' => $letter->id, 'kind' => $kind, 'date' => $date, 'amount' => $amount, 'commission' => $commission,
            'expiry_date' => $expiry, 'journal_entry_id' => $entryId, 'notes' => $notes, 'created_by' => auth()->id()]);
    }
}
