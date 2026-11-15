<?php

namespace App\Services;

use App\Models\AdCampaign;
use App\Models\Integration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Live Google Ads detail for one campaign, the way an agency reviews it:
 * impression share, budget and bidding, devices, time of day, search terms,
 * keywords with Quality Score, ad groups, ads, conversion actions and locations.
 *
 * Read-only GAQL queries against the Google Ads API. Each section is queried
 * on its own, so a section the campaign type does not support (e.g. keywords on
 * Performance Max) returns an error for that section only. Cached for 6 hours.
 */
class GoogleAdsInsightsService
{
    private const API = 'https://googleads.googleapis.com/v24';

    public const SECTIONS = ['overview', 'devices', 'hours', 'weekdays', 'search_terms', 'keywords', 'ad_groups', 'ads', 'conversions', 'locations', 'video'];

    private const PERF = 'metrics.impressions, metrics.clicks, metrics.cost_micros, metrics.conversions, metrics.conversions_value';

    public function __construct(private GoogleAdsService $googleAds) {}

    /** @return array<string, array{rows: array, error: ?string}> */
    public function forCampaign(AdCampaign $campaign, string $start, string $end, bool $fresh = false): array
    {
        // Bump the version whenever the queries change, so no stale result is served.
        $key = "gads:insights:v2:{$campaign->id}:{$start}:{$end}";
        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $data = $this->fetch($campaign, $start, $end);
        // Keep good results for 6 hours; anything with an unexpected query error only briefly,
        // so a fix or a temporary Google problem shows up again within minutes.
        $expected = ['Not available for this campaign type.', 'This Google Ads account is cancelled or not enabled, so Google no longer returns detail for it.', 'The connected Google login does not have access to this account.'];
        $unexpected = collect($data)->contains(fn ($section) => $section['error'] && ! in_array($section['error'], $expected, true));
        Cache::put($key, $data, $unexpected ? now()->addMinutes(10) : now()->addHours(6));

        return $data;
    }

    private function fetch(AdCampaign $campaign, string $start, string $end): array
    {
        $account = $campaign->adAccount;
        $integration = $account?->integration;
        if (! $integration || $integration->platform !== 'google') {
            return $this->allFailed('Not a Google Ads campaign.');
        }
        $token = $this->accessToken($integration);
        if (! $token) {
            return $this->allFailed('The Google connection has no valid token. Reconnect Google under Integrations.');
        }
        $developerToken = config('services.google_ads.developer_token');
        if (! $developerToken) {
            return $this->allFailed('Google Ads developer token is not configured.');
        }

        $customer = str_replace('-', '', (string) ($account->account_config['customer_id'] ?? $account->external_account_id));
        $login = isset($account->account_config['parent_manager_id']) ? str_replace('-', '', (string) $account->account_config['parent_manager_id']) : null;
        $headers = array_filter(['Authorization' => "Bearer {$token}", 'developer-token' => $developerToken, 'login-customer-id' => $login]);
        $cid = (int) $campaign->external_campaign_id;
        $range = "segments.date BETWEEN '{$start}' AND '{$end}'";
        $where = "campaign.id = {$cid} AND {$range}";

        $q = [
            'overview' => 'SELECT campaign.name, campaign.status, campaign.advertising_channel_type, campaign.bidding_strategy_type, campaign.start_date_time, campaign.end_date_time,
                campaign.target_cpa.target_cpa_micros, campaign.maximize_conversions.target_cpa_micros, campaign.target_roas.target_roas, campaign.maximize_conversion_value.target_roas,
                campaign_budget.amount_micros, campaign_budget.period,
                '.self::PERF.", metrics.all_conversions, metrics.view_through_conversions, metrics.interactions,
                metrics.search_impression_share, metrics.search_top_impression_share, metrics.search_absolute_top_impression_share,
                metrics.search_budget_lost_impression_share, metrics.search_rank_lost_impression_share
                FROM campaign WHERE {$where}",
            'devices' => 'SELECT segments.device, '.self::PERF." FROM campaign WHERE {$where}",
            'hours' => 'SELECT segments.hour, '.self::PERF." FROM campaign WHERE {$where}",
            'weekdays' => 'SELECT segments.day_of_week, '.self::PERF." FROM campaign WHERE {$where}",
            'search_terms' => 'SELECT search_term_view.search_term, search_term_view.status, ad_group.name, '.self::PERF."
                FROM search_term_view WHERE {$where} ORDER BY metrics.cost_micros DESC LIMIT 50",
            'keywords' => 'SELECT ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type, ad_group_criterion.status,
                ad_group_criterion.quality_info.quality_score, ad_group_criterion.quality_info.creative_quality_score,
                ad_group_criterion.quality_info.post_click_quality_score, ad_group_criterion.quality_info.search_predicted_ctr, ad_group.name, '.self::PERF."
                FROM keyword_view WHERE {$where} ORDER BY metrics.cost_micros DESC LIMIT 50",
            'ad_groups' => 'SELECT ad_group.name, ad_group.status, ad_group.type, '.self::PERF."
                FROM ad_group WHERE {$where} ORDER BY metrics.cost_micros DESC LIMIT 50",
            'ads' => 'SELECT ad_group_ad.ad.id, ad_group_ad.ad.type, ad_group_ad.ad.name, ad_group_ad.ad.final_urls, ad_group_ad.ad.responsive_search_ad.headlines,
                ad_group_ad.ad_strength, ad_group_ad.status, ad_group.name, '.self::PERF."
                FROM ad_group_ad WHERE {$where} ORDER BY metrics.cost_micros DESC LIMIT 25",
            'conversions' => "SELECT segments.conversion_action_name, segments.conversion_action_category, metrics.conversions, metrics.conversions_value, metrics.all_conversions
                FROM campaign WHERE {$where}",
            'video' => "SELECT campaign.advertising_channel_type, metrics.video_trueview_views, metrics.video_trueview_view_rate, metrics.trueview_average_cpv,
                metrics.video_quartile_p25_rate, metrics.video_quartile_p50_rate, metrics.video_quartile_p75_rate, metrics.video_quartile_p100_rate, metrics.impressions, metrics.cost_micros
                FROM campaign WHERE {$where}",
            'locations' => 'SELECT campaign.id, segments.geo_target_region, '.self::PERF." FROM geographic_view WHERE {$where} ORDER BY metrics.cost_micros DESC LIMIT 30",
        ];

        $out = [];
        foreach ($q as $section => $gaql) {
            try {
                $rows = $this->search($customer, $headers, preg_replace('/\s+/', ' ', $gaql));
                $out[$section] = ['rows' => $this->shape($section, $rows), 'error' => null];
            } catch (\Throwable $e) {
                $out[$section] = ['rows' => [], 'error' => $this->friendlyError($e->getMessage())];
            }
        }

        if (! empty($out['locations']['rows'])) {
            $out['locations']['rows'] = $this->nameLocations($customer, $headers, $out['locations']['rows']);
        }

        return $out;
    }

