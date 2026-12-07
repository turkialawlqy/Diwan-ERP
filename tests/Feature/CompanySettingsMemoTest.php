<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A page reads company settings hundreds of times. With the cache in the database every read was a query
 * (745 of the 780 queries of an invoice list): the settings are now read from the store once per request.
 */
class CompanySettingsMemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_are_read_from_the_cache_store_once_per_request(): void
    {
        config(['cache.default' => 'database']);
        $company = Company::factory()->create();
        $company->setSetting('costing_method', 'fifo');
        $cacheReads = 0;
        DB::listen(function ($query) use (&$cacheReads) {
            $cacheReads += (int) (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'cache'));
        });

        for ($i = 0; $i < 200; $i++) {
            $this->assertSame('fifo', $company->setting('costing_method'));
            $this->assertSame('x', Company::find($company->id)->setting('missing', 'x')); // another instance of the company, the same copy
        }
        $this->assertLessThanOrEqual(2, $cacheReads); // the miss and its write, not one read per call (400 here)

        // A change is seen at once, in this request and by the next one.
        $company->setSetting('costing_method', 'average');
        $this->assertSame('average', $company->setting('costing_method'));
        $this->app->forgetScopedInstances();
        $this->assertSame('average', Company::find($company->id)->setting('costing_method'));
    }
}
