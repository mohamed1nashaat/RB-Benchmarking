<?php

namespace Tests\Feature;

use App\Models\AiVisibilityMonth;
use App\Models\AiVisibilitySnapshot;
use App\Models\Integration;
use App\Models\Tenant;
use App\Services\GA4AnalyticsService;
use App\Services\SearchConsoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AiVisibilityGa4SyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_job_syncs_clients_with_ga4_through_the_connection_their_last_sync_used(): void
    {
        $agency = Tenant::factory()->create();
        $google = Integration::factory()->create(['tenant_id' => $agency->id, 'platform' => 'google', 'status' => 'active']);
        $synced = Tenant::factory()->create(['settings' => ['seo' => ['ga4_property_id' => '111', 'google_integration_id' => $google->id, 'ga4_conversion_events' => ['generate_lead', 'contact_whatsapp']]]]);
        $never = Tenant::factory()->create(['settings' => ['seo' => ['ga4_property_id' => '222']]]);   // never synced from the dashboard
        Tenant::factory()->create(['settings' => []]);                                                   // no GA4: skipped

        $ga4 = Mockery::mock(GA4AnalyticsService::class);
        $ga4->shouldReceive('useConversionEvents')->once()->with(['generate_lead', 'contact_whatsapp'])->andReturnSelf();
        $ga4->shouldReceive('getAiTrafficByMonth')->once()->with(Mockery::on(fn ($i) => $i->is($google)), '111', Mockery::any(), Mockery::any())
            ->andReturn(['2026-11' => ['total_sessions' => 8937, 'total_key_events' => 0, 'ai_sessions' => 0, 'ai_key_events' => 0, 'ai_revenue' => 0]]);
        $ga4->shouldReceive('getAiReportTables')->once()->andReturn(['channels_monthly' => ['2026-11' => ['Paid Search' => [8701, 0, 0]]]]);
        $this->app->instance(GA4AnalyticsService::class, $ga4);
        $this->app->instance(SearchConsoleService::class, Mockery::mock(SearchConsoleService::class));

        $this->artisan('ai:sync-ga4')
            ->expectsOutputToContain("Client {$synced->id}: 2 rows or tables updated")
            ->expectsOutputToContain("Client {$never->id}: no Google connection")
            ->assertSuccessful();

        $this->assertSame(8937, (int) AiVisibilityMonth::where('tenant_id', $synced->id)->where('month', '2026-11')->value('total_sessions'));
        $tables = AiVisibilitySnapshot::where('tenant_id', $synced->id)->value('report_tables');
        $this->assertSame(now()->toDateString(), $tables['live_sync']['to']);
        $this->assertSame([8701, 0, 0], $tables['channels_monthly']['2026-11']['Paid Search']);
        $this->assertSame(['generate_lead', 'contact_whatsapp'], $tables['live_sync']['conversion_events']);
    }

    public function test_chosen_events_replace_key_events_when_the_property_marks_none(): void
    {
        $sent = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$sent) {
            $body = $request->data();
            $sent[] = $body;
            $counts = $body['metrics'][0]['name'] === 'eventCount';

            return \Illuminate\Support\Facades\Http::response(['rows' => $counts
                ? [['dimensionValues' => [['value' => '20261201'], ['value' => 'Paid Search']], 'metricValues' => [['value' => '12']]]]
                : [
                    ['dimensionValues' => [['value' => '20261201'], ['value' => 'Paid Search']], 'metricValues' => [['value' => '300'], ['value' => '0'], ['value' => '0']]],
                    ['dimensionValues' => [['value' => '20261201'], ['value' => 'Direct']], 'metricValues' => [['value' => '5'], ['value' => '0'], ['value' => '0']]],
                ]]);
        });
        $ga4 = app(GA4AnalyticsService::class);
        $withConversions = new \ReflectionMethod($ga4, 'withConversions');
        $q = ['dimensions' => [['name' => 'date'], ['name' => 'sessionDefaultChannelGroup']], 'metrics' => [['name' => 'sessions'], ['name' => 'keyEvents'], ['name' => 'purchaseRevenue']],
            'dimensionFilter' => ['filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['value' => 'x']]]];
        $rows = [['20261201', 'Paid Search', '300', '0', '0'], ['20261201', 'Direct', '5', '0', '0']];

        $this->assertSame($rows, $withConversions->invoke($ga4, 'token', '111', $q, $rows));   // nothing chosen: key events stay
        $this->assertSame([], $sent);

        $ga4->useConversionEvents(['generate_lead', ' contact_whatsapp ', '']);
        $out = $withConversions->invoke($ga4, 'token', '111', $q, $rows);
        $this->assertSame([12, 0], [$out[0][3], $out[1][3]]);                                       // Paid Search had 12 leads, Direct none
        $this->assertSame(['generate_lead', 'contact_whatsapp'], $sent[0]['dimensionFilter']['andGroup']['expressions'][1]['filter']['inListFilter']['values']);
        $this->assertSame($q['dimensionFilter'], $sent[0]['dimensionFilter']['andGroup']['expressions'][0]);   // the AI-only filter is kept
    }
}
