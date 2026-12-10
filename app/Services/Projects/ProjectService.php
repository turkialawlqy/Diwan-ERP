<?php

namespace App\Services\Projects;

use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProgressBilling;
use App\Models\ProgressBillingDeduction;
use App\Models\ProgressBillingItem;
use App\Models\Project;
use App\Models\ProjectAdvance;
use App\Models\ProjectBoqItem;
use App\Models\ProjectCost;
use App\Models\ProjectFinanceEvent;
use App\Models\ProjectVariation;
use App\Models\PurchaseInvoice;
use App\Models\Subcontract;
use App\Models\SubcontractAddendum;
use App\Models\SubcontractCertificate;
use App\Models\Supplier;
use App\Services\Accounting\DocumentPoster;
use App\Services\Accounting\ExchangeRates;
use App\Services\Accounting\PostingService;
use App\Services\ActiveBranch;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\DocumentStock;
use App\Services\Inventory\StockService;
use App\Services\Sales\InvoiceService;
use App\Services\Tax\TaxProfile;
use App\Services\Workflow\ApprovalGate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Contracting: contracts with BOQ, variations, client advances and progress
 * billings (advance recovery + retention, issued as ZATCA tax invoices),
 * subcontracts and certificates, and project costs posted to the project's
 * cost centre.
 *
 * Journal templates
 *   Advance received      Dr Cash                     Cr Customer advances, VAT output
 *   Progress billing      Dr Receivables (net due), Customer advances (recovery), Retention receivable
 *                         Cr Contract revenue (work value), VAT output
 *   Retention release     Dr Receivables              Cr Retention receivable
 *   Subcontract advance   Dr Supplier advances        Cr Cash
 *   Subcontract cert.     Dr Subcontractor costs, VAT input
 *                         Cr Payables (net), Supplier advances (recovery), Retention payable
 *   Material issue        Dr Project costs            Cr Inventory      (return: reversed)
 *   Labour / equipment    Dr Project costs (+VAT in)  Cr Cash / Payables / Accrued expenses
 */
class ProjectService
{
    public const TOLERANCE = 0.00005;

    /** Rounding room when the cumulative work is held to the contract value (omission variations). */
    public const CEILING_TOLERANCE = 1.0;

    public function __construct(
        protected DocumentNumberService $numbers,
        protected PostingService $posting,
        protected DocumentPoster $poster,
        protected InvoiceService $invoices,
        protected DocumentStock $documentStock,
        protected StockService $stock,
    ) {}

    // ----- Contract & BOQ -----

    /** Rate of the contract currency on a day (1 for a contract in the base currency); a rate given by the user wins. */
    public function contractRate(Project $project, $date, $given = null): float
    {
        return $project->currency_code ? app(ExchangeRates::class)->resolve($project->currency_code, $given, $date)[1] : 1.0;
    }

    /** The rate the advances still held were received at (weighted): what they are recovered at. */
    protected function advanceRate(Project $project, float $fallback): float
    {
        if (! $project->currency_code) {
            return 1.0;
        }
        $row = ProjectAdvance::where('project_id', $project->id)->where('status', 'posted')->selectRaw('COALESCE(SUM(amount), 0) as a, COALESCE(SUM(amount * exchange_rate), 0) as b')->first();

        return (float) $row->a > 0 ? (float) $row->b / (float) $row->a : $fallback;
    }

    public function create(array $data, array $boq = []): Project
    {
        return DB::transaction(function () use ($data, $boq) {
            [$currency, $rate] = app(ExchangeRates::class)->resolve($data['currency_code'] ?? null, $data['exchange_rate'] ?? null, $data['start_date'] ?? now());
            $internal = ($data['kind'] ?? 'contract') === 'internal';
            $code = $this->numbers->next('project');
            $root = CostCenter::firstOrCreate(['code' => 'PRJ'], ['name_ar' => 'المشاريع', 'name_en' => 'Projects', 'is_active' => true]);
            $costCenter = CostCenter::create(['parent_id' => $root->id, 'code' => $code, 'name_ar' => $data['name'], 'is_active' => true]);

            $project = Project::create([
                'branch_id' => $data['branch_id'] ?? app(ActiveBranch::class)->forWrite(),
                'kind' => $internal ? 'internal' : 'contract',
                'customer_id' => $internal ? null : $data['customer_id'],
                'jv_partner' => $internal ? null : ($data['jv_partner'] ?? null),
                'jv_share_percent' => $internal ? 100 : ($data['jv_share_percent'] ?? 100),
                'cost_center_id' => $costCenter->id,
                'manager_id' => $data['manager_id'] ?? null,
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'code' => $code,
                'name' => $data['name'],
                'contract_number' => $data['contract_number'] ?? null,
                'status' => $data['status'] ?? 'active',
                'start_date' => $data['start_date'] ?? null,
                'end_date' => $data['end_date'] ?? null,
                'contract_value' => 0,
                'advance_percent' => $internal ? 0 : ($data['advance_percent'] ?? 0),
                'retention_percent' => $internal ? 0 : ($data['retention_percent'] ?? 0),
                'revenue_method' => $data['revenue_method'] ?? 'output',
                'overrun_percent' => $data['overrun_percent'] ?? 0,
                'retention_first_percent' => $data['retention_first_percent'] ?? null,
                'retention_period_days' => $data['retention_period_days'] ?? null,
                'collection_days' => $data['collection_days'] ?? null,
                'currency_code' => $currency,
                'exchange_rate' => $rate,
                'location' => $data['location'] ?? null,
                'description' => $data['description'] ?? null,
            ]);

            $this->syncBoq($project, $boq);
            if (! $internal && ! $boq && ! empty($data['contract_value'])) {
                $project->update(['contract_value' => round((float) $data['contract_value'], 2)]);
            }

            return $project;
        });
    }

