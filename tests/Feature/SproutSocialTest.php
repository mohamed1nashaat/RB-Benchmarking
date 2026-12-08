<?php

namespace Tests\Feature;

use App\Models\SproutPost;
use App\Models\SproutProfile;
use App\Models\SproutProfileDay;
use App\Models\Tenant;
use App\Services\SproutSocial\SocialReport;
use App\Services\SproutSocial\SproutSocialSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SproutSocialTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sprout' => ['token' => 'test-token', 'customer_id' => 99, 'base_url' => 'https://sprout.test/v1']]);
    }

    public function test_sync_stores_profiles_days_and_posts_and_links_new_profiles_by_group(): void
    {
        $t = Tenant::factory()->create();
        SproutProfile::create(['customer_profile_id' => 1, 'network_type' => 'facebook', 'group_ids' => [500], 'tenant_id' => $t->id]);
        Http::fake([
            'sprout.test/v1/99/metadata/customer/groups' => Http::response(['data' => [['group_id' => 1, 'name' => 'All Accounts'], ['group_id' => 500, 'name' => 'Client']]]),
            'sprout.test/v1/99/metadata/customer' => Http::response(['data' => [
                ['customer_profile_id' => 1, 'network_type' => 'facebook', 'name' => 'Client FB', 'groups' => [1, 500]],
                ['customer_profile_id' => 2, 'network_type' => 'fb_instagram_account', 'name' => 'Client IG', 'native_name' => 'client', 'groups' => [1, 500]],
                ['customer_profile_id' => 3, 'network_type' => 'twitter', 'name' => 'Other', 'groups' => [1]],
            ]]),
            'sprout.test/v1/99/analytics/profiles' => Http::sequence()
                ->push(['data' => [['dimensions' => ['customer_profile_id' => 2, 'reporting_period.by(day)' => '2026-11-01'], 'metrics' => ['lifetime_snapshot.followers_count' => 1000, 'impressions' => 500, 'engagements' => 25, 'video_views' => null]]], 'paging' => ['current_page' => 1, 'total_pages' => 2]])
                ->push(['data' => [['dimensions' => ['customer_profile_id' => 2, 'reporting_period.by(day)' => '2026-11-02'], 'metrics' => ['lifetime_snapshot.followers_count' => 1010, 'impressions' => 700, 'engagements' => 35]]], 'paging' => ['current_page' => 2, 'total_pages' => 2]]),
            'sprout.test/v1/99/analytics/posts' => Http::response(['data' => [['guid' => 'igmed:1', 'customer_profile_id' => '2', 'created_time' => '2026-11-02T10:00:00Z', 'post_type' => 'INSTAGRAM_REEL', 'text' => 'Hello', 'perma_link' => 'https://instagram.com/p/1', 'metrics' => ['lifetime.impressions' => 900, 'lifetime.engagements' => 90]]], 'paging' => ['current_page' => 1, 'total_pages' => 1]]),
        ]);
        $sync = app(SproutSocialSync::class);

        $this->assertSame(3, $sync->syncProfiles());
        // The new Instagram profile shares the linked Facebook's group; "All Accounts" links nothing.
        $this->assertSame($t->id, SproutProfile::where('customer_profile_id', 2)->value('tenant_id'));
        $this->assertNull(SproutProfile::where('customer_profile_id', 3)->value('tenant_id'));
        $this->assertSame([500], SproutProfile::where('customer_profile_id', 2)->first()->group_ids);

        $this->assertSame(2, $sync->syncDays('2026-11-01', '2026-11-02', [2]));
        $day = SproutProfileDay::where('customer_profile_id', 2)->where('date', '2026-11-01')->first();
        $this->assertSame([1000, 500, 25, null], [$day->followers, $day->impressions, $day->engagements, $day->video_views]);
        $this->assertSame(1, $sync->syncPosts('2026-11-01', '2026-11-02', [2]));
        $this->assertSame(1, $sync->syncPosts('2026-11-01', '2026-11-02', [2]));   // updated, not duplicated
        $this->assertSame(1, SproutPost::count());
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer test-token'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/analytics/profiles') && in_array('reporting_period.in(2026-11-01...2026-11-02)', $r['filters'], true));
    }

    public function test_ranges_over_a_year_are_split(): void
    {
        $this->assertSame([['2025-01-01', '2025-12-30'], ['2025-12-31', '2026-02-01']], SproutSocialSync::slices('2025-01-01', '2026-02-01', 364));
    }

    public function test_report_totals_compare_with_the_previous_period_and_leave_x_out_of_impressions(): void
    {
        $day = fn ($id, $date, $f, $imp, $eng, $posts = 0, $paid = null) => ['id' => $id, 'date' => $date, 'followers' => $f, 'net_follower_growth' => 1, 'impressions' => $imp, 'impressions_paid' => $paid, 'engagements' => $eng,
            'reactions' => null, 'comments' => null, 'shares' => null, 'link_clicks' => null, 'video_views' => null, 'posts_sent' => $posts];
        $r = SocialReport::build([
            'from' => '2026-11-03', 'to' => '2026-11-04',
            'profiles' => [['id' => 1, 'network' => 'fb_instagram_account', 'name' => 'IG', 'handle' => 'ig', 'link' => null], ['id' => 2, 'network' => 'twitter', 'name' => 'X', 'handle' => 'x', 'link' => null]],
            'days' => [
                $day(1, '2026-11-01', 90, 100, 5), $day(1, '2026-11-02', 95, 100, 5),            // previous period
                $day(1, '2026-11-03', 100, 300, 15, 1, 100), $day(1, '2026-11-04', 110, 100, 5),
                $day(2, '2026-11-03', 40, null, 4), $day(2, '2026-11-04', 50, null, 6, 2),
            ],
            'posts' => [['id' => 1, 'created' => '2026-11-03T10:00:00Z', 'type' => 'INSTAGRAM_REEL', 'text' => 'a', 'link' => 'https://x', 'impressions' => 200, 'engagements' => 20, 'reactions' => null, 'comments' => null, 'shares' => null, 'link_clicks' => null, 'video_views' => 150]],
        ]);

        $this->assertSame('2026-11-01', $r['prevFrom']);
        $this->assertSame(160, $r['kpis']['followers']);        // 110 + 50, each profile's last count
        $this->assertSame(400, $r['kpis']['impressions']);
        $this->assertSame(30, $r['kpis']['engagements']);
        $this->assertEqualsWithDelta(20 / 400, $r['kpis']['rate'], 1e-9);   // X has no impressions, so its engagements stay out
        $this->assertEqualsWithDelta(1.0, $r['change']['impressions'], 1e-9);   // 400 vs 200
        $this->assertSame(['X'], $r['noImpressions']);
        $this->assertEqualsWithDelta(0.25, $r['kpis']['paidShare'], 1e-9);   // 100 paid of 400
        $this->assertSame(3, $r['kpis']['posts_sent']);
        $this->assertSame(['Instagram', 'X'], array_column($r['byNetwork'], 'label'));
        $this->assertEqualsWithDelta(0.1, $r['topPosts'][0]['rate'], 1e-9);
        $this->assertCount(2, $r['daily']);
    }

    public function test_social_tab_renders_for_a_linked_client(): void
    {
        $t = Tenant::factory()->create(['name' => 'Client']);
        SproutProfile::create(['customer_profile_id' => 7, 'network_type' => 'tiktok', 'name' => 'Client TikTok', 'tenant_id' => $t->id]);
        SproutProfileDay::create(['customer_profile_id' => 7, 'date' => now()->subDays(2)->toDateString(), 'followers' => 1200, 'impressions' => 5000, 'engagements' => 250, 'posts_sent' => 1]);
        SproutPost::create(['guid' => 'tkt:1', 'customer_profile_id' => 7, 'created_time' => now()->subDays(2), 'text' => 'Top video', 'impressions' => 5000, 'engagements' => 250]);

        $social = SocialReport::forTenant($t->id, now()->subDays(29)->toDateString(), now()->subDay()->toDateString());
        $html = view('livewire.pages.client-dashboard.social-tab', [
            'activeTabIndex' => 4, 'social' => $social, 'socialPreset' => '30d', 'socialLinkOpen' => false, 'sproutProfiles' => [], 'sproutReady' => true,
            'clientId' => $t->id, 'dashboardData' => ['client' => ['name' => 'Client']],
        ])->render();

        $this->assertStringContainsString('data-testid="social-tab"', $html);
        $this->assertStringContainsString('1,200', $html);
        $this->assertStringContainsString('TikTok', $html);
        $this->assertStringContainsString('Top video', $html);
        $this->assertStringContainsString('5.00%', $html);
    }
}