    private function search(string $customer, array $headers, string $gaql): array
    {
        $rows = [];
        $pageToken = null;
        do {
            $body = ['query' => $gaql] + ($pageToken ? ['pageToken' => $pageToken] : []);
            $res = Http::withHeaders($headers)->timeout(30)->post(self::API."/customers/{$customer}/googleAds:search", $body);
            if (! $res->successful()) {
                $err = $res->json('error.details.0.errors.0.message') ?? $res->json('error.message') ?? ('HTTP '.$res->status());
                throw new \RuntimeException($err);
            }
            $rows = array_merge($rows, $res->json('results') ?? []);
            $pageToken = $res->json('nextPageToken');
        } while ($pageToken && count($rows) < 2000);

        return $rows;
    }

    private function accessToken(Integration $integration): ?string
    {
        $cfg = (array) $integration->app_config;
        $expires = $cfg['expires_at'] ?? null;
        $expiresTs = is_numeric($expires) ? (int) $expires : ($expires ? strtotime($expires) : 0);
        if (! empty($cfg['access_token']) && $expiresTs > time() + 300) {
            return $cfg['access_token'];
        }
        if (empty($cfg['refresh_token'])) {
            return $cfg['access_token'] ?? null;
        }
        $new = $this->googleAds->refreshAccessToken($cfg['refresh_token']);
        if (! $new || empty($new['access_token'])) {
            Log::warning('Google insights: token refresh failed', ['integration_id' => $integration->id]);

            return null;
        }
        $cfg['access_token'] = $new['access_token'];
        $cfg['expires_at'] = time() + (int) ($new['expires_in'] ?? 3600);
        $integration->forceFill(['app_config' => $cfg])->save();

        return $cfg['access_token'];
    }

    /** Common performance fields plus the ratios an agency reads. */
    public static function perf(array $m): array
    {
        $imp = (int) ($m['impressions'] ?? 0);
        $clk = (int) ($m['clicks'] ?? 0);
        $cost = ((float) ($m['costMicros'] ?? 0)) / 1_000_000;
        $conv = (float) ($m['conversions'] ?? 0);
        $val = (float) ($m['conversionsValue'] ?? 0); // already in account currency

        return [
            'impressions' => $imp, 'clicks' => $clk, 'cost' => $cost, 'conversions' => $conv, 'value' => $val,
            'ctr' => $imp ? $clk / $imp * 100 : null,
            'cpc' => $clk ? $cost / $clk : null,
            'cvr' => $clk ? $conv / $clk * 100 : null,
            'cpa' => $conv ? $cost / $conv : null,
            'roas' => $cost ? $val / $cost : null,
        ];
    }

