<?php

namespace App\Services;

use App\Models\AdAccount;
use App\Models\Scopes\TenantScope;

/**
 * Budget ↔ results forecasts for the calculator, built only from your own ad accounts.
 *
 * Method (one account = one data point, last 12 months, SAR):
 *  1. Load per-account totals with the calculator's filters (industry, platform, country,
 *     funnel stage, journey, category).
 *  2. Keep the accounts that actually produce the chosen result (e.g. 20+ leads for a
 *     lead forecast) and compute each one's cost per result; drop values below a sane
 *     floor and statistical outliers (1.5 × IQR when there are 4+ accounts).
 *  3. Scenarios are percentiles of that cost per result: best = 25th, likely = median,
 *     worst = 75th, good = halfway between median and best. No extra multipliers.
 *  4. Clicks and impressions come from the SAME accounts' pooled ratios
 *     (results per click, clicks per impression), so every number on the card agrees.
 *  5. Nothing is invented: without enough data the forecast says so.
 */
class CalculatorForecastService
{
    private const WINDOW_MONTHS = 12;

    /** objective → [result field, minimum results per account, label, floor for cost per result] */
    private const RESULTS = [
        'leads' => ['total_leads', 20, 'Leads', 5.0],
        'messages' => ['total_leads', 20, 'Conversations', 5.0],
        'calls' => ['total_leads', 20, 'Calls', 5.0],
        'sales' => ['total_purchases', 10, 'Purchases', 5.0],
        'conversions' => ['total_conversions', 20, 'Conversions', 5.0],
        'catalog_sales' => ['total_purchases', 10, 'Purchases', 5.0],
        'app_installs' => ['total_installs', 10, 'App installs', 0.5],
        'app_events' => ['total_installs', 10, 'App actions', 0.5],
        'traffic' => ['total_clicks', 100, 'Website visits', 0.10],
        'link_clicks' => ['total_clicks', 100, 'Link clicks', 0.10],
        'awareness' => ['total_impressions', 10000, 'Impressions', 0.0005],
        'reach' => ['total_impressions', 10000, 'Impressions', 0.0005],
        'impressions' => ['total_impressions', 10000, 'Impressions', 0.0005],
    ];

    public function __construct(private BenchmarkService $benchmarks) {}

    public static function supports(string $objective): bool
    {
        return isset(self::RESULTS[$objective]);
    }

    public function expectedResults(float $spend, string $industry, string $objective, array $filters = []): array
    {
        $model = $this->model($industry, $objective, $filters);
        $predictions = [];
        foreach ($model['cpr'] as $scenario => $cpr) {
            $predictions[$scenario] = $this->scenario($spend, $cpr, $model);
        }

        return $this->envelope($spend, $industry, $objective, $filters, $model, $predictions);
    }

    public function requiredBudget(float $target, string $industry, string $objective, array $filters = []): array
    {
        $model = $this->model($industry, $objective, $filters);
        $budgets = array_map(fn ($cpr) => $target * $cpr, $model['cpr']);
        $spend = $budgets['average'];

        $predictions = [];
        foreach ($model['cpr'] as $scenario => $cpr) {
            // Each scenario shows what the recommended (median) budget buys at that performance level.
            $predictions[$scenario] = $this->scenario($spend, $cpr, $model);
        }
        $result = $this->envelope($spend, $industry, $objective, $filters, $model, $predictions);
        $result['input']['mode'] = 'target_to_budget';
        $result['input']['target'] = $target;
        $result['budget'] = ['recommended' => $spend] + $budgets;
        $result['disclaimers'][] = 'The recommended budget uses the median cost per result; the range uses the 25th and 75th percentiles.';

        return $result;
    }

