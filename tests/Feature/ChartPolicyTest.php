<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\ChartPolicy;
use App\Services\Accounting\PostingService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Level rules of the chart: group accounts take no posting, and two optional settings (strict leaves, minimum level). */
class ChartPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-06-15 10:00:00');
        $this->company = Company::factory()->create(['currency' => 'SAR', 'country_code' => 'SA']);
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->actingAs($this->userWithRole($this->company));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    protected function account(string $code, ?Account $parent, bool $group = false): Account
    {
        return Account::create(['code' => $code, 'name_ar' => 'حساب '.$code, 'type' => 'expense', 'nature' => 'debit', 'parent_id' => $parent?->id, 'is_parent' => $group, 'is_active' => true, 'balance' => 0]);
    }

    protected function payload(string $code, ?Account $parent, bool $group = false): array
    {
        return ['code' => $code, 'name_ar' => 'حساب '.$code, 'type' => 'expense', 'nature' => 'debit', 'parent_id' => $parent?->id, 'is_parent' => $group];
    }

    protected function postTo(Account $account, string $type = 'system'): void
    {
        app(PostingService::class)->post(['date' => '2026-06-10', 'description' => 'قيد', 'entry_type' => $type,
            'lines' => [['account_id' => $account->id, 'debit' => 10], ['role' => 'default_cash', 'credit' => 10]]]);
    }

    public function test_a_group_account_takes_no_posting_whatever_the_settings(): void
    {
        $group = $this->account('9700', null, true);
        $this->expectException(AccountingException::class);
        $this->postTo($group);
    }

    public function test_strict_leaves_refuse_sub_accounts_under_a_posting_account(): void
    {
        $root = $this->account('97', null, true);
        $leaf = $this->account('9701', $root);

        // Off: a posting account with no movements becomes a group under its first child, as before.
        $this->post(route('accounting.accounts.store'), $this->payload('970101', $leaf))->assertSessionHasNoErrors();
        $this->assertTrue((bool) $leaf->fresh()->is_parent);

        app(ChartPolicy::class)->set(true, null, $this->company->id);
        $other = $this->account('9702', $root);
        $this->post(route('accounting.accounts.store'), $this->payload('970201', $other))->assertSessionHasErrors('parent_id');
        $this->assertFalse((bool) $other->fresh()->is_parent);
        $this->assertNull(Account::where('code', '970201')->first());
    }

    public function test_the_minimum_level_holds_for_new_accounts_and_for_every_posting(): void
    {
        $root = $this->account('97', null, true);
        $shallow = $this->account('9701', $root);          // level 2
        $group = $this->account('9702', $root, true);      // level 2
        $deep = $this->account('970201', $group);          // level 3
        $this->postTo($shallow);                           // allowed while the rule is off

        app(ChartPolicy::class)->set(false, 3, $this->company->id);

        // A new posting account at level 2 is refused; a group there, and a posting account at level 3, are fine.
        $this->post(route('accounting.accounts.store'), $this->payload('9704', $root, true))->assertSessionHasNoErrors();
        $this->post(route('accounting.accounts.store'), $this->payload('970202', $group))->assertSessionHasNoErrors();
        $this->post(route('accounting.accounts.store'), $this->payload('9703', $root))->assertSessionHasErrors('parent_id');

        $this->postTo($deep);
        $before = (float) $shallow->fresh()->balance;
        try {
            $this->postTo($shallow);
            $this->fail('A posting above the minimum level went through.');
        } catch (AccountingException $e) {
            $this->assertStringContainsString('9701', $e->getMessage());
        }
        // What was posted before the rule stays as it is.
        $this->assertSame($before, (float) $shallow->fresh()->balance);

        // A manual entry from the screen is refused the same way.
        $this->post(route('accounting.journals.store'), ['date' => '2026-06-10', 'description' => 'يدوي', 'save_as' => 'posted', 'lines' => [
            ['account_id' => $shallow->id, 'debit' => 5, 'credit' => 0],
            ['account_id' => $deep->id, 'debit' => 0, 'credit' => 5],
        ]])->assertSessionHasErrors();
    }

    public function test_the_setting_is_refused_while_it_would_lock_accounts_the_system_posts_to(): void
    {
        $chart = app(ChartPolicy::class);
        $this->assertNotEmpty($chart->systemAccountsAbove(10, $this->company->id));

        $this->put(route('accounting.mappings.chart-policy'), ['strict_leaves' => true, 'min_posting_level' => null])->assertSessionHasNoErrors();
        $this->assertSame(['strict_leaves' => true, 'min_posting_level' => null], $chart->settings($this->company->id));

        // The deepest level that locks nothing can be saved.
        $levels = $chart->levels($this->company->id);
        $roles = array_filter(app(AccountMap::class)->all($this->company->id));
        $min = min(array_map(fn ($id) => $levels[(int) $id], $roles));
        if ($min > 1) {
            $this->put(route('accounting.mappings.chart-policy'), ['strict_leaves' => false, 'min_posting_level' => $min])->assertSessionHasNoErrors();
            $this->assertSame($min, $chart->minPostingLevel($this->company->id));
        }

        $saved = $chart->settings($this->company->id);
        $this->put(route('accounting.mappings.chart-policy'), ['strict_leaves' => true, 'min_posting_level' => 10])->assertSessionHasErrors('min_posting_level');
        $this->assertSame($saved, $chart->settings($this->company->id));
    }

    public function test_old_data_that_breaks_the_rules_is_listed_and_never_changed(): void
    {
        $root = $this->account('97', null, true);
        $leaf = $this->account('9701', $root);
        $under = $this->account('970101', $leaf);          // a child under a posting account (older data)
        $this->postTo($under);
        $group = $this->account('9705', $root);
        $this->postTo($group);
        $group->update(['is_parent' => true]);             // a group that still holds direct postings

        app(ChartPolicy::class)->set(true, 3, $this->company->id);
        $rows = collect(app(ChartPolicy::class)->conflicts($this->company->id))->groupBy('code');

        $this->assertStringContainsString('حسابات تحته', $rows['9701'][0]['problem']);
        $this->assertStringContainsString('حركات مباشرة', $rows['9705'][0]['problem']);
        $this->assertSame(1, $rows['9705'][0]['lines']);
        $this->assertFalse($rows->has('970101'));
        $this->assertFalse((bool) $leaf->fresh()->is_parent);

        $this->get(route('accounting.controls.show', 'chart-conflicts'))->assertOk();
    }
}
