<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Budget ↔ results forecasts for the calculator, built from your own campaigns.
 *
 * Method (last 12 months, or the last 3 years when the last 12 months has nothing usable; SAR):
 *  1. Every campaign in the industry (with the calculator's filters) is a candidate.
 *  2. It counts when it ran for the chosen objective (e.g. a lead campaign for a lead
 *     forecast) and produced enough results (e.g. 10+ leads). Unrealistically cheap
 *     values and per-platform statistical outliers (1.5 × IQR) are left out.
 *  3. Per platform: cost per result is the spend-weighted 25th / 50th / 75th percentile
 *     of those campaigns (bigger campaigns count more). Likely = median, best = 25th,
 *     worst = 75th, good = halfway between median and best.
 *  4. Platforms are blended by how you actually split spend between them, and each
 *     platform also gets its own forecast. Platforms differ by 10× in cost per lead,
 *     so one average across them would describe no real campaign.
 *  5. Clicks and impressions use each platform's real ratios from the same campaigns.
 *  6. Without enough data the forecast says so; nothing is invented.
 */
class CalculatorForecastService
{
    private const WINDOW_MONTHS = 12;

    /** Look-back when the last 12 months has no usable campaigns (e.g. objectives the agency rarely runs). */
    private const FALLBACK_MONTHS = 36;

    private const MIN_CAMPAIGN_SPEND = 300.0;

    /**
     * objective → [result field, min results per campaign, label, cost-per-result floor, campaign objectives that count (null = any)]
     */
    private const RESULTS = [
        'leads' => ['leads', 10, 'Leads', 5.0, ['leads', 'calls']],
        'messages' => ['leads', 10, 'Conversations', 5.0, ['leads', 'calls']],
        'calls' => ['leads', 10, 'Calls', 5.0, ['leads', 'calls']],
        'sales' => ['purchases', 5, 'Purchases', 5.0, ['sales']],
        'catalog_sales' => ['purchases', 5, 'Purchases', 5.0, ['sales']],
        'conversions' => ['conversions', 10, 'Conversions', 5.0, ['leads', 'sales', 'calls']],
        'app_installs' => ['installs', 10, 'App installs', 0.5, ['leads']],
        'app_events' => ['installs', 10, 'App actions', 0.5, ['leads']],
        'traffic' => ['clicks', 100, 'Website visits', 0.10, null],
        'link_clicks' => ['clicks', 100, 'Link clicks', 0.10, null],
        // No platform sends likes/comments/shares yet, so engagement is measured as clicks and swipe-ups on engagement campaigns.
        'engagement' => ['clicks', 100, 'Engagements', 0.02, ['engagement']],
        'page_likes' => ['clicks', 100, 'Engagements', 0.02, ['engagement']],
        'awareness' => ['impressions', 10000, 'Impressions', 0.0005, null],
        'reach' => ['impressions', 10000, 'Impressions', 0.0005, null],
        'impressions' => ['impressions', 10000, 'Impressions', 0.0005, null],
    ];

    private const SCENARIOS = ['poor', 'average', 'good', 'excellent'];

    public function __construct(private BenchmarkService $benchmarks, private CurrencyConversionService $currency)
    {
    }

    public static function supports(string $objective): bool
    {
        return isset(self::RESULTS[$objective]);
    }

    public function expectedResults(float $spend, string $industry, string $objective, array $filters = []): array
    {
        $model = $this->model($industry, $objective, $filters);
        $predictions = [];
        foreach (self::SCENARIOS as $s) {
            $predictions[$s] = $this->scenario($spend, $s, $model);
        }

        return $this->envelope($spend, $industry, $objective, $filters, $model, $predictions, null);
    }

    public function requiredBudget(float $target, string $industry, string $objective, array $filters = []): array
    {
        $model = $this->model($industry, $objective, $filters);
        $budgets = [];
        foreach (self::SCENARIOS as $s) {
            $yield = $this->resultsPerSar($s, $model);
            $budgets[$s] = $yield > 0 ? $target / $yield : null;
        }
        $spend = $budgets['average'];
        if (! $spend) {
            throw new \RuntimeException('Not enough data to calculate a budget for this target.');
        }
        $predictions = [];
        foreach (self::SCENARIOS as $s) {
            $predictions[$s] = $this->scenario($spend, $s, $model);
        }
        $result = $this->envelope($spend, $industry, $objective, $filters, $model, $predictions, $target);
        $result['input']['mode'] = 'target_to_budget';
        $result['input']['target'] = $target;
        $result['budget'] = ['recommended' => $spend] + $budgets;
        $result['disclaimers'][] = 'The recommended budget uses each platform\'s median cost per result, split the way you have spent across platforms; the range uses the 25th and 75th percentiles.';

        return $result;
    }

    /** Load campaigns, decide which count, and build per-platform cost distributions and ratios. */
    private function model(string $industry, string $objective, array $filters, int $months = self::WINDOW_MONTHS): array
    {
        if ($objective === 'video_views') {
            // The syncs store different things as "video views" (Meta: 100% watched, Snapchat: 25% or 2-second views,
            // TikTok/Google: mostly nothing), so a total across them would mean nothing.
            throw new \RuntimeException('Video view forecasts are not available yet: each platform reports views differently (Meta counts only fully watched videos, Snapchat 25% views, TikTok and Google mostly none), so there is no comparable cost per view yet. Use Awareness / Reach to plan impressions instead.');
        }
        if (! self::supports($objective)) {
            throw new \RuntimeException('Forecasts for this objective are not available yet: there is no reliable data for it in your accounts.');
        }
        [$field, $minResults, $label, $floor, $objectives] = self::RESULTS[$objective];

        $to = now()->toDateString();
        $from = now()->subMonths($months)->toDateString();
        $industries = $industry === 'e_commerce_retail' ? ['e_commerce_retail', 'ecommerce', 'retail'] : [$industry];

        $query = DB::table('ad_metrics as m')
            ->join('ad_accounts as a', 'a.id', '=', 'm.ad_account_id')
            ->join('integrations as i', 'i.id', '=', 'a.integration_id')
            ->leftJoin('ad_campaigns as c', 'c.id', '=', 'm.ad_campaign_id')
            ->leftJoin('tenants as t', 't.id', '=', 'a.tenant_id')
            ->whereNotNull('m.ad_campaign_id')
            ->select(
                'm.ad_campaign_id as id', 'c.name', 'c.objective', 'i.platform', 'a.account_name', 'a.tenant_id', 't.name as client',
                DB::raw("COALESCE(a.account_config->>'$.currency', a.currency, 'USD') as account_currency"),
                DB::raw('SUM(m.spend) as spend_raw'), DB::raw('SUM(m.impressions) as impressions'), DB::raw('SUM(m.clicks) as clicks'),
                DB::raw('SUM(GREATEST(COALESCE(m.blended_leads,0), COALESCE(m.leads,0) + COALESCE(m.instant_leads,0))) as leads'),
                DB::raw('SUM(m.conversions) as conversions'), DB::raw('SUM(m.purchases) as purchases'), DB::raw('SUM(m.app_installs) as installs'),
                DB::raw('SUM(m.video_views) as video_views'),
            );
        $this->benchmarks->constrainMetrics($query, $from, $to, $filters + ['industry' => $industries]);
        $rows = $query->groupBy('m.ad_campaign_id', 'c.name', 'c.objective', 'i.platform', 'a.account_name', 'a.tenant_id', 't.name', 'account_currency')->get();

        $campaigns = [];
        $kind = match ($field) {
            'purchases' => 'sales', 'installs' => 'app', 'conversions' => 'conversion', 'video_views' => 'reach or engagement',
            default => strtolower(rtrim($label, 's')),
        };
        $article = preg_match('/^[aeiou]/', $kind) ? 'an' : 'a';
        foreach ($rows as $r) {
            $spend = $this->currency->convertToSAR((float) $r->spend_raw, $r->account_currency);
            $results = (float) $r->{$field};
            $c = [
                'id' => (int) $r->id, 'name' => $r->name ?? ('Campaign '.$r->id), 'objective' => $r->objective, 'platform' => $r->platform,
                'account' => $r->account_name, 'client' => $r->client, 'tenant_id' => $r->tenant_id,
                'spend' => $spend, 'results' => $results, 'clicks' => (int) $r->clicks, 'impressions' => (int) $r->impressions,
                'cpr' => $results > 0 ? $spend / $results : null, 'status' => 'used',
            ];
            if ($spend < self::MIN_CAMPAIGN_SPEND) {
                $c['status'] = 'too little spend';
            } elseif ($objectives !== null && ! in_array($r->objective, $objectives, true)) {
                $c['status'] = "not {$article} {$kind} campaign";
            } elseif ($results < $minResults) {
                $c['status'] = $results > 0 ? "fewer than {$minResults} ".strtolower($label) : 'no '.strtolower($label);
            } elseif ($c['cpr'] < $floor) {
                $c['status'] = 'unrealistically cheap';
            }
            $campaigns[$c['id']] = $c;
        }

        // Per-platform outlier removal on cost per result.
        foreach (collect($campaigns)->where('status', 'used')->groupBy('platform') as $group) {
            if ($group->count() < 4) {
                continue;
            }
            $vals = $group->pluck('cpr')->sort()->values()->all();
            $q1 = $this->percentile($vals, 0.25);
            $q3 = $this->percentile($vals, 0.75);
            [$lo, $hi] = [$q1 - 1.5 * ($q3 - $q1), $q3 + 1.5 * ($q3 - $q1)];
            foreach ($group as $c) {
                if ($c['cpr'] < $lo || $c['cpr'] > $hi) {
                    $campaigns[$c['id']]['status'] = 'outlier';
                }
            }
        }

        $used = collect($campaigns)->where('status', 'used');
        if ($used->isEmpty() && $months < self::FALLBACK_MONTHS) {
            return $this->model($industry, $objective, $filters, self::FALLBACK_MONTHS);
        }
        if ($used->isEmpty()) {
            $pretty = ucwords(str_replace('_', ' ', $industry));
            $what = $objectives ? "{$kind} campaigns" : 'campaigns';
            throw new \RuntimeException("Not enough data to forecast {$label} for {$pretty}: none of your {$what} in this industry (with these filters) has at least {$minResults} ".strtolower($label).' in the last 3 years.');
        }

        $totalSpend = $used->sum('spend');
        $platforms = [];
        foreach ($used->groupBy('platform') as $platform => $group) {
            $sorted = $group->sortBy('cpr')->values();
            $wp = fn ($q) => $this->weightedPercentile($sorted->pluck('cpr')->all(), $sorted->pluck('spend')->all(), $q);
            [$p25, $p50, $p75] = [$wp(0.25), $wp(0.5), $wp(0.75)];
            $clicks = $group->sum('clicks');
            $clients = $this->clientCount($group);
            $platforms[$platform] = [
                'platform' => $platform,
                'share' => $group->sum('spend') / $totalSpend,
                'cpr' => ['poor' => $p75, 'average' => $p50, 'good' => ($p50 + $p25) / 2, 'excellent' => $p25],
                'results_per_click' => $clicks > 0 ? $group->sum('results') / $clicks : null,
                'clicks_per_impression' => $group->sum('impressions') > 0 ? $clicks / $group->sum('impressions') : null,
                'results_per_impression' => $group->sum('impressions') > 0 ? $group->sum('results') / $group->sum('impressions') : null,
                'campaigns' => $group->count(),
                'clients' => $clients,
                'confidence' => $this->confidence($group->count(), $clients),
            ];
        }
        uasort($platforms, fn ($a, $b) => $b['share'] <=> $a['share']);

        return [
            'field' => $field, 'label' => $label, 'platforms' => $platforms,
            'campaigns' => array_values($campaigns),
            'used' => $used->count(), 'clients' => $this->clientCount($used),
            'confidence' => $this->confidence($used->count(), $this->clientCount($used)),
            'from' => $from, 'to' => $to, 'months' => $months,
        ];
    }

    /** Results per SAR for a scenario, blending platforms by spend share. */
    private function resultsPerSar(string $scenario, array $model): float
    {
        return array_sum(array_map(fn ($p) => $p['cpr'][$scenario] > 0 ? $p['share'] / $p['cpr'][$scenario] : 0, $model['platforms']));
    }

    private function scenario(float $spend, string $scenarioKey, array $model): array
    {
        $field = $model['field'];
        $results = $clicks = $impressions = 0.0;
        $breakdown = [];
        foreach ($model['platforms'] as $key => $p) {
            $budget = $spend * $p['share'];
            $cpr = $p['cpr'][$scenarioKey];
            $r = $cpr > 0 ? $budget / $cpr : 0;
            if ($field === 'impressions') {
                $imp = $r;
                $clk = $p['clicks_per_impression'] ? $imp * $p['clicks_per_impression'] : 0;
            } elseif ($field === 'clicks') {
                $clk = $r;
                $imp = $p['clicks_per_impression'] ? $clk / $p['clicks_per_impression'] : 0;
            } elseif ($field === 'video_views') {
                // Views come from impressions, not clicks.
                $imp = $p['results_per_impression'] ? $r / $p['results_per_impression'] : 0;
                $clk = $p['clicks_per_impression'] ? $imp * $p['clicks_per_impression'] : 0;
            } else {
                $clk = $p['results_per_click'] ? $r / $p['results_per_click'] : 0;
                $imp = $p['clicks_per_impression'] ? $clk / $p['clicks_per_impression'] : 0;
            }
            $results += $r;
            $clicks += $clk;
            $impressions += $imp;
            $breakdown[$key] = ['budget' => $budget, 'results' => $r, 'cpr' => $cpr];
        }

        $sar = fn ($v, $d = 2) => 'SAR '.number_format($v, $d);
        $cpr = $results > 0 ? $spend / $results : 0;
        $ctr = $impressions > 0 ? $clicks / $impressions * 100 : 0;
        $rate = $clicks > 0 ? $results / $clicks * 100 : 0;
        $cpc = $clicks > 0 ? $spend / $clicks : 0;
        $cpm = $impressions > 0 ? $spend / $impressions * 1000 : 0;
        $names = ['facebook' => 'Meta', 'google' => 'Google', 'tiktok' => 'TikTok', 'snapchat' => 'Snapchat', 'linkedin' => 'LinkedIn'];
        $parts = collect($breakdown)->map(fn ($b, $k) => ($names[$k] ?? ucfirst($k)).' '.$sar($b['budget'], 0).' ÷ '.$sar($b['cpr']).' = '.number_format(round($b['results'])))->implode(' + ');

        return [
            'impressions' => ['value' => round($impressions), 'calculation' => 'Each platform: clicks ÷ its CTR, added up = '.number_format(round($impressions))],
            'clicks' => ['value' => round($clicks), 'calculation' => $field === 'clicks' ? $parts : 'Each platform: results ÷ its result rate, added up = '.number_format(round($clicks))],
            'primary_result' => ['value' => round($results), 'label' => $model['label'], 'calculation' => $parts.' → '.number_format(round($results))],
            'secondary_results' => [],
            'metrics' => [
                'ctr' => round($ctr, 2).'%',
                'cpc' => $sar($cpc),
                'cpm' => $sar($cpm),
                'cvr' => in_array($field, ['clicks', 'impressions', 'video_views'], true) ? null : round($rate, 2).'%',
                'cpl' => $field === 'leads' ? $sar($cpr) : null,
                'cpa' => in_array($field, ['purchases', 'conversions'], true) ? $sar($cpr) : null,
            ],
            'cost_per_result' => [
                'cost_per_impression' => $impressions > 0 ? 'SAR '.round($spend / $impressions, 4) : null,
                'cost_per_click' => $clicks > 0 ? $sar($cpc) : null,
                'cost_per_conversion' => $field === 'impressions' ? $sar($cpr * 1000).' CPM' : $sar($cpr),
            ],
            'platforms' => $breakdown,
            'leads' => ['value' => round($results), 'label' => $model['label'], 'calculation' => ''],
        ];
    }

    private function envelope(float $spend, string $industry, string $objective, array $filters, array $model, array $predictions, ?float $target): array
    {
        $effective = [];
        foreach (self::SCENARIOS as $s) {
            $y = $this->resultsPerSar($s, $model);
            $effective[$s] = $y > 0 ? 1 / $y : null;
        }
        $breakdown = [];
        foreach ($model['platforms'] as $key => $p) {
            $breakdown[] = [
                'platform' => $key, 'share' => $p['share'], 'campaigns' => $p['campaigns'], 'clients' => $p['clients'], 'confidence' => $p['confidence'],
                'cpr' => $p['cpr'],
                'budget' => $spend * $p['share'],
                'results' => $p['cpr']['average'] > 0 ? $spend * $p['share'] / $p['cpr']['average'] : 0,
                // "If you used only this platform": the budget for the target, or the results for the whole budget.
                'alone_budget' => $target !== null ? $target * $p['cpr']['average'] : null,
                'alone_results' => $p['cpr']['average'] > 0 ? $spend / $p['cpr']['average'] : 0,
            ];
        }
        $n = $model['used'];
        $k = $model['clients'];
        // Caveats that change how to read this forecast; shown next to the numbers, not only in the fine print.
        $notes = array_values(array_filter([
            $model['months'] !== self::WINDOW_MONTHS ? 'There were no usable campaigns for this in the last 12 months, so this looks back 3 years. Costs may have changed since.' : null,
            $model['field'] === 'clicks' && $model['label'] === 'Engagements' ? 'Engagements are clicks and swipe-ups on your engagement campaigns: likes, comments and shares are not synced from the platforms yet.' : null,
        ]));

        return [
            'input' => ['spend' => $spend, 'industry' => $industry, 'objective' => $objective, 'filters' => $filters, 'mode' => 'budget_to_results'],
            'predictions' => $predictions,
            'platform_breakdown' => $breakdown,
            'benchmark_info' => [
                'calculation_method' => 'campaigns_spend_weighted_by_platform',
                'objective_filtered' => true,
                'data_points' => $n,
                'conversion_data_points' => $n,
                'unit' => 'campaigns',
                'clients' => $k,
                'platforms' => array_keys($model['platforms']),
                'confidence' => $model['confidence'],
                'date_range' => ['from' => $model['from'], 'to' => $model['to']],
                'window_months' => $model['months'],
                'notes' => $notes,
                'window_label' => $model['months'] === self::WINDOW_MONTHS ? 'last 12 months' : 'last 3 years',
                'cost_per_result' => $effective,
            ],
            'evidence' => collect($model['campaigns'])->sortBy(fn ($c) => [$c['status'] === 'used' ? 0 : 1, -$c['spend']])->take(150)->values()->all(),
            'disclaimers' => [
                "Based on {$n} of your ".($n === 1 ? 'campaign' : 'campaigns')." from {$k} ".($k === 1 ? 'client' : 'clients').' over the '.($model['months'] === self::WINDOW_MONTHS ? 'last 12 months' : 'last 3 years').', not on market-wide data.',
                'Each platform uses its own spend-weighted median cost per result; platforms are combined in the proportions you have actually spent.',
                'Actual results depend on targeting, creative, offer and competition.',
                ...$notes,
            ],
        ];
    }

    private function clientCount($group): int
    {
        // Accounts not linked to a client record are grouped by brand (first word of the account name).
        return collect($group)->map(fn ($c) => $c['tenant_id'] ? 't'.$c['tenant_id'] : 'n'.strtolower((string) strtok((string) $c['account'], ' -_|[]')))->unique()->count();
    }

    private function confidence(int $campaigns, int $clients): string
    {
        return $campaigns >= 10 && $clients >= 3 ? 'high' : ($campaigns >= 4 ? 'medium' : 'low');
    }

    /** Spend-weighted percentile: the value where the cumulative spend share reaches $q (values sorted ascending). */
    private function weightedPercentile(array $values, array $weights, float $q): float
    {
        $total = array_sum($weights);
        if (! $values) {
            return 0.0;
        }
        if ($total <= 0) {
            return $this->percentile($values, $q);
        }
        $cum = 0.0;
        foreach ($values as $i => $v) {
            $cum += $weights[$i];
            if ($cum / $total >= $q) {
                return (float) $v;
            }
        }

        return (float) end($values);
    }

    private function percentile(array $sorted, float $p): float
    {
        $idx = (count($sorted) - 1) * $p;
        $lo = (int) floor($idx);
        $hi = (int) ceil($idx);

        return $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($idx - $lo);
    }
}