    /** Build the cost-per-result distribution and funnel ratios from one consistent account set. */
    private function model(string $industry, string $objective, array $filters): array
    {
        if (! self::supports($objective)) {
            throw new \RuntimeException('Forecasts for this objective are not available yet: there is no reliable data for it in your accounts.');
        }
        [$field, $minResults, $label, $floor] = self::RESULTS[$objective];

        $to = now()->toDateString();
        $from = now()->subMonths(self::WINDOW_MONTHS)->toDateString();
        $industries = $industry === 'e_commerce_retail' ? ['e_commerce_retail', 'ecommerce', 'retail'] : [$industry];
        $aggregates = $this->benchmarks->accountAggregatesForForecast($from, $to, $filters + ['industry' => $industries]);

        $accounts = AdAccount::withoutGlobalScope(TenantScope::class)->with(['integration:id,platform', 'tenant:id,name'])
            ->whereIn('id', array_keys($aggregates))->get()->keyBy('id');

        $rows = [];
        foreach ($aggregates as $id => $m) {
            $a = $accounts[$id] ?? null;
            if (! $a || $m['total_spend'] <= 0) {
                continue;
            }
            $results = (float) ($m[$field] ?? 0);
            $row = [
                'id' => $id, 'name' => $a->account_name, 'client' => $a->tenant?->name, 'tenant_id' => $a->tenant_id,
                'platform' => $a->integration?->platform, 'spend' => $m['total_spend'], 'results' => $results,
                'clicks' => $m['total_clicks'], 'impressions' => $m['total_impressions'],
                'cpr' => $results > 0 ? $m['total_spend'] / $results : null, 'status' => 'used',
            ];
            if ($results < $minResults) {
                $row['status'] = $results > 0 ? "fewer than {$minResults} ".strtolower($label) : 'no '.strtolower($label);
            } elseif ($row['cpr'] < $floor) {
                $row['status'] = 'cost per result below a realistic floor';
            }
            $rows[$id] = $row;
        }

        $values = collect($rows)->where('status', 'used')->pluck('cpr', 'id')->sort();
        if ($values->count() >= 4) {
            $sorted = $values->values()->all();
            $q1 = $this->percentile($sorted, 0.25);
            $q3 = $this->percentile($sorted, 0.75);
            $lo = $q1 - 1.5 * ($q3 - $q1);
            $hi = $q3 + 1.5 * ($q3 - $q1);
            foreach ($values as $id => $v) {
                if ($v < $lo || $v > $hi) {
                    $rows[$id]['status'] = 'outlier';
                }
            }
            $values = collect($rows)->where('status', 'used')->pluck('cpr', 'id')->sort();
        }

        $used = collect($rows)->where('status', 'used');
        if ($used->isEmpty()) {
            $pretty = ucwords(str_replace('_', ' ', $industry));
            throw new \RuntimeException("Not enough data to forecast {$label} for {$pretty}: none of your accounts in this industry (with these filters) has at least {$minResults} ".strtolower($label).' in the last 12 months.');
        }

        $sorted = $values->values()->all();
        $n = count($sorted);
        [$p25, $p50, $p75] = match (true) {
            $n === 1 => [$sorted[0], $sorted[0], $sorted[0]],
            $n <= 3 => [$sorted[0], $n === 2 ? ($sorted[0] + $sorted[1]) / 2 : $sorted[1], $sorted[$n - 1]],
            default => [$this->percentile($sorted, 0.25), $this->percentile($sorted, 0.5), $this->percentile($sorted, 0.75)],
        };

        // Funnel ratios pooled over the same accounts (bigger accounts weigh more, as in reality).
        $results = $used->sum('results');
        $clicks = $used->sum('clicks');
        $impressions = $used->sum('impressions');

        // Accounts not linked to a client record are grouped by brand (first word of the account name).
        $clients = $used->map(fn ($r) => $r['tenant_id'] ? 't'.$r['tenant_id'] : 'n'.strtolower(strtok((string) $r['name'], ' -_')))->unique()->count();

        return [
            'field' => $field, 'label' => $label,
            'cpr' => ['poor' => $p75, 'average' => $p50, 'good' => ($p50 + $p25) / 2, 'excellent' => $p25],
            'results_per_click' => $clicks > 0 ? $results / $clicks : null,
            'clicks_per_impression' => $impressions > 0 ? $clicks / $impressions : null,
            'accounts' => array_values($rows),
            'used' => $used->count(),
            'clients' => $clients,
            'platforms' => $used->pluck('platform')->filter()->unique()->values()->all(),
            'confidence' => $used->count() >= 6 && $clients >= 3 ? 'high' : ($used->count() >= 3 ? 'medium' : 'low'),
            'from' => $from, 'to' => $to,
        ];
    }