    private function shape(string $section, array $rows): array
    {
        $map = fn (callable $fn) => array_values(array_map($fn, $rows));

        return match ($section) {
            'overview' => $rows ? [$this->shapeOverview($rows[0])] : [],
            'devices' => $map(fn ($r) => ['label' => self::label($r['segments']['device'] ?? 'UNKNOWN')] + self::perf($r['metrics'] ?? [])),
            'hours' => collect($map(fn ($r) => ['hour' => (int) ($r['segments']['hour'] ?? 0)] + self::perf($r['metrics'] ?? [])))->sortBy('hour')->values()->all(),
            'weekdays' => collect($map(fn ($r) => ['label' => self::label($r['segments']['dayOfWeek'] ?? ''), 'order' => array_search($r['segments']['dayOfWeek'] ?? '', ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'], true)] + self::perf($r['metrics'] ?? [])))->sortBy('order')->values()->all(),
            'search_terms' => $map(fn ($r) => [
                'term' => $r['searchTermView']['searchTerm'] ?? '', 'status' => self::label($r['searchTermView']['status'] ?? ''),
                'ad_group' => $r['adGroup']['name'] ?? '',
            ] + self::perf($r['metrics'] ?? [])),
            'keywords' => $map(fn ($r) => [
                'keyword' => $r['adGroupCriterion']['keyword']['text'] ?? '',
                'match' => self::label($r['adGroupCriterion']['keyword']['matchType'] ?? ''),
                'status' => self::label($r['adGroupCriterion']['status'] ?? ''),
                'qs' => $r['adGroupCriterion']['qualityInfo']['qualityScore'] ?? null,
                'ad_relevance' => self::label($r['adGroupCriterion']['qualityInfo']['creativeQualityScore'] ?? ''),
                'landing_page' => self::label($r['adGroupCriterion']['qualityInfo']['postClickQualityScore'] ?? ''),
                'expected_ctr' => self::label($r['adGroupCriterion']['qualityInfo']['searchPredictedCtr'] ?? ''),
                'ad_group' => $r['adGroup']['name'] ?? '',
            ] + self::perf($r['metrics'] ?? [])),
            'ad_groups' => $map(fn ($r) => [
                'name' => $r['adGroup']['name'] ?? '', 'status' => self::label($r['adGroup']['status'] ?? ''), 'type' => self::label($r['adGroup']['type'] ?? ''),
            ] + self::perf($r['metrics'] ?? [])),
            'ads' => $map(fn ($r) => [
                'type' => self::label($r['adGroupAd']['ad']['type'] ?? ''),
                'headline' => collect($r['adGroupAd']['ad']['responsiveSearchAd']['headlines'] ?? [])->pluck('text')->take(3)->implode(' | ') ?: ($r['adGroupAd']['ad']['name'] ?? ('Ad '.($r['adGroupAd']['ad']['id'] ?? ''))),
                'url' => $r['adGroupAd']['ad']['finalUrls'][0] ?? null,
                'strength' => self::label($r['adGroupAd']['adStrength'] ?? ''),
                'status' => self::label($r['adGroupAd']['status'] ?? ''),
                'ad_group' => $r['adGroup']['name'] ?? '',
            ] + self::perf($r['metrics'] ?? [])),
            'conversions' => collect($map(fn ($r) => [
                'action' => $r['segments']['conversionActionName'] ?? 'Unknown',
                'category' => self::label($r['segments']['conversionActionCategory'] ?? ''),
                'conversions' => (float) ($r['metrics']['conversions'] ?? 0),
                'all_conversions' => (float) ($r['metrics']['allConversions'] ?? 0),
                'value' => (float) ($r['metrics']['conversionsValue'] ?? 0),
            ]))->sortByDesc('all_conversions')->values()->all(),
            'video' => array_values(array_filter($map(fn ($r) => ($r['campaign']['advertisingChannelType'] ?? '') === 'VIDEO' || ! empty($r['metrics']['videoTrueviewViews']) ? [
                'views' => (int) ($r['metrics']['videoTrueviewViews'] ?? 0),
                'view_rate' => isset($r['metrics']['videoTrueviewViewRate']) ? (float) $r['metrics']['videoTrueviewViewRate'] * 100 : null,
                'cpv' => isset($r['metrics']['trueviewAverageCpv']) ? (float) $r['metrics']['trueviewAverageCpv'] / 1_000_000 : null,
                'p25' => (float) ($r['metrics']['videoQuartileP25Rate'] ?? 0) * 100, 'p50' => (float) ($r['metrics']['videoQuartileP50Rate'] ?? 0) * 100,
                'p75' => (float) ($r['metrics']['videoQuartileP75Rate'] ?? 0) * 100, 'p100' => (float) ($r['metrics']['videoQuartileP100Rate'] ?? 0) * 100,
                'impressions' => (int) ($r['metrics']['impressions'] ?? 0), 'cost' => ((float) ($r['metrics']['costMicros'] ?? 0)) / 1_000_000,
            ] : null))),
            'locations' => $map(fn ($r) => ['geo' => $r['segments']['geoTargetRegion'] ?? null, 'label' => $r['segments']['geoTargetRegion'] ?? 'Unknown'] + self::perf($r['metrics'] ?? [])),
            default => [],
        };
    }

    private function shapeOverview(array $r): array
    {
        $c = $r['campaign'] ?? [];
        $m = $r['metrics'] ?? [];
        $share = fn ($k) => isset($m[$k]) ? (float) $m[$k] * 100 : null;
        $targetCpa = $c['targetCpa']['targetCpaMicros'] ?? $c['maximizeConversions']['targetCpaMicros'] ?? null;
        $targetRoas = $c['targetRoas']['targetRoas'] ?? $c['maximizeConversionValue']['targetRoas'] ?? null;

        return [
            'status' => self::label($c['status'] ?? ''),
            'channel' => self::label($c['advertisingChannelType'] ?? ''),
            'bidding' => self::label($c['biddingStrategyType'] ?? ''),
            'target_cpa' => $targetCpa ? $targetCpa / 1_000_000 : null,
            'target_roas' => $targetRoas ? (float) $targetRoas : null,
            'budget' => isset($r['campaignBudget']['amountMicros']) ? $r['campaignBudget']['amountMicros'] / 1_000_000 : null,
            'budget_period' => self::label($r['campaignBudget']['period'] ?? ''),
            'start' => isset($c['startDateTime']) ? substr($c['startDateTime'], 0, 10) : null,
            'end' => isset($c['endDateTime']) ? substr($c['endDateTime'], 0, 10) : null,
            'all_conversions' => (float) ($m['allConversions'] ?? 0),
            'view_through' => (int) ($m['viewThroughConversions'] ?? 0),
            'impression_share' => $share('searchImpressionShare'),
            'top_share' => $share('searchTopImpressionShare'),
            'abs_top_share' => $share('searchAbsoluteTopImpressionShare'),
            'lost_budget' => $share('searchBudgetLostImpressionShare'),
            'lost_rank' => $share('searchRankLostImpressionShare'),
        ] + self::perf($m);
    }

    private function nameLocations(string $customer, array $headers, array $rows): array
    {
        $names = collect($rows)->pluck('geo')->filter()->unique()->values();
        if ($names->isEmpty()) {
            return $rows;
        }
        try {
            $list = $names->map(fn ($n) => "'{$n}'")->implode(', ');
            $found = $this->search($customer, $headers, "SELECT geo_target_constant.resource_name, geo_target_constant.name, geo_target_constant.country_code FROM geo_target_constant WHERE geo_target_constant.resource_name IN ({$list})");
            $byName = collect($found)->mapWithKeys(fn ($r) => [$r['geoTargetConstant']['resourceName'] => trim(($r['geoTargetConstant']['name'] ?? '').' '.(isset($r['geoTargetConstant']['countryCode']) ? '('.$r['geoTargetConstant']['countryCode'].')' : ''))]);
            foreach ($rows as &$row) {
                $row['label'] = $byName[$row['geo']] ?? $row['label'];
            }
        } catch (\Throwable) {
        }

        return $rows;
    }

    public static function label(string $enum): string
    {
        $enum = trim($enum);
        if ($enum === '' || in_array($enum, ['UNSPECIFIED', 'UNKNOWN'], true)) {
            return '—';
        }

        return ucfirst(strtolower(str_replace('_', ' ', $enum)));
    }

    private function friendlyError(string $message): string
    {
        return match (true) {
            str_contains($message, 'CUSTOMER_NOT_ENABLED') || str_contains($message, 'not yet enabled or has been deactivated') => 'This Google Ads account is cancelled or not enabled, so Google no longer returns detail for it.',
            str_contains($message, 'PERMISSION_DENIED') || str_contains($message, "doesn't have permission") => 'The connected Google login does not have access to this account.',
            str_contains($message, 'PROHIBITED_') || str_contains($message, 'cannot be selected with') || str_contains($message, 'is not compatible') => 'Not available for this campaign type.',
            default => mb_substr($message, 0, 200),
        };
    }

    private function allFailed(string $message): array
    {
        return array_fill_keys(self::SECTIONS, ['rows' => [], 'error' => $message]);
    }
}
