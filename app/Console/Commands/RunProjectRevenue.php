<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Project;
use App\Services\Projects\ProjectWip;
use App\Services\TenantManager;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Month-end revenue recognition of the contracting projects: the contract asset / liability and the provision for
 * expected losses of every running project, for each company. A project already adjusted for the date is skipped.
 */
class RunProjectRevenue extends Command
{
    protected $signature = 'erp:project-revenue {--date= : Period end (default: end of last month)}';

    protected $description = 'Post the period-end revenue recognition and loss provision of every running project';

    public function handle(TenantManager $tenantManager, ProjectWip $wip): int
    {
        $date = ($this->option('date') ? Carbon::parse($this->option('date')) : now()->subMonthNoOverflow()->endOfMonth())->toDateString();

        Company::query()->where('status', '!=', 'suspended')->each(function (Company $company) use ($tenantManager, $wip, $date) {
            // One company that fails does not stop the companies after it.
            try {
                $result = $tenantManager->runAs($company, fn () => Project::exists() ? $wip->postAll($date) : null);
            } catch (\Throwable $e) {
                report($e);
                $this->error("{$company->name}: {$e->getMessage()}");

                return;
            }
            if ($result && ($result['posted'] || $result['failed'])) {
                $this->line("{$company->name}: {$result['posted']} posted, {$result['skipped']} without a difference");
                foreach ($result['failed'] as $failure) {
                    $this->error("{$company->name}: {$failure}");
                }
            }
        });

        return self::SUCCESS;
    }
}
