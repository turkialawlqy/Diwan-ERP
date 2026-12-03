<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CostCenter;
use App\Services\Accounting\AccountingReports;
use App\Services\Accounting\SourceDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class GeneralLedgerController extends Controller
{
    public function index(Request $request, AccountingReports $reports): Response
    {
        $filters = $request->validate([
            'account_id' => 'nullable|tenant_exists:accounts,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'cost_center_id' => 'nullable|tenant_exists:cost_centers,id',
            'party_type' => 'nullable|in:customer,supplier,employee',
            'party_id' => 'nullable|integer',
            'children' => 'nullable|boolean',
        ]);

        $accounts = Account::where('is_parent', false)->orderBy('code')->get(['id', 'code', 'name_ar', 'nature']);
        // A cost centre with no account is the cost centre's statement: every account booked on it, debit and credit.
        $byCenter = ! empty($filters['cost_center_id']) && empty($filters['account_id']);
        $account = $byCenter ? null : (isset($filters['account_id']) ? Account::find($filters['account_id']) : $accounts->first());

        $from = Carbon::parse($filters['start_date'] ?? now()->startOfYear()->toDateString());
        $to = Carbon::parse($filters['end_date'] ?? now()->toDateString());

        $ledger = $account ? $reports->ledger(
            $account,
            $from,
            $to,
            $this->perPage($request, 50, 200),
            $filters['party_type'] ?? null,
            isset($filters['party_id']) ? (int) $filters['party_id'] : null,
            $filters['cost_center_id'] ?? null,
        ) : null;

        $costStatement = null;
        if ($byCenter) {
            $costStatement = $reports->costCenterStatement(CostCenter::findOrFail($filters['cost_center_id']), $from, $to, $this->perPage($request, 50, 200), (bool) ($filters['children'] ?? true));
            $sources = app(SourceDocument::class);
            $costStatement['lines']->getCollection()->transform(function ($line) use ($sources) {
                $line->source = $sources->describe($line->source_type, $line->source_id);

                return $line;
            });
        }

        if ($ledger) {
            $sources = app(SourceDocument::class);
            $ledger['lines']->getCollection()->transform(function ($line) use ($sources) {
                $line->source = $sources->describe($line->source_type, $line->source_id);

                return $line;
            });
        }

        return Inertia::render('Accounting/Ledger/Index', [
            'accounts' => $accounts,
            'selectedAccount' => $account?->only(['id', 'code', 'name_ar', 'nature', 'type']),
            'ledger' => $ledger,
            'costStatement' => $costStatement,
            'costCenters' => CostCenter::orderBy('code')->get(['id', 'code', 'name_ar']),
            'filters' => array_merge($filters, [
                'account_id' => $account?->id,
                'children' => (bool) ($filters['children'] ?? true),
                'start_date' => $from->toDateString(),
                'end_date' => $to->toDateString(),
            ]),
        ]);
    }
}
