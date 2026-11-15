<?php

namespace Tests\Feature;

use App\Models\AdAccount;
use App\Models\AdMetric;
use App\Models\Integration;
use App\Models\Tenant;
use App\Services\CalculatorForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalculatorForecastServiceTest extends TestCase
{
    use RefreshDatabase;

    /** One account per CPL: spend 1,000 SAR, `leads` leads, 10 leads per 100 clicks, 1% CTR. */
    private function seedAccounts(array $leadsPerAccount, string $industry = 'real_estate'): void
    {
        foreach ($leadsPerAccount as $i => $leads) {
            $tenant = Tenant::factory()->create();
            $int = Integration::factory()->create(['tenant_id' => $tenant->id, 'platform' => 'facebook']);
            $acc = AdAccount::factory()->create(['tenant_id' => $tenant->id, 'integration_id' => $int->id, 'industry' => $industry, 'currency' => 'SAR']);
            AdMetric::factory()->create([
                'ad_account_id' => $acc->id, 'date' => now()->subDays(10)->toDateString(), 'platform' => 'facebook',
                'spend' => 1000, 'clicks' => $leads * 10, 'impressions' => $leads * 1000, 'leads' => $leads, 'conversions' => $leads,
                'blended_leads' => 0, 'instant_leads' => 0,
            ]);
        }
    }

    public function test_likely_is_the_median_and_the_funnel_is_consistent(): void
    {
        // CPLs: 1000/50=20, 1000/40=25, 1000/25=40, 1000/20=50, 1000/100=10 → median 25
        $this->seedAccounts([50, 40, 25, 20, 100]);
        $r = app(CalculatorForecastService::class)->requiredBudget(200, 'real_estate', 'leads');

        $this->assertEqualsWithDelta(200 * 25, $r['budget']['average'], 0.01);
        $this->assertEqualsWithDelta(200 * 20, $r['budget']['excellent'], 0.01); // 25th percentile
        $this->assertEqualsWithDelta(200 * 40, $r['budget']['poor'], 0.01);      // 75th percentile

        $likely = $r['predictions']['average'];
        $this->assertSame(200.0, $likely['primary_result']['value']);
        // Same accounts' pooled ratios: 10% of clicks become leads, 1% CTR.
        $this->assertSame(2000.0, $likely['clicks']['value']);
        $this->assertSame(200000.0, $likely['impressions']['value']);
        $this->assertSame(5, $r['benchmark_info']['data_points']);
        $this->assertSame('medium', $r['benchmark_info']['confidence']);
    }

    public function test_accounts_with_few_leads_do_not_count_and_no_data_is_an_error_not_a_guess(): void
    {
        $this->seedAccounts([5, 8]); // under 20 leads each
        $this->expectExceptionMessage('Not enough data');
        app(CalculatorForecastService::class)->expectedResults(10000, 'real_estate', 'leads');
    }

    public function test_unsupported_objectives_say_so(): void
    {
        $this->seedAccounts([50, 40, 25]);
        $this->expectExceptionMessage('not available yet');
        app(CalculatorForecastService::class)->expectedResults(10000, 'real_estate', 'video_views');
    }
}