    private function scenario(float $spend, float $cpr, array $model): array
    {
        $field = $model['field'];
        $results = $cpr > 0 ? $spend / $cpr : 0.0;
        if ($field === 'total_impressions') {
            $impressions = $results;
            $clicks = $model['clicks_per_impression'] ? $impressions * $model['clicks_per_impression'] : 0.0;
        } elseif ($field === 'total_clicks') {
            $clicks = $results;
            $impressions = $model['clicks_per_impression'] ? $clicks / $model['clicks_per_impression'] : 0.0;
        } else {
            $clicks = $model['results_per_click'] ? $results / $model['results_per_click'] : 0.0;
            $impressions = $model['clicks_per_impression'] ? $clicks / $model['clicks_per_impression'] : 0.0;
        }

        $sar = fn ($v, $d = 2) => 'SAR '.number_format($v, $d);
        $ctr = $impressions > 0 ? $clicks / $impressions * 100 : 0;
        $rate = $clicks > 0 ? $results / $clicks * 100 : 0;
        $cpc = $clicks > 0 ? $spend / $clicks : 0;
        $cpm = $impressions > 0 ? $spend / $impressions * 1000 : 0;
        $costLabel = $field === 'total_impressions' ? $sar($cpr * 1000).' CPM' : $sar($cpr);

        return [
            'impressions' => ['value' => round($impressions), 'calculation' => $field === 'total_impressions'
                ? $sar($spend, 0).' ÷ '.$sar($cpr * 1000).' CPM × 1,000 = '.number_format(round($impressions))
                : number_format(round($clicks)).' clicks ÷ '.round($ctr, 2).'% CTR = '.number_format(round($impressions))],
            'clicks' => ['value' => round($clicks), 'calculation' => $field === 'total_clicks'
                ? $sar($spend, 0).' ÷ '.$sar($cpr).' per click = '.number_format(round($clicks))
                : ($field === 'total_impressions'
                    ? number_format(round($impressions)).' impressions × '.round($ctr, 2).'% CTR = '.number_format(round($clicks))
                    : number_format(round($results)).' '.strtolower($model['label']).' ÷ '.round($rate, 2).'% of clicks = '.number_format(round($clicks)))],
            'primary_result' => ['value' => round($results), 'label' => $model['label'], 'calculation' => $field === 'total_impressions'
                ? number_format(round($impressions)).' impressions'
                : $sar($spend, 0).' ÷ '.$sar($cpr).' per '.rtrim(strtolower($model['label']), 's').' = '.number_format(round($results))],
            'secondary_results' => [],
            'metrics' => [
                'ctr' => round($ctr, 2).'%',
                'cpc' => $sar($cpc),
                'cpm' => $sar($cpm),
                'cvr' => in_array($field, ['total_clicks', 'total_impressions'], true) ? null : round($rate, 2).'%',
                'cpl' => in_array($field, ['total_leads'], true) ? $sar($cpr) : null,
                'cpa' => in_array($field, ['total_purchases', 'total_conversions'], true) ? $sar($cpr) : null,
            ],
            'cost_per_result' => [
                'cost_per_impression' => $impressions > 0 ? 'SAR '.round($spend / $impressions, 4) : null,
                'cost_per_click' => $clicks > 0 ? $sar($cpc) : null,
                'cost_per_conversion' => $costLabel,
            ],
            'leads' => ['value' => round($results), 'label' => $model['label'], 'calculation' => ''],
        ];
    }

    private function envelope(float $spend, string $industry, string $objective, array $filters, array $model, array $predictions): array
    {
        return [
            'input' => ['spend' => $spend, 'industry' => $industry, 'objective' => $objective, 'filters' => $filters, 'mode' => 'budget_to_results'],
            'predictions' => $predictions,
            'benchmark_info' => [
                'calculation_method' => 'own_accounts_percentiles',
                'objective_filtered' => true,
                'data_points' => $model['used'],
                'conversion_data_points' => $model['used'],
                'clients' => $model['clients'],
                'platforms' => $model['platforms'],
                'confidence' => $model['confidence'],
                'date_range' => ['from' => $model['from'], 'to' => $model['to']],
                'cost_per_result' => $model['cpr'],
            ],
            'evidence' => $model['accounts'],
            'disclaimers' => [
                'Based on '.$model['used'].' of your ad '.($model['used'] === 1 ? 'account' : 'accounts').' from '.$model['clients'].' '.($model['clients'] === 1 ? 'client' : 'clients').' over the last 12 months, not on market-wide data.',
                'Likely uses the median cost per result; best and worst cases use the 25th and 75th percentiles.',
                'Actual results depend on targeting, creative, offer and competition.',
            ],
        ];
    }

    private function percentile(array $sorted, float $p): float
    {
        $idx = (count($sorted) - 1) * $p;
        $lo = (int) floor($idx);
        $hi = (int) ceil($idx);

        return $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($idx - $lo);
    }
}