    /**
     * Replace the BOQ (allowed until the first billing). Items:
     * code, description, unit?, quantity, unit_price, unit_cost?, is_group?, parent_code?
     */
    public function syncBoq(Project $project, array $items): void
    {
        if (ProgressBilling::where('project_id', $project->id)->exists()) {
            throw ValidationException::withMessages(['boq' => 'لا يمكن تعديل جدول الكميات بعد إصدار مستخلصات. استخدم أوامر التغيير.']);
        }

        DB::transaction(function () use ($project, $items) {
            ProjectBoqItem::where('project_id', $project->id)->whereNull('variation_id')->delete();
            // A BOQ runs to thousands of lines: they go in 500 at a time, then each group takes its children in one statement.
            $now = now();
            $rows = [];
            foreach (array_values($items) as $i => $item) {
                $rows[] = [
                    'company_id' => $project->company_id,
                    'project_id' => $project->id,
                    'code' => $item['code'],
                    'description' => $item['description'],
                    'unit' => $item['unit'] ?? null,
                    'quantity' => ! empty($item['is_group']) ? 0 : (float) ($item['quantity'] ?? 0),
                    'unit_price' => ! empty($item['is_group']) ? 0 : (float) ($item['unit_price'] ?? 0),
                    'unit_cost' => (float) ($item['unit_cost'] ?? 0),
                    'is_group' => ! empty($item['is_group']),
                    'sort' => $i,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                ProjectBoqItem::insert($chunk);
            }

            $ids = ProjectBoqItem::where('project_id', $project->id)->whereNull('variation_id')->pluck('id', 'code');
            $children = [];
            $seen = [];
            foreach (array_values($items) as $item) {
                // A line hangs on a group listed before it, as the sheet reads top to bottom.
                if (isset($item['parent_code'], $seen[$item['parent_code']], $ids[$item['code']])) {
                    $children[$seen[$item['parent_code']]][] = $ids[$item['code']];
                }
                $seen[$item['code']] = $ids[$item['code']] ?? null;
            }
            foreach ($children as $parentId => $childIds) {
                foreach (array_chunk($childIds, 500) as $chunk) {
                    ProjectBoqItem::whereIn('id', $chunk)->update(['parent_id' => $parentId]);
                }
            }
            $this->refreshContractValue($project);
        });
    }

    public function refreshContractValue(Project $project): void
    {
        // An internal project has no contract: its BOQ is a plan of work and cost only.
        if ($project->isInternal()) {
            return;
        }
        $value = ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)
            ->get(['quantity', 'unit_price'])->sum(fn ($i) => round((float) $i->quantity * (float) $i->unit_price, 2));

        // Without a priced BOQ the contract value is the figure typed on the project; with one it follows it, down to zero.
        if ($value > 0 || ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)->exists()) {
            $project->update(['contract_value' => round($value, 2)]);
        }
    }

    public function addVariation(Project $project, array $data): ProjectVariation
    {
        $this->assertNotClosed($project);
        $this->assertHasClient($project);

        return DB::transaction(function () use ($project, $data) {
            $variation = ProjectVariation::create([
                'project_id' => $project->id,
                'number' => $this->numbers->nextWithin('project_variation', $project->code, $project->id),
                'date' => $data['date'],
                'description' => $data['description'],
                'amount' => round((float) ($data['amount'] ?? 0), 2),
                'cost_impact' => round((float) ($data['cost_impact'] ?? 0), 2),
                'time_impact_days' => (int) ($data['time_impact_days'] ?? 0),
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            // With lines, the order is what they add up to: more or less of the contract's own lines, and new lines.
            $lines = $data['items'] ?? [];
            if ($lines) {
                $boq = ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)->whereIn('id', array_filter(array_column($lines, 'boq_item_id')))->get()->keyBy('id');
                $amount = $cost = 0.0;
                foreach ($lines as $line) {
                    $quantity = round((float) $line['quantity'], 4);
                    if ($quantity == 0.0) {
                        continue;
                    }
                    if (! empty($line['boq_item_id'])) {
                        $item = $boq->get((int) $line['boq_item_id']) ?? throw ValidationException::withMessages(['items' => 'أحد البنود لا يخص المشروع.']);
                        $row = ['boq_item_id' => $item->id, 'description' => $item->description, 'unit' => $item->unit, 'unit_price' => (float) $item->unit_price, 'unit_cost' => (float) $item->unit_cost];
                    } else {
                        if ($quantity < 0 || trim((string) ($line['description'] ?? '')) === '') {
                            throw ValidationException::withMessages(['items' => 'البند الجديد يحتاج وصفًا وكمية موجبة؛ الحذف يكون بكمية سالبة على بند قائم في العقد.']);
                        }
                        $row = ['boq_item_id' => null, 'description' => $line['description'], 'unit' => $line['unit'] ?? null, 'unit_price' => round((float) ($line['unit_price'] ?? 0), 4), 'unit_cost' => round((float) ($line['unit_cost'] ?? 0), 4)];
                    }
                    $variation->items()->create($row + ['quantity' => $quantity]);
                    $amount += round($quantity * $row['unit_price'], 2);
                    $cost += round($quantity * $row['unit_cost'], 2);
                }
                if (! $variation->items()->exists()) {
                    throw ValidationException::withMessages(['items' => 'أدخل كمية لبند واحد على الأقل.']);
                }
                $variation->update(['amount' => round($amount, 2), 'cost_impact' => round($cost, 2)]);
            }

            return $variation;
        });
    }

    /**
     * An approved variation becomes a billable BOQ line and changes the
     * contract value (and the end date by its time impact).
     */
    public function approveVariation(ProjectVariation $variation): void
    {
        if ($variation->fresh()?->status !== 'draft') {
            throw ValidationException::withMessages(['variation' => 'أمر التغيير ليس مسودة.']);
        }
        $this->assertNotOwnDocument($variation->created_by, 'أمر تغيير');
        $used = app(ApprovalGate::class)->check('project_variation', ApprovalGate::keyOf($variation), abs((float) $variation->amount), 'أمر تغيير '.$variation->number);

        try {
            $this->applyVariation($variation);
        } catch (\Throwable $e) {
            $used?->update(['status' => 'approved']);
            throw $e;
        }
    }

    /** Whoever raised a document does not approve it himself (the company owner may, as everywhere in the system). */
    protected function assertNotOwnDocument($createdBy, string $what): void
    {
        $user = auth()->user();
        if ($user && $createdBy && (int) $createdBy === (int) $user->id && ! $user->isCompanyOwner()) {
            throw ValidationException::withMessages(['approval' => "لا يمكنك اعتماد {$what} قمت بإنشائه؛ يعتمده مستخدم آخر له الصلاحية."]);
        }
    }

    protected function applyVariation(ProjectVariation $variation): void
    {
        DB::transaction(function () use ($variation) {
            $variation = ProjectVariation::whereKey($variation->id)->lockForUpdate()->firstOrFail();
            if ($variation->status !== 'draft') {
                throw ValidationException::withMessages(['variation' => 'أمر التغيير ليس مسودة.']);
            }

            $project = Project::whereKey($variation->project_id)->lockForUpdate()->firstOrFail();
            $items = $variation->items()->orderBy('id')->get();
            foreach ($items as $n => $line) {
                if ($line->boq_item_id) {
                    // More or less of a line of the contract: its quantity moves, never below what is done or billed.
                    $item = ProjectBoqItem::where('project_id', $project->id)->whereKey($line->boq_item_id)->lockForUpdate()->firstOrFail();
                    $quantity = round((float) $item->quantity + (float) $line->quantity, 4);
                    if ($quantity < max((float) $item->billed_quantity, (float) $item->executed_quantity, 0) - self::TOLERANCE) {
                        throw ValidationException::withMessages(['variation' => "كمية البند {$item->code} بعد أمر التغيير ({$quantity}) أقل من المنفذ أو المفوتر منه."]);
                    }
                    $item->update(['quantity' => $quantity]);
                } else {
                    $project->boqItems()->create([
                        'variation_id' => $variation->id,
                        'code' => $variation->number.'.'.($n + 1),
                        'description' => $line->description,
                        'unit' => $line->unit ?: 'LS',
                        'quantity' => (float) $line->quantity,
                        'unit_price' => (float) $line->unit_price,
                        'unit_cost' => (float) $line->unit_cost,
                        'sort' => 10000 + $variation->id * 100 + $n,
                    ]);
                }
            }
            if ($items->isEmpty() && (float) $variation->amount != 0.0) {
                $project->boqItems()->create([
                    'variation_id' => $variation->id,
                    'code' => $variation->number,
                    'description' => 'أمر تغيير: '.$variation->description,
                    'unit' => 'LS',
                    'quantity' => (float) $variation->amount < 0 ? -1 : 1,
                    'unit_price' => abs((float) $variation->amount),
                    'unit_cost' => abs((float) $variation->cost_impact),
                    'sort' => 10000 + $variation->id,
                ]);
            }

            $project->update([
                'contract_value' => round((float) $project->contract_value + (float) $variation->amount, 2),
                'end_date' => $project->end_date && $variation->time_impact_days ? $project->end_date->copy()->addDays($variation->time_impact_days) : $project->end_date,
            ]);
            $variation->update(['status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now()]);
        });
    }

    // ----- Client side -----

    /**
     * Advance payment from the client: a tax invoice (VAT due on receipt) settled at once.
     */
    public function receiveAdvance(Project $project, array $data): Invoice
    {
        $this->assertNotClosed($project);
        $this->assertHasClient($project);

        return DB::transaction(function () use ($project, $data) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $net = round((float) $data['amount'], 2);
            $rate = $this->contractRate($project, $data['date'], $data['exchange_rate'] ?? null);

            $invoice = $this->invoices->create(($project->currency_code ? ['currency_code' => $project->currency_code, 'exchange_rate' => $rate] : []) + [
                'customer_id' => $project->customer_id,
                'branch_id' => $project->branch_id,
                'project_id' => $project->id,
                'invoice_date' => $data['date'],
                'payment_method' => $data['payment_method'] ?? 'bank_transfer',
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'payment_status' => 'paid',
                'reference_number' => $project->code,
                'notes' => 'دفعة مقدمة - '.$project->name,
            ], [[
                'item_name' => "دفعة مقدمة على عقد مشروع {$project->code} - {$project->name}",
                'quantity' => 1,
                'unit_price' => $net,
                'tax_rate' => TaxProfile::rate(),
            ]], ['issue_stock' => false, 'post' => false, 'check_credit' => false]);

            $this->posting->post([
                'rate' => $rate,
                'date' => $invoice->invoice_date,
                'reference' => $invoice->invoice_number,
                'description' => "دفعة مقدمة من العميل - مشروع {$project->code}",
                'source' => $invoice,
                'branch_id' => $project->branch_id,
                'lines' => array_filter([
                    ['account_id' => $this->poster->cashAccount($invoice->bank_account_id, $invoice->payment_method), 'debit' => (float) $invoice->total],
                    ['role' => 'customer_advances', 'credit' => (float) $invoice->subtotal, 'party_type' => 'customer', 'party_id' => $project->customer_id, 'cost_center_id' => $project->cost_center_id, 'project_id' => $project->id],
                    (float) $invoice->tax_amount > 0 ? ['role' => 'vat_output', 'credit' => (float) $invoice->tax_amount] : null,
                ]),
            ]);

            // The invoice is tied to the project: it is not edited, deleted or credited on its own.
            ProjectAdvance::create([
                'project_id' => $project->id, 'invoice_id' => $invoice->id, 'date' => $invoice->invoice_date,
                'amount' => (float) $invoice->subtotal, 'tax_amount' => (float) $invoice->tax_amount, 'exchange_rate' => $rate, 'created_by' => auth()->id(),
            ]);

            $project->update(['advance_received' => round((float) $project->advance_received + (float) $invoice->subtotal, 2)]);

            return $invoice;
        });
    }

    /**
     * Draft progress billing (interim payment certificate) from cumulative
     * or current quantities per BOQ line.
     *
     * @param  array  $lines  [boq_item_id, current_quantity]
     * @param  ProgressBilling|null  $existing  a draft to write again with these figures (it keeps its number)
     */
    public function draftBilling(Project $project, array $data, array $lines, ?ProgressBilling $existing = null): ProgressBilling
    {
        $this->assertNotClosed($project);
        $this->assertHasClient($project);

        return DB::transaction(function () use ($project, $data, $lines, $existing) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            if (ProgressBilling::where('project_id', $project->id)->where('status', 'draft')->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->exists()) {
                throw ValidationException::withMessages(['billing' => 'يوجد مستخلص مسودة لم يُعتمد بعد لهذا المشروع.']);
            }
            if (ProgressBilling::where('project_id', $project->id)->where('status', 'approved')->where('is_final', true)->exists()) {
                throw ValidationException::withMessages(['billing' => 'صدر المستخلص الختامي لهذا المشروع؛ ألغِه أولاً لإصدار مستخلص آخر.']);
            }

            $header = [
                'billing_date' => $data['billing_date'],
                'period_from' => $data['period_from'] ?? null,
                'period_to' => $data['period_to'] ?? null,
                'notes' => $data['notes'] ?? null,
                'exchange_rate' => $project->currency_code && ! empty($data['exchange_rate']) ? (float) $data['exchange_rate'] : null,
            ];
            if ($existing) {
                // Editing a draft: its lines and deductions are written again below, under the same number.
                $billing = ProgressBilling::whereKey($existing->id)->where('project_id', $project->id)->lockForUpdate()->firstOrFail();
                if ($billing->status !== 'draft') {
                    throw ValidationException::withMessages(['billing' => 'المستخلص المعتمد لا يُعدَّل.']);
                }
                $billing->items()->delete();
                $billing->deductionLines()->delete();
                $billing->update($header);
            } else {
                $billing = ProgressBilling::create($header + [
                    'project_id' => $project->id,
                    'number' => $this->numbers->nextWithin('progress_billing', $project->code, $project->id),
                    'sequence' => (int) ProgressBilling::where('project_id', $project->id)->max('sequence') + 1,
                    'status' => 'draft',
                    'created_by' => auth()->id(),
                ]);
            }

            $current = 0.0;
            $boq = ProjectBoqItem::where('project_id', $project->id)->where('is_group', false)->whereIn('id', array_column($lines, 'boq_item_id'))->get()->keyBy('id');
            $rows = [];
            foreach ($lines as $line) {
                $quantity = (float) $line['current_quantity'];
                if ($quantity == 0.0) {
                    continue;
                }
                $item = $boq->get((int) $line['boq_item_id']) ?? throw (new ModelNotFoundException)->setModel(ProjectBoqItem::class, [$line['boq_item_id']]);
                if ((float) $item->quantity < 0) {
                    throw ValidationException::withMessages(['lines' => "البند {$item->code} أمر تغيير بالحذف ولا يُفوتر."]);
                }
                $billed = (float) $item->billed_quantity;
                // A line may pass its contract quantity by the overrun the project allows.
                $limit = round((float) $item->quantity * (1 + (float) $project->overrun_percent / 100), 4);
                if ($billed + $quantity > $limit + self::TOLERANCE || $billed + $quantity < -self::TOLERANCE) {
                    throw ValidationException::withMessages(['lines' => "الكمية التراكمية للبند {$item->code} تتجاوز كمية العقد ({$item->quantity})".((float) $project->overrun_percent > 0 ? " مع نسبة التجاوز المسموحة ({$limit})" : '').'.']);
                }

                $amount = round($quantity * (float) $item->unit_price, 2);
                $rows[] = [
                    'company_id' => $billing->company_id,
                    'progress_billing_id' => $billing->id,
                    'boq_item_id' => $item->id,
                    'previous_quantity' => $billed,
                    'current_quantity' => $quantity,
                    'unit_price' => (float) $item->unit_price,
                    'amount' => $amount,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $current += $amount;
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                ProgressBillingItem::insert($chunk);
            }

            // Materials on site: what is certified for them as of this billing; the billing carries the change since the
            // last one (they leave as they are built into the work and billed through its lines).
            $materialsNow = round((float) ($data['materials_on_site'] ?? 0), 2);
            $materialsBefore = (float) (ProgressBilling::where('project_id', $project->id)->where('status', 'approved')->orderByDesc('sequence')->value('materials_on_site') ?? 0);
            $current = round($current + $materialsNow - $materialsBefore, 2);
            if ($current <= 0) {
                throw ValidationException::withMessages(['lines' => 'قيمة الأعمال الحالية يجب أن تكون أكبر من صفر.']);
            }
            // Penalties and other deductions of the client: taken off what is payable, not off the tax invoice.
            $deductions = 0.0;
            foreach ($data['deductions'] ?? [] as $line) {
                $amount = round((float) ($line['amount'] ?? 0), 2);
                if ($amount <= 0) {
                    continue;
                }
                $billing->deductionLines()->create(['kind' => in_array($line['kind'] ?? '', ProgressBillingDeduction::KINDS, true) ? $line['kind'] : 'other', 'description' => $line['description'] ?? '', 'amount' => $amount]);
                $deductions = round($deductions + $amount, 2);
            }

            $previous = (float) ProgressBilling::where('project_id', $project->id)->where('status', 'approved')->sum('current_value');
            // An omission lowers the contract while its original lines stay billable: the total may not pass the contract.
            $ceiling = ProjectBoqItem::omissionCeiling($project->id);
            if ($ceiling !== null && $previous + $current > $ceiling + self::CEILING_TOLERANCE) {
                throw ValidationException::withMessages(['lines' => 'قيمة الأعمال التراكمية ('.number_format($previous + $current, 2).') تتجاوز قيمة العقد بعد أوامر التغيير بالحذف ('.number_format($ceiling, 2).').']);
            }
            $advanceOpen = max(0, (float) $project->advance_received - (float) $project->advance_recovered);
            // The billing that completes the contract takes back whatever is left of the advance, not just its percentage.
            $final = ! empty($data['is_final']) || ((float) $project->contract_value > 0 && $previous + $current >= (float) $project->contract_value - self::CEILING_TOLERANCE);
            $recovery = round(min($advanceOpen, $final ? $current : $current * (float) $project->advance_percent / 100), 2);
            $retention = round($current * (float) $project->retention_percent / 100, 2);
            $taxable = round($current - $recovery, 2);
            $vat = round($taxable * TaxProfile::rate() / 100, 2);
            if (round($taxable + $vat - $retention - $deductions, 2) < 0) {
                throw ValidationException::withMessages(['deductions' => 'الحسميات تتجاوز صافي المستحق في المستخلص.']);
            }

            $billing->update([
                'deductions' => $deductions,
                'materials_on_site' => $materialsNow,
                'materials_previous' => round($materialsBefore, 2),
                'is_final' => ! empty($data['is_final']),
                'previous_value' => round($previous, 2),
                'current_value' => round($current, 2),
                'cumulative_value' => round($previous + $current, 2),
                'advance_recovery' => $recovery,
                'retention' => $retention,
                'taxable_amount' => $taxable,
                'vat_amount' => $vat,
                'net_payable' => round($taxable + $vat - $retention - $deductions, 2),
            ]);

            return $billing->fresh('items');
        });
    }

    /**
     * Approve a billing: certified quantities, ZATCA tax invoice for the
     * taxable value (work less advance recovery) and the contract entry.
     */
    public function approveBilling(ProgressBilling $billing): Invoice
    {
        if ($billing->fresh()?->status !== 'draft') {
            throw ValidationException::withMessages(['billing' => 'المستخلص معتمد مسبقاً.']);
        }
        $this->assertNotOwnDocument($billing->created_by, 'مستخلصًا');
        // Approval limits are in the base currency.
        $rate = $this->contractRate(Project::findOrFail($billing->project_id), $billing->billing_date, $billing->exchange_rate);
        $used = app(ApprovalGate::class)->check('progress_billing', ApprovalGate::keyOf($billing), ExchangeRates::toBase((float) $billing->current_value, $rate), 'مستخلص '.$billing->number);

        try {
            return $this->postBilling($billing);
        } catch (\Throwable $e) {
            // Nothing was posted (a closed period, a concurrent approval...): the approval is still good for the next try.
            $used?->update(['status' => 'approved']);
            throw $e;
        }
    }

    protected function postBilling(ProgressBilling $billing): Invoice
    {
        return DB::transaction(function () use ($billing) {
            $billing = ProgressBilling::with('items.boqItem')->whereKey($billing->id)->lockForUpdate()->firstOrFail();
            if ($billing->status !== 'draft') {
                throw ValidationException::withMessages(['billing' => 'المستخلص معتمد مسبقاً.']);
            }
            $project = Project::whereKey($billing->project_id)->lockForUpdate()->firstOrFail();

            // The invoice lines: the work, and the materials brought to site since the last billing. Advance recovery, and
            // materials certified before that have since been built into the work, are spread over them as a deduction.
            $current = (float) $billing->current_value;
            $materials = round((float) $billing->materials_on_site - (float) $billing->materials_previous, 2);
            $lines = [];
            $certified = [];
            foreach ($billing->items as $item) {
                $lines[] = [
                    'item_name' => "{$item->boqItem->code} - ".mb_substr($item->boqItem->description, 0, 200),
                    'quantity' => (float) $item->current_quantity,
                    'unit_price' => (float) $item->unit_price,
                    'tax_rate' => TaxProfile::rate(),
                ];
                $certified[$item->boq_item_id] = ($certified[$item->boq_item_id] ?? 0) + (float) $item->current_quantity;
            }
            if ($materials > 0) {
                $lines[] = ['item_name' => 'مواد موردة بالموقع', 'quantity' => 1, 'unit_price' => $materials, 'tax_rate' => TaxProfile::rate()];
            }
            $pool = round((float) $billing->advance_recovery + max(-$materials, 0), 2);
            $gross = array_sum(array_map(fn ($l) => round($l['quantity'] * $l['unit_price'], 2), $lines));
            $left = $pool;
            foreach ($lines as $i => $line) {
                $share = $i === count($lines) - 1 ? $left : round($pool * round($line['quantity'] * $line['unit_price'], 2) / $gross, 2);
                $left = round($left - $share, 2);
                $lines[$i]['discount'] = $share;
            }
            ProjectBoqItem::writeQuantities('billed_quantity', $certified, add: true);

            $rate = $this->contractRate($project, $billing->billing_date, $billing->exchange_rate);
            $invoice = $this->invoices->create(($project->currency_code ? ['currency_code' => $project->currency_code, 'exchange_rate' => $rate] : []) + [
                'customer_id' => $project->customer_id,
                'branch_id' => $project->branch_id,
                'project_id' => $project->id,
                'invoice_date' => $billing->billing_date->toDateString(),
                'supply_date' => ($billing->period_to ?? $billing->billing_date)->toDateString(),
                'payment_method' => 'credit',
                'payment_status' => 'unpaid',
                'reference_number' => $billing->number,
                'notes' => "مستخلص رقم {$billing->sequence} - مشروع {$project->code} {$project->name}",
            ], $lines, ['issue_stock' => false, 'post' => false, 'check_credit' => false]);

            // Retention is held back from what is collectable now.
            $retention = (float) $billing->retention;
            $deductions = (float) $billing->deductions;
            $due = round((float) $invoice->total - $retention - $deductions, 2);
            $invoice->update(['remaining_amount' => $due, 'payment_status' => $due <= 0 ? 'paid' : 'unpaid']);
            Customer::whereKey($project->customer_id)->decrement('current_balance', ExchangeRates::toBase($retention + $deductions, $rate));

            // The books are in the base currency: the document's figures at its rate, the advance given back at the
            // rate it was received at; what that leaves between the sides is an exchange difference.
            $base = fn (float $value, ?float $at = null) => ExchangeRates::toBase($value, $at ?? $rate);
            $recovered = $base((float) $billing->advance_recovery, $this->advanceRate($project, $rate));
            $fx = round(($due > 0 ? $base($due) : 0) + $recovered + $base($retention) + $base($deductions) - $base($current) - $base((float) $invoice->tax_amount), 2);

            $cc = $project->cost_center_id;
            $pid = $project->id;
            $party = ['party_type' => 'customer', 'party_id' => $project->customer_id];
            $this->posting->post([
                'date' => $invoice->invoice_date,
                'branch_id' => $project->branch_id,
                'reference' => $billing->number,
                'description' => "مستخلص {$billing->number} - {$project->name}",
                'source' => $billing,
                'lines' => array_values(array_filter([
                    $due > 0 ? ['role' => 'receivables', 'debit' => $base($due)] + $party : null,
                    (float) $billing->advance_recovery > 0 ? ['role' => 'customer_advances', 'debit' => $recovered, 'cost_center_id' => $cc, 'project_id' => $pid] + $party : null,
                    $retention > 0 ? ['role' => 'retention_receivable', 'debit' => $base($retention), 'cost_center_id' => $cc, 'project_id' => $pid] + $party : null,
                    // What the client takes off (penalties) comes out of the contract's revenue.
                    $deductions > 0 ? ['role' => 'contract_revenue', 'debit' => $base($deductions), 'cost_center_id' => $cc, 'project_id' => $pid, 'description' => "غرامات وحسميات العميل - المستخلص {$billing->number}"] : null,
                    ['role' => 'contract_revenue', 'credit' => $base($current), 'cost_center_id' => $cc, 'project_id' => $pid],
                    (float) $invoice->tax_amount > 0 ? ['role' => 'vat_output', 'credit' => $base((float) $invoice->tax_amount)] : null,
                    abs($fx) >= 0.005 ? ['role' => 'fx_difference', $fx > 0 ? 'credit' : 'debit' => abs($fx), 'description' => "فروق عملة - استرداد الدفعة المقدمة في المستخلص {$billing->number}"] : null,
                ])),
            ]);

            $project->update([
                'advance_recovered' => round((float) $project->advance_recovered + (float) $billing->advance_recovery, 2),
                'retention_held' => round((float) $project->retention_held + $retention, 2),
            ] + ($billing->is_final ? [
                // The final billing hands the project over: the first part of the retention falls due from its date.
                'handover_date' => $project->handover_date ?? $billing->billing_date->toDateString(),
                'status' => in_array($project->status, ['planning', 'active', 'on_hold'], true) ? 'completed' : $project->status,
            ] : []));
            $billing->update([
                'status' => 'approved',
                'exchange_rate' => $rate,
                'invoice_id' => $invoice->id,
                'vat_amount' => (float) $invoice->tax_amount,
                'net_payable' => $due,
                'approved_by' => auth()->id(),
            ]);

            return $invoice;
        });
    }

    public function releaseRetention(Project $project, float $amount, string $date): void
    {
        $this->assertHasClient($project);
        DB::transaction(function () use ($project, $amount, $date) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $open = (float) $project->retention_held - (float) $project->retention_released;
            if ($amount <= 0 || $amount > $open + 0.005) {
                throw ValidationException::withMessages(['amount' => 'المبلغ يتجاوز المحتجزات القائمة ('.number_format($open, 2).').']);
            }
            // Retention in two stages: a share at handover, the rest when the defects liability period ends.
            if ($project->retention_first_percent !== null) {
                if (! $project->handover_date) {
                    throw ValidationException::withMessages(['amount' => 'لم يُسلَّم المشروع بعد (لا مستخلص ختامي ولا تاريخ تسليم)؛ لا يُفرج عن المحتجزات قبل التسليم.']);
                }
                $finalDue = $project->handover_date->copy()->addDays((int) $project->retention_period_days);
                if (Carbon::parse($date)->lt($project->handover_date)) {
                    throw ValidationException::withMessages(['date' => 'تاريخ الإفراج قبل تاريخ التسليم ('.$project->handover_date->toDateString().').']);
                }
                if (Carbon::parse($date)->lt($finalDue)) {
                    $firstStage = round((float) $project->retention_held * (float) $project->retention_first_percent / 100, 2);
                    $available = round($firstStage - (float) $project->retention_released, 2);
                    if ($amount > $available + 0.005) {
                        throw ValidationException::withMessages(['amount' => 'المتاح للإفراج عند التسليم '.number_format(max(0, $available), 2).' ('.(float) $project->retention_first_percent.'% من المحتجزات)؛ الباقي يستحق بانتهاء فترة الضمان في '.$finalDue->toDateString().'.']);
                    }
                }
            }

            // In the books the retention sits at the rate of the billing it was held from: it leaves at that rate.
            $base = $amount;
            if ($project->currency_code) {
                $base = 0.0;
                $left = $amount;
                foreach (ProgressBilling::where('project_id', $project->id)->where('status', 'approved')->whereColumn('retention', '>', 'retention_released')->orderBy('sequence')->get() as $billing) {
                    $share = round(min($left, (float) $billing->retention - (float) $billing->retention_released), 2);
                    if ($share <= 0) {
                        continue;
                    }
                    $base += ExchangeRates::toBase($share, $billing->exchange_rate ?: 1);
                    $left = round($left - $share, 2);
                }
                $base = round($base + ($left > 0 ? ExchangeRates::toBase($left, $this->contractRate($project, $date)) : 0), 2);
            }

            $entry = $this->posting->post([
                'date' => $date,
                'reference' => $project->code,
                'description' => "الإفراج عن محتجزات مشروع {$project->code}",
                'source' => $project,
                'branch_id' => $project->branch_id,
                'lines' => [
                    ['role' => 'receivables', 'debit' => $base, 'party_type' => 'customer', 'party_id' => $project->customer_id],
                    ['role' => 'retention_receivable', 'credit' => $base, 'party_type' => 'customer', 'party_id' => $project->customer_id, 'cost_center_id' => $project->cost_center_id, 'project_id' => $project->id],
                ],
            ]);

            Customer::whereKey($project->customer_id)->increment('current_balance', $base);
            $project->update(['retention_released' => round((float) $project->retention_released + $amount, 2)]);
            // The released amount is collectable on the tax invoices it was held from, oldest first.
            $allocations = [];
            $left = $amount;
            foreach (ProgressBilling::where('project_id', $project->id)->where('status', 'approved')->whereColumn('retention', '>', 'retention_released')->orderBy('sequence')->lockForUpdate()->get() as $billing) {
                if ($left < 0.005) {
                    break;
                }
                $share = round(min($left, (float) $billing->retention - (float) $billing->retention_released), 2);
                $invoice = Invoice::whereKey($billing->invoice_id)->lockForUpdate()->first();
                if (! $invoice || $share <= 0) {
                    continue;
                }
                $invoice->update(['remaining_amount' => round((float) $invoice->remaining_amount + $share, 2), 'payment_status' => (float) $invoice->paid_amount > 0.004 ? 'partially_paid' : 'unpaid']);
                $billing->update(['retention_released' => round((float) $billing->retention_released + $share, 2)]);
                $allocations[] = [$billing->id, $share];
                $left = round($left - $share, 2);
            }
            $this->event($project->id, null, 'retention_release', $date, $amount, $entry->id, $allocations);
        });
    }

    // ----- Subcontractors -----

    public function createSubcontract(Project $project, array $data): Subcontract
    {
        $this->assertNotClosed($project);

        return Subcontract::create([
            'project_id' => $project->id,
            'supplier_id' => $data['supplier_id'],
            'number' => $this->numbers->next('subcontract'),
            'scope' => $data['scope'],
            'contract_value' => round((float) $data['contract_value'], 2),
            'original_value' => round((float) $data['contract_value'], 2),
            'status' => 'active',
            'retention_percent' => (float) ($data['retention_percent'] ?? 0),
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
        ]);
    }

    /** Scope and dates can always be corrected; the retention rate only before the first certificate. */
    public function updateSubcontract(Subcontract $subcontract, array $data): void
    {
        $this->assertSubcontractActive($subcontract);
        $changes = ['scope' => $data['scope'], 'start_date' => $data['start_date'] ?? null, 'end_date' => $data['end_date'] ?? null];
        if (array_key_exists('retention_percent', $data) && abs((float) $data['retention_percent'] - (float) $subcontract->retention_percent) > 0.0001) {
            if ($subcontract->certificates()->where('status', 'approved')->exists()) {
                throw ValidationException::withMessages(['retention_percent' => 'لا تُغيَّر نسبة المحتجزات بعد إصدار مستخلصات على العقد.']);
            }
            $changes['retention_percent'] = (float) $data['retention_percent'];
        }
        $subcontract->update($changes);
    }

    /** The value of a signed subcontract changes only by an addendum, which keeps its own record. */
    public function addSubcontractAddendum(Subcontract $subcontract, array $data): SubcontractAddendum
    {
        return DB::transaction(function () use ($subcontract, $data) {
            $subcontract = Subcontract::whereKey($subcontract->id)->lockForUpdate()->firstOrFail();
            $this->assertSubcontractActive($subcontract);
            $amount = round((float) $data['amount'], 2);
            $value = round((float) $subcontract->contract_value + $amount, 2);
            if ($value < (float) $subcontract->certified_to_date - 0.005) {
                throw ValidationException::withMessages(['amount' => 'قيمة العقد بعد الملحق ('.number_format($value, 2).') أقل مما اعتُمد من أعمال ('.number_format((float) $subcontract->certified_to_date, 2).').']);
            }
            if ($amount == 0.0 && empty($data['new_end_date'])) {
                throw ValidationException::withMessages(['amount' => 'أدخل قيمة الملحق أو تاريخ الانتهاء الجديد.']);
            }

            $addendum = SubcontractAddendum::create([
                'subcontract_id' => $subcontract->id,
                'sequence' => (int) SubcontractAddendum::where('subcontract_id', $subcontract->id)->max('sequence') + 1,
                'date' => $data['date'], 'description' => $data['description'], 'amount' => $amount,
                'new_end_date' => $data['new_end_date'] ?? null, 'created_by' => auth()->id(),
            ]);
            $subcontract->update([
                'original_value' => $subcontract->original_value ?? $subcontract->contract_value,
                'contract_value' => $value,
                'end_date' => $data['new_end_date'] ?? $subcontract->end_date,
            ]);

            return $addendum;
        });
    }

    /** End a subcontract: nothing more is paid in advance or certified on it; what is held stays until released. */
    public function terminateSubcontract(Subcontract $subcontract, string $date, string $reason, string $status = 'terminated'): void
    {
        $this->assertSubcontractActive($subcontract);
        $subcontract->update(['status' => $status, 'terminated_on' => $date, 'termination_reason' => $reason]);
    }

    protected function assertSubcontractActive(Subcontract $subcontract): void
    {
        if (($subcontract->status ?? 'active') !== 'active') {
            throw ValidationException::withMessages(['subcontract' => $subcontract->status === 'completed' ? 'عقد الباطن مكتمل.' : 'عقد الباطن مُنهى.']);
        }
    }

    public function paySubcontractAdvance(Subcontract $subcontract, array $data): void
    {
        DB::transaction(function () use ($subcontract, $data) {
            $subcontract = Subcontract::with('project')->whereKey($subcontract->id)->lockForUpdate()->firstOrFail();
            $this->assertSubcontractActive($subcontract);
            $this->assertNotClosed($subcontract->project);
            $amount = round((float) $data['amount'], 2);

            $entry = $this->posting->post([
                'date' => $data['date'],
                'reference' => $subcontract->number,
                'description' => "دفعة مقدمة لمقاول الباطن - {$subcontract->number}",
                'source' => $subcontract,
                'branch_id' => $subcontract->project->branch_id,
                'lines' => [
                    ['role' => 'supplier_advances', 'debit' => $amount, 'party_type' => 'supplier', 'party_id' => $subcontract->supplier_id, 'cost_center_id' => $subcontract->project->cost_center_id, 'project_id' => $subcontract->project_id],
                    ['account_id' => $this->poster->cashAccount($data['bank_account_id'] ?? null, $data['payment_method'] ?? 'bank_transfer'), 'credit' => $amount],
                ],
            ]);

            $subcontract->update(['advance_paid' => round((float) $subcontract->advance_paid + $amount, 2)]);
            $this->event($subcontract->project_id, $subcontract->id, 'sub_advance', $data['date'], $amount, $entry->id);
        });
    }

    /**
     * Subcontractor payment certificate from the cumulative value of work done, posted at once (the one-step form:
     * imports, API, a company owner). The screen goes through draftCertificate() and approveCertificate().
     */
    public function certify(Subcontract $subcontract, array $data): SubcontractCertificate
    {
        $this->assertSubcontractActive($subcontract);
        $this->assertNotClosed($subcontract->project);
        // Where the company set an approval limit, the same figures are asked again once approved.
        $period = round((float) $data['cumulative_value'] - (float) $subcontract->certified_to_date, 2);
        $used = $period > 0 ? app(ApprovalGate::class)->check('subcontract_certificate', ApprovalGate::keyFor(['subcontract' => $subcontract->id, 'cumulative' => number_format((float) $data['cumulative_value'], 2, '.', '')]),
            $period, "مستخلص مقاول باطن على العقد {$subcontract->number} بقيمة تراكمية ".number_format((float) $data['cumulative_value'], 2)) : null;

        try {
            return DB::transaction(fn () => $this->postCertificate($this->draftCertificate($subcontract, $data)));
        } catch (\Throwable $e) {
            $used?->update(['status' => 'approved']);
            throw $e;
        }
    }

    /**
     * A certificate as a draft: its figures are worked out and kept, nothing is posted. One draft per subcontract.
     *
     * @param  array  $data  date, cumulative_value, vat_rate?, supplier_invoice_number?, deductions?: [kind, description, amount]
     */
    public function draftCertificate(Subcontract $subcontract, array $data): SubcontractCertificate
    {
        return DB::transaction(function () use ($subcontract, $data) {
            $subcontract = Subcontract::with('project')->whereKey($subcontract->id)->lockForUpdate()->firstOrFail();
            $this->assertSubcontractActive($subcontract);
            $this->assertNotClosed($subcontract->project);
            if (SubcontractCertificate::where('subcontract_id', $subcontract->id)->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages(['cumulative_value' => 'يوجد مستخلص مسودة لهذا العقد لم يُعتمد بعد؛ اعتمده أو احذفه أولاً.']);
            }
            $cumulative = round((float) $data['cumulative_value'], 2);
            $current = round($cumulative - (float) $subcontract->certified_to_date, 2);

            if ($current <= 0) {
                throw ValidationException::withMessages(['cumulative_value' => 'القيمة التراكمية يجب أن تتجاوز ما سبق اعتماده ('.number_format((float) $subcontract->certified_to_date, 2).').']);
            }
            if ($cumulative > (float) $subcontract->contract_value + 0.005 && ! ($data['allow_overrun'] ?? false)) {
                throw ValidationException::withMessages(['cumulative_value' => 'القيمة التراكمية تتجاوز قيمة عقد الباطن؛ سجّل ملحقًا يرفع قيمة العقد أولاً.']);
            }

            $advanceShare = (float) $subcontract->contract_value > 0 ? (float) $subcontract->advance_paid / (float) $subcontract->contract_value : 0;
            $recovery = round(min((float) $subcontract->advance_paid - (float) $subcontract->advance_recovered, $current * $advanceShare), 2);
            $retention = round($current * (float) $subcontract->retention_percent / 100, 2);
            $vatRate = (float) ($data['vat_rate'] ?? TaxProfile::rate());
            $vat = round($current * $vatRate / 100, 2);
            // Penalties and back-charges are outside the tax invoice: they only lower what is paid to him.
            $deductions = collect($data['deductions'] ?? [])->filter(fn ($d) => (float) ($d['amount'] ?? 0) > 0)->values();
            $deducted = round((float) $deductions->sum(fn ($d) => round((float) $d['amount'], 2)), 2);
            $net = round($current + $vat - $recovery - $retention - $deducted, 2);
            if ($net < -0.005) {
                throw ValidationException::withMessages(['deductions' => 'الاستقطاعات ('.number_format($deducted, 2).') تتجاوز صافي المستخلص قبلها ('.number_format($net + $deducted, 2).').']);
            }

            $certificate = SubcontractCertificate::create([
                'subcontract_id' => $subcontract->id,
                'number' => $this->numbers->nextWithin('subcontract_certificate', $subcontract->number, $subcontract->id),
                'date' => $data['date'],
                'cumulative_value' => $cumulative,
                'current_value' => $current,
                'advance_recovery' => $recovery,
                'retention' => $retention,
                'vat_rate' => $vatRate,
                'vat_amount' => $vat,
                'deductions' => $deducted,
                'net_payable' => $net,
                'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);
            foreach ($deductions as $d) {
                $certificate->deductionLines()->create(['kind' => $d['kind'] ?? 'other', 'description' => $d['description'], 'amount' => round((float) $d['amount'], 2)]);
            }

            return $certificate;
        });
    }

    /** Approve a draft certificate: somebody other than its author, within the company's approval limits. */
    public function approveCertificate(SubcontractCertificate $certificate): SubcontractCertificate
    {
        if ($certificate->fresh()?->status !== 'draft') {
            throw ValidationException::withMessages(['certificate' => 'المستخلص ليس مسودة.']);
        }
        $this->assertNotOwnDocument($certificate->created_by, 'مستخلص مقاول باطن');
        $used = app(ApprovalGate::class)->check('subcontract_certificate', ApprovalGate::keyOf($certificate), (float) $certificate->current_value, 'مستخلص مقاول باطن '.$certificate->number);

        try {
            return DB::transaction(fn () => $this->postCertificate($certificate));
        } catch (\Throwable $e) {
            $used?->update(['status' => 'approved']);
            throw $e;
        }
    }

    public function deleteCertificateDraft(SubcontractCertificate $certificate): void
    {
        DB::transaction(function () use ($certificate) {
            $certificate = SubcontractCertificate::whereKey($certificate->id)->lockForUpdate()->firstOrFail();
            if ($certificate->status !== 'draft') {
                throw ValidationException::withMessages(['certificate' => 'يُحذف المستخلص المسودة فقط؛ المعتمد يُلغى بسبب.']);
            }
            $certificate->deductionLines()->delete();
            $certificate->delete();
        });
    }

    /** Post a draft certificate: the entry, his bill, the counters of the subcontract and the project cost. */
    protected function postCertificate(SubcontractCertificate $certificate): SubcontractCertificate
    {
        $certificate = SubcontractCertificate::whereKey($certificate->id)->lockForUpdate()->firstOrFail();
        if ($certificate->status !== 'draft') {
            throw ValidationException::withMessages(['certificate' => 'المستخلص ليس مسودة.']);
        }
        $subcontract = Subcontract::with('project')->whereKey($certificate->subcontract_id)->lockForUpdate()->firstOrFail();
        $this->assertSubcontractActive($subcontract);
        $this->assertNotClosed($subcontract->project);

        $current = (float) $certificate->current_value;
        // The draft was worked out on what was certified then: anything approved or cancelled since makes it stale.
        if (abs(round((float) $certificate->cumulative_value - (float) $subcontract->certified_to_date, 2) - $current) > 0.005
            || (float) $certificate->advance_recovery > (float) $subcontract->advance_paid - (float) $subcontract->advance_recovered + 0.005) {
            throw ValidationException::withMessages(['certificate' => 'تغيّرت أرقام العقد منذ إعداد المسودة؛ احذفها وأعد إنشاءها.']);
        }
        if ((float) $certificate->cumulative_value > (float) $subcontract->contract_value + 0.005) {
            throw ValidationException::withMessages(['certificate' => 'القيمة التراكمية تتجاوز قيمة عقد الباطن؛ سجّل ملحقًا أولاً.']);
        }

        $date = $certificate->date->toDateString();
        $recovery = (float) $certificate->advance_recovery;
        $retention = (float) $certificate->retention;
        $vat = (float) $certificate->vat_amount;
        $deducted = (float) $certificate->deductions;
        $net = (float) $certificate->net_payable;

        $cc = $subcontract->project->cost_center_id;
        $pid = $subcontract->project_id;
        $party = ['party_type' => 'supplier', 'party_id' => $subcontract->supplier_id];
        $this->posting->post([
            'date' => $date,
            'branch_id' => $subcontract->project->branch_id,
            'reference' => $certificate->number,
            'description' => "مستخلص مقاول باطن {$certificate->number} - مشروع {$subcontract->project->code}",
            'source' => $certificate,
            'lines' => array_values(array_filter([
                ['role' => 'subcontractor_costs', 'debit' => $current, 'cost_center_id' => $cc, 'project_id' => $pid],
                $vat > 0 ? ['role' => 'vat_input', 'debit' => $vat] : null,
                $net > 0 ? ['role' => 'payables', 'credit' => $net] + $party : null,
                $recovery > 0 ? ['role' => 'supplier_advances', 'credit' => $recovery, 'cost_center_id' => $cc, 'project_id' => $pid] + $party : null,
                $retention > 0 ? ['role' => 'retention_payable', 'credit' => $retention, 'cost_center_id' => $cc, 'project_id' => $pid] + $party : null,
                // What is taken off him lowers the cost of his work on the project.
                $deducted > 0 ? ['role' => 'subcontractor_costs', 'credit' => $deducted, 'cost_center_id' => $cc, 'project_id' => $pid, 'description' => 'غرامات واستقطاعات على مقاول الباطن'] : null,
            ])),
        ]);

        // His bill for the work: the whole value with its VAT, of which only the net is payable now (the advance
        // recovered is already paid, the retention is held until released, the deductions are never paid).
        $bill = $this->supplierBill($subcontract->project, (int) $subcontract->supplier_id, $date, "مستخلص مقاول باطن {$certificate->number} — {$subcontract->scope}",
            $current, (float) $certificate->vat_rate, $vat, max($net, 0), $certificate->supplier_invoice_number, "مستخلص {$certificate->number} — عقد الباطن {$subcontract->number}");

        Supplier::whereKey($subcontract->supplier_id)->increment('current_balance', $net);
        $subcontract->update([
            'certified_to_date' => (float) $certificate->cumulative_value,
            'advance_recovered' => round((float) $subcontract->advance_recovered + $recovery, 2),
            'retention_held' => round((float) $subcontract->retention_held + $retention, 2),
        ]);

        ProjectCost::create([
            'project_id' => $subcontract->project_id,
            'category' => 'subcontract',
            'source' => 'subcontract',
            'reference' => $certificate->number,
            'date' => $date,
            'description' => "مستخلص مقاول باطن {$certificate->number}".($deducted > 0 ? ' (بعد الاستقطاعات)' : ''),
            'amount' => round($current - $deducted, 2),
            'supplier_id' => $subcontract->supplier_id,
            'created_by' => auth()->id(),
        ]);
        $certificate->update(['status' => 'approved', 'purchase_invoice_id' => $bill->id, 'approved_by' => auth()->id(), 'approved_at' => now()]);

        return $certificate;
    }

    /**
     * Release retention held from a subcontractor: it moves from «retention payable» to what we owe him
     * on his account (to be paid like any bill).
     */
    public function releaseSubcontractRetention(Subcontract $subcontract, float $amount, string $date): void
    {
        DB::transaction(function () use ($subcontract, $amount, $date) {
            $subcontract = Subcontract::with('project')->whereKey($subcontract->id)->lockForUpdate()->firstOrFail();
            $open = (float) $subcontract->retention_held - (float) $subcontract->retention_released;
            if ($amount <= 0 || $amount > $open + 0.005) {
                throw ValidationException::withMessages(['amount' => 'المبلغ يتجاوز محتجزات المقاول القائمة ('.number_format($open, 2).').']);
            }

            $party = ['party_type' => 'supplier', 'party_id' => $subcontract->supplier_id];
            $cc = $subcontract->project->cost_center_id;
            $pid = $subcontract->project_id;
            $entry = $this->posting->post([
                'date' => $date,
                'branch_id' => $subcontract->project->branch_id,
                'reference' => $subcontract->number,
                'description' => "الإفراج عن محتجزات مقاول الباطن {$subcontract->number}",
                'source' => $subcontract,
                'lines' => [
                    ['role' => 'retention_payable', 'debit' => $amount, 'cost_center_id' => $cc, 'project_id' => $pid] + $party,
                    ['role' => 'payables', 'credit' => $amount] + $party,
                ],
            ]);

            Supplier::whereKey($subcontract->supplier_id)->increment('current_balance', $amount);
            $subcontract->update(['retention_released' => round((float) $subcontract->retention_released + $amount, 2)]);
            // Payable on the bills it was held from, oldest first.
            $allocations = [];
            $left = $amount;
            foreach (SubcontractCertificate::where('subcontract_id', $subcontract->id)->where('status', 'approved')->whereNotNull('purchase_invoice_id')->whereColumn('retention', '>', 'retention_released')->orderBy('id')->lockForUpdate()->get() as $certificate) {
                if ($left < 0.005) {
                    break;
                }
                $share = round(min($left, (float) $certificate->retention - (float) $certificate->retention_released), 2);
                $bill = PurchaseInvoice::whereKey($certificate->purchase_invoice_id)->lockForUpdate()->first();
                if (! $bill || $share <= 0) {
                    continue;
                }
                $bill->update(['remaining_amount' => round((float) $bill->remaining_amount + $share, 2), 'payment_status' => (float) $bill->paid_amount > 0.004 ? 'partially_paid' : 'unpaid']);
                $certificate->update(['retention_released' => round((float) $certificate->retention_released + $share, 2)]);
                $allocations[] = [$certificate->id, $share];
                $left = round($left - $share, 2);
            }
            $this->event($subcontract->project_id, $subcontract->id, 'sub_retention_release', $date, $amount, $entry->id, $allocations);
        });
    }

    // ----- Project costs -----

    /**
     * Issue materials from a warehouse to the project (or return them when
     * $return is true) at actual stock cost.
     *
     * @param  array  $lines  [product_id, quantity, boq_item_id?]
     */
    public function moveMaterials(Project $project, array $data, array $lines, bool $return = false): float
    {
        $this->assertNotClosed($project);

        return DB::transaction(function () use ($project, $data, $lines, $return) {
            $warehouseId = $this->documentStock->warehouse($data['warehouse_id'] ?? $project->warehouse_id);
            $total = 0.0;
            $productIds = array_values(array_unique(array_column($lines, 'product_id')));
            $products = Product::whereIn('id', $productIds)->get()->keyBy('id');
            // What the project still holds of each material (issued less returned), read once for all the lines.
            $held = [];
            if ($return) {
                foreach (ProjectCost::where('project_id', $project->id)->whereIn('product_id', $productIds)->whereIn('source', ['material_issue', 'material_return'])
                    ->groupBy('product_id', 'source')->selectRaw('product_id, source, SUM(quantity) as q')->get() as $row) {
                    $held[$row->product_id] = ($held[$row->product_id] ?? 0) + ($row->source === 'material_issue' ? 1 : -1) * (float) $row->q;
                }
            }

            foreach ($lines as $line) {
                $quantity = (float) $line['quantity'];
                if ($quantity <= 0) {
                    continue;
                }
                $product = $products->get((int) $line['product_id']) ?? throw (new ModelNotFoundException)->setModel(Product::class, [$line['product_id']]);
                if ($return) {
                    // Only what the project actually drew can come back.
                    $net = round($held[$product->id] ?? 0, 4);
                    if ($quantity > $net + 0.0001) {
                        throw ValidationException::withMessages(['lines' => "كمية مرتجع «{$product->name_ar}» أكبر مما صُرف للمشروع ({$net})."]);
                    }
                    $held[$product->id] = $net - $quantity;
                }
                $cost = ProjectCost::create([
                    'project_id' => $project->id,
                    'boq_item_id' => $line['boq_item_id'] ?? null,
                    'category' => 'material',
                    'source' => $return ? 'material_return' : 'material_issue',
                    'reference' => $data['reference'] ?? null,
                    'date' => $data['date'],
                    'description' => ($return ? 'مرتجع مواد من المشروع: ' : 'صرف مواد للمشروع: ').$product->name_ar,
                    'product_id' => $product->id,
                    'warehouse_id' => $warehouseId,
                    'quantity' => $quantity,
                    'created_by' => auth()->id(),
                ]);

                if ($return) {
                    $unitCost = $this->issuedUnitCost($project, $product);
                    $this->stock->receive(['product_id' => $product->id, 'warehouse_id' => $warehouseId, 'quantity' => $quantity, 'unit_cost' => $unitCost,
                        'type' => 'project_return', 'date' => $data['date'], 'source' => $cost, 'reference' => $project->code]);
                    $value = round($unitCost * $quantity, 2);
                } else {
                    $value = $this->stock->issue(['product_id' => $product->id, 'warehouse_id' => $warehouseId, 'quantity' => $quantity,
                        'type' => 'project_issue', 'date' => $data['date'], 'source' => $cost, 'reference' => $project->code,
                        'serials' => $line['serials'] ?? [], 'batch_id' => $line['batch_id'] ?? null]);
                }

                $cost->update(['unit_cost' => round($value / $quantity, 4), 'amount' => $return ? -$value : $value]);
                $total += $value;
            }

            if ($total > 0) {
                $cc = $project->cost_center_id;
                $pid = $project->id;
                $this->posting->post([
                    'date' => $data['date'],
                    'branch_id' => $project->branch_id,
                    'reference' => $project->code,
                    'description' => ($return ? 'مرتجع مواد من مشروع ' : 'صرف مواد لمشروع ').$project->code,
                    'source' => $project,
                    'lines' => $return
                        ? [['role' => 'inventory', 'debit' => round($total, 2)], ['role' => 'project_costs', 'credit' => round($total, 2), 'cost_center_id' => $cc, 'project_id' => $pid]]
                        : [['role' => 'project_costs', 'debit' => round($total, 2), 'cost_center_id' => $cc, 'project_id' => $pid], ['role' => 'inventory', 'credit' => round($total, 2)]],
                ]);
            }

            return round($total, 2);
        });
    }

    /**
     * Labour, equipment or other direct cost charged to the project.
     */
    /** A closed project takes no new documents. */
    /** Billing, advances, retention and change orders belong to a contract with a client. */
    public function assertHasClient(Project $project): void
    {
        if ($project->isInternal()) {
            throw ValidationException::withMessages(['project' => 'هذا مشروع داخلي بلا عميل: تُحمَّل عليه التكاليف فقط، ولا مستخلصات ولا دفعات مقدمة ولا أوامر تغيير عليه.']);
        }
    }

    /**
     * Why a project cannot be deleted, or null when it carries nothing yet. Only a project with no document and no
     * ledger line goes to the recycle bin; anything else is closed, and its documents are cancelled one by one.
     */
    public function deletionBlocker(Project $project): ?string
    {
        $found = [];
        if (ProgressBilling::where('project_id', $project->id)->where('status', '!=', 'draft')->exists()) {
            $found[] = 'مستخلصات';
        }
        foreach ([
            'project_advances' => 'دفعات مقدمة', 'project_costs' => 'تكاليف', 'subcontracts' => 'عقود باطن', 'project_timesheets' => 'جداول زمنية',
            'project_material_requests' => 'طلبات مواد', 'letters_of_guarantee' => 'خطابات ضمان', 'invoices' => 'فواتير مبيعات', 'purchase_invoices' => 'فواتير مشتريات',
            'purchase_orders' => 'أوامر شراء', 'purchase_requests' => 'طلبات شراء', 'payment_requests' => 'طلبات صرف', 'expenses' => 'مصروفات', 'revenues' => 'إيرادات',
            'equipment_rentals' => 'تأجير معدات', 'equipment_rental_contracts' => 'عقود تأجير معدات', 'work_orders' => 'أوامر عمل', 'contracts' => 'عقود', 'support_tickets' => 'تذاكر دعم',
        ] as $table => $label) {
            if (Schema::hasColumn($table, 'project_id') && DB::table($table)->where('project_id', $project->id)->exists()) {
                $found[] = $label;
            }
        }
        $ledger = DB::table('journal_entry_lines')->where(fn ($q) => $q->where('project_id', $project->id)
            ->when($project->cost_center_id, fn ($q) => $q->orWhere('cost_center_id', $project->cost_center_id)))->exists();
        if ($ledger && ! $found) {
            $found[] = 'قيود محاسبية';
        }

        return $found
            ? 'لا يُحذف مشروع عليه '.implode('، ', array_slice($found, 0, 4)).(count($found) > 4 ? ' وغيرها' : '').'؛ أغلق المشروع بدل حذفه.'
            : null;
    }

    public function assertNotClosed(Project $project): void
    {
        if ($project->status === 'closed') {
            throw ValidationException::withMessages(['project' => 'المشروع مغلق؛ أعد فتحه أولاً لتسجيل مستندات جديدة عليه.']);
        }
    }

    public function recordCost(Project $project, array $data): ProjectCost
    {
        $this->assertNotClosed($project);

        return DB::transaction(function () use ($project, $data) {
            $amount = round((float) $data['amount'], 2);
            $vat = round((float) ($data['vat_amount'] ?? 0), 2);
            $paidFrom = $data['paid_from'] ?? 'accrued';

            $cost = ProjectCost::create([
                'project_id' => $project->id,
                'boq_item_id' => $data['boq_item_id'] ?? null,
                'category' => $data['category'],
                'source' => 'direct',
                'reference' => $data['reference'] ?? null,
                'date' => $data['date'],
                'description' => $data['description'],
                'fixed_asset_id' => $data['fixed_asset_id'] ?? null,
                'quantity' => (float) ($data['quantity'] ?? 0),
                'unit_cost' => (float) ($data['unit_cost'] ?? 0),
                'amount' => $amount,
                'vat_amount' => $vat, // kept on the cost: the VAT return is built from documents
                'paid_from' => $paidFrom,
                'supplier_id' => $data['supplier_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $credit = match ($paidFrom) {
                'payables' => ['role' => 'payables', 'party_type' => 'supplier', 'party_id' => $data['supplier_id']],
                'accrued' => ['role' => 'accrued_expenses'],
                default => ['account_id' => $this->poster->cashAccount($data['bank_account_id'] ?? null, $paidFrom)],
            };

            $this->posting->post([
                'date' => $data['date'],
                'reference' => $data['reference'] ?? $project->code,
                'description' => "تكلفة مشروع {$project->code}: {$data['description']}",
                'source' => $cost,
                'branch_id' => $project->branch_id,
                'lines' => array_values(array_filter([
                    ['role' => 'project_costs', 'debit' => $amount, 'cost_center_id' => $project->cost_center_id, 'project_id' => $project->id],
                    $vat > 0 ? ['role' => 'vat_input', 'debit' => $vat] : null,
                    $credit + ['credit' => round($amount + $vat, 2)],
                ])),
            ]);

            if ($paidFrom === 'payables') {
                // Bought on credit: the supplier's bill, to be paid and aged like any other.
                $bill = $this->supplierBill($project, (int) $data['supplier_id'], $data['date'], $data['description'], $amount, $amount > 0 ? round($vat / $amount * 100, 2) : 0, $vat,
                    round($amount + $vat, 2), $data['reference'] ?? null, "تكلفة مشروع {$project->code}");
                $cost->update(['purchase_invoice_id' => $bill->id]);
                Supplier::whereKey($data['supplier_id'])->increment('current_balance', round($amount + $vat, 2));
            }

            return $cost;
        });
    }

    /** The record a retention release or a subcontractor advance hangs on (so it can be listed and cancelled). */
    protected function event(int $projectId, ?int $subcontractId, string $kind, string $date, float $amount, int $entryId, array $allocations = []): void
    {
        ProjectFinanceEvent::create(['project_id' => $projectId, 'subcontract_id' => $subcontractId, 'kind' => $kind, 'date' => $date, 'amount' => $amount, 'journal_entry_id' => $entryId, 'allocations' => $allocations ?: null, 'created_by' => auth()->id()]);
    }

    /**
     * A supplier bill for something the project module posted itself (a subcontractor certificate, a cost on credit):
     * the document supplier payments are allocated to and the aging reads. It moves no stock and has no entry of its
     * own — the certificate's / cost's entry is its entry — and it is changed only through that document.
     *
     * @param  float  $remaining  what is payable now (less than the total when an advance is recovered or retention held)
     */
    protected function supplierBill(Project $project, int $supplierId, string $date, string $item, float $net, float $vatRate, float $vat, float $remaining, ?string $supplierReference, string $notes): PurchaseInvoice
    {
        $total = round($net + $vat, 2);
        $bill = PurchaseInvoice::create([
            'supplier_id' => $supplierId,
            'branch_id' => $project->branch_id,
            'cost_center_id' => $project->cost_center_id,
            'project_id' => $project->id,
            'source' => 'project',
            'invoice_number' => $this->numbers->next('purchase_invoice', Carbon::parse($date)),
            'supplier_invoice_number' => $supplierReference,
            'invoice_date' => $date,
            'due_date' => $date,
            'payment_method' => 'credit',
            'payment_status' => $remaining > 0.004 ? 'unpaid' : 'paid',
            'subtotal' => $net,
            'discount' => 0,
            'tax_rate' => $vatRate,
            'tax_amount' => $vat,
            'total' => $total,
            'paid_amount' => 0,
            'remaining_amount' => round($remaining, 2),
            'notes' => $notes,
            'exchange_rate' => 1,
        ]);
        $bill->items()->create(['item_name' => mb_substr($item, 0, 250), 'quantity' => 1, 'unit_price' => $net, 'discount' => 0, 'tax_rate' => $vatRate, 'tax_amount' => $vat, 'total' => $total]);

        return $bill;
    }

    /** Average cost at which this product was issued to the project. */
    protected function issuedUnitCost(Project $project, Product $product): float
    {
        $row = ProjectCost::where('project_id', $project->id)->where('product_id', $product->id)->where('source', 'material_issue')
            ->selectRaw('SUM(quantity) q, SUM(amount) a')->first();

        return $row && (float) $row->q > 0 ? round((float) $row->a / (float) $row->q, 4) : (float) $product->average_cost;
    }
}
