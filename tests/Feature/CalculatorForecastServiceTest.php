<?php

namespace Tests\Feature;

use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdMetric;
use App\Models\Integration;
use App\Models\Tenant;
use App\Services\CalculatorForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalculatorForecastServiceTest extends TestCase
{
    use RefreshDatabase;

    private array $accounts = [];

    private function account(string $platform): AdAccount
    {
        if (! isset($this->accounts[$platform])) {
            $tenant = Tenant::factory()->create();
            $int = Integration::factory()->create(['tenant_id' => $tenant->id, 'platform' => $platform]);
            $this->accounts[$platform] = AdAccount::factory()->create(['tenant_id' => $tenant->id, 'integration_id' => $int->id, 'industry' => 'real_estate', 'currency' => 'SAR']);
        }

        return $this->accounts[$platform];
    }

    /** One campaign: SAR `spend`, `leads` leads, 10% of clicks become leads, 1% CTR. */
    private function campaign(string $platform, float $spend, int $leads, string $objective = 'leads', ?string $date = null, int $views = 0): void
    {
        $acc = $this->account($platform);
        $c = AdCampaign::factory()->create(['ad_account_id' => $acc->id, 'tenant_id' => $acc->tenant_id, 'objective' => $objective, 'status' => 'active']);
        AdMetric::factory()->create([
            'ad_account_id' => $acc->id, 'ad_campaign_id' => $c->id, 'date' => $date ?? now()->subDays(10)->toDateString(), 'platform' => $platform,
            'spend' => $spend, 'clicks' => $leads * 10, 'impressions' => $leads * 1000, 'leads' => $leads, 'conversions' => $leads,
            'blended_leads' => 0, 'instant_leads' => 0, 'video_views' => $views,
        ]);
    }

    public function test_likely_is_the_spend_weighted_median_of_lead_campaigns(): void
    {
        // CPLs 10, 20, 25, 40, 50 with equal spend → 25th = 20, median = 25, 75th = 40
        foreach ([100, 50, 40, 25, 20] as $leads) {
            $this->campaign('facebook', 1000, $leads);
        }
        $this->campaign('facebook', 5000, 20, 'awareness'); // incidental leads from an awareness campaign: left out

        $r = app(CalculatorForecastService::class)->requiredBudget(200, 'real_estate', 'leads');
        $this->assertEqualsWithDelta(200 * 25, $r['budget']['average'], 0.01);
        $this->assertEqualsWithDelta(200 * 20, $r['budget']['excellent'], 0.01);
        $this->assertEqualsWithDelta(200 * 40, $r['budget']['poor'], 0.01);
        $this->assertSame(5, $r['benchmark_info']['data_points']);
        $this->assertSame('not a lead campaign', collect($r['evidence'])->firstWhere('spend', 5000.0)['status']);

        $likely = $r['predictions']['average'];
        $this->assertSame(200.0, $likely['primary_result']['value']);
        $this->assertSame(2000.0, $likely['clicks']['value']);      // 10% of clicks become leads
        $this->assertSame(200000.0, $likely['impressions']['value']); // 1% CTR
    }

    public function test_platforms_are_forecast_separately_and_blended_by_spend(): void
    {
        foreach ([100, 50, 40, 25, 20] as $leads) {
            $this->campaign('facebook', 1000, $leads); // Meta median CPL 25, SAR 5,000 spent
        }
        $this->campaign('google', 5000, 500); // Google CPL 10, SAR 5,000 spent → 50/50 split

        $r = app(CalculatorForecastService::class)->requiredBudget(200, 'real_estate', 'leads');
        // results per SAR = 0.5 / 25 + 0.5 / 10 = 0.07 → 200 leads need SAR 2,857.14
        $this->assertEqualsWithDelta(200 / 0.07, $r['budget']['average'], 0.01);
        $byPlatform = collect($r['platform_breakdown'])->keyBy('platform');
        $this->assertEqualsWithDelta(0.5, $byPlatform['google']['share'], 1e-9);
        $this->assertEqualsWithDelta(200 * 10, $byPlatform['google']['alone_budget'], 0.01);
        $this->assertEqualsWithDelta(200 * 25, $byPlatform['facebook']['alone_budget'], 0.01);
    }

    public function test_no_lead_campaigns_is_an_error_not_a_guess(): void
    {
        $this->campaign('facebook', 1000, 5);           // too few leads
        $this->campaign('facebook', 5000, 80, 'awareness'); // not a lead campaign
        $this->expectExceptionMessage('Not enough data');
        app(CalculatorForecastService::class)->expectedResults(10000, 'real_estate', 'leads');
    }

    public function test_video_views_come_from_reach_and_engagement_campaigns(): void
    {
        $this->campaign('facebook', 1000, 50, 'awareness', null, 20000); // SAR 0.05 per view
        $this->campaign('facebook', 1000, 50, 'leads', null, 90000);     // lead campaign: its views are a side effect

        $r = app(CalculatorForecastService::class)->expectedResults(1000, 'real_estate', 'video_views');
        $this->assertSame(20000.0, $r['predictions']['average']['primary_result']['value']);
        $this->assertSame(1, $r['benchmark_info']['data_points']);
        $this->assertSame(50000.0, $r['predictions']['average']['impressions']['value']); // views ÷ view rate (20k of 50k impressions)
        $this->assertStringContainsString('3 seconds', implode(' ', $r['benchmark_info']['notes']));
    }

    public function test_engagement_uses_clicks_of_engagement_campaigns(): void
    {
        $this->campaign('facebook', 1000, 50, 'engagement'); // 500 clicks → SAR 2 per engagement
        $this->campaign('facebook', 1000, 50, 'awareness');  // not an engagement campaign

        $r = app(CalculatorForecastService::class)->expectedResults(1000, 'real_estate', 'engagement');
        $this->assertSame(500.0, $r['predictions']['average']['primary_result']['value']);
        $this->assertSame('Engagements', $r['predictions']['average']['primary_result']['label']);
        $this->assertSame(1, $r['benchmark_info']['data_points']);
        $this->assertStringContainsString('not synced', implode(' ', $r['disclaimers']));
    }

    public function test_looks_back_three_years_when_the_last_year_has_nothing(): void
    {
        $this->campaign('facebook', 1000, 50, 'leads', now()->subMonths(20)->toDateString()); // CPL 20, 20 months ago

        $r = app(CalculatorForecastService::class)->requiredBudget(100, 'real_estate', 'leads');
        $this->assertEqualsWithDelta(2000, $r['budget']['average'], 0.01);
        $this->assertSame('last 3 years', $r['benchmark_info']['window_label']);
        $this->assertStringContainsString('looks back 3 years', implode(' ', $r['disclaimers']));
    }
}
