<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\MrpRun;
use App\Services\Manufacturing\MrpService;
use App\Services\TenantManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * A planning run worked out in the background: the page that asked for it returns at once and shows the
 * suggestions when the run is done. The run is claimed by its status, so a job delivered twice plans once.
 */
class RunMrp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public int $runId, public int $companyId) {}

    public function handle(TenantManager $tenants, MrpService $mrp): void
    {
        $run = MrpRun::withoutGlobalScopes()->where('company_id', $this->companyId)->find($this->runId);
        $company = Company::find($this->companyId);
        if (! $run || ! $company) {
            return;
        }
        try {
            $tenants->runAs($company, fn () => $mrp->execute($run));
        } catch (Throwable $e) {
            // The run itself says it failed and why; the page shows it.
            report($e);
        }
    }

    public function failed(Throwable $e): void
    {
        MrpRun::withoutGlobalScopes()->whereKey($this->runId)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);
    }
}
