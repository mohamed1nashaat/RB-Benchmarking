<?php

namespace App\Services;

use App\Models\AiPromptRun;
use App\Models\AiTrackingProfile;
use App\Models\AiVisibilityMonth;
use App\Models\AiVisibilitySnapshot;
use App\Models\Competitor;
use App\Models\SemrushReport;
use App\Services\AiTracking\AiEngineClient;
use App\Services\AiTracking\AnswerAnalyzer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Data for the AI Visibility report (Part 1: visibility, market and competitors, AI traffic).
 *
 * Sources, all read from the database:
 *  - Weekly prompt tracker answers (ai_prompt_runs): every visibility section (mentions, citations, share of
 *    voice, countries, AI sources, market, topics), sentiment and third-party cited domains. Simulated engines
 *    (the open model) are left out.
 *  - Search Console (ai_visibility_months.ai_impressions + report_tables.gsc_daily): observed Google AI Overviews
 *    and AI Mode impressions.
 *  - Semrush AI Visibility exports (semrush_reports): only for months the tracker has no answers for. Being retired.
 *  - GA4 live sync (ai_visibility_months + report_tables): AI sessions, revenue, channels, assistants, new users.
 *  - Microsoft Clarity workbook (report_tables.clarity): cited pages, AI referrals and on-site behaviour.
 */
class AiVisibilityPartOne
{
    // Colours are CSS variables set in ai-report/av.blade.php, so they follow the app's dark and light themes.
    public const ACCENT = 'var(--ac)';

    // Countries and AI models: brand red first, then warm grays.
    public const SERIES = ['var(--s1)', 'var(--s2)', 'var(--s3)', 'var(--s4)', 'var(--s5)', 'var(--s6)'];

    // Competitors: warm grays only, so brand red always means the client.
    public const OTHERS = ['var(--o1)', 'var(--o2)', 'var(--o3)', 'var(--o4)'];

    public const LLM_LABELS = [
        'google_ai_overview' => 'Google AI Overviews', 'google_ai_mode' => 'Google AI Mode', 'gemini' => 'Gemini',
        'chatgpt' => 'ChatGPT', 'perplexity' => 'Perplexity', 'claude' => 'Claude', 'copilot' => 'Copilot',
    ];

    /** Competitors shown in "Share of voice by LLM": the first ones in the Competitors tab order. */
    public const SOV_LLM_COMPETITORS = 5;

    private const ASSISTANTS = ['ChatGPT', 'Gemini', 'Perplexity', 'Claude', 'Copilot', 'DeepSeek'];

    public static function forTenant(int $tenantId, string $clientName, ?string $month = null, ?string $from = null, ?string $to = null): array
    {
        return self::build(self::inputFor($tenantId, $clientName, $month, $from, $to));
    }

    /** Everything build() and semrushComparison() read, loaded from the database. */
    public static function inputFor(int $tenantId, string $clientName, ?string $month = null, ?string $from = null, ?string $to = null): array
    {
        $profile = AiTrackingProfile::where('tenant_id', $tenantId)->first();
        $competitors = Competitor::where('tenant_id', $tenantId)->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn ($c) => ['name' => $c->name, 'domain' => $c->website ? self::host($c->website) : null, 'aliases' => $c->aliases ?? []])->all();
        $snapshot = AiVisibilitySnapshot::where('tenant_id', $tenantId)->whereNotNull('report_tables')->latest('report_month')->first();
        $semrush = SemrushReport::where('tenant_id', $tenantId)->get(['domain', 'is_client', 'metrics', 'topics', 'prompts', 'report_month', 'captured_at'])
            ->map(fn ($r) => ['domain' => $r->domain, 'is_client' => (bool) $r->is_client, 'metrics' => $r->metrics ?? [], 'topics' => $r->topics ?? [],
                'prompts' => $r->prompts ?? [], 'report_month' => $r->report_month, 'captured_at' => substr((string) $r->captured_at, 0, 10)])->all();
        $months = AiVisibilityMonth::where('tenant_id', $tenantId)->orderBy('month')->get()->keyBy('month')->map(fn ($m) => $m->toArray())->all();
        $runs = AiPromptRun::where('ai_prompt_runs.tenant_id', $tenantId)->where('status', 'ok')
            ->join('ai_tracked_prompts', 'ai_tracked_prompts.id', '=', 'ai_prompt_runs.ai_tracked_prompt_id')
            ->get(['ai_tracked_prompts.prompt', 'ai_tracked_prompts.country', 'ai_tracked_prompts.topic', 'ai_prompt_runs.engine', 'ai_prompt_runs.run_on', 'ai_prompt_runs.brand_mentioned', 'ai_prompt_runs.brand_cited', 'ai_prompt_runs.sentiment', 'ai_prompt_runs.sources', 'ai_prompt_runs.brands'])
            ->map(fn ($r) => ['prompt' => $r->prompt, 'country' => strtolower((string) $r->country), 'topic' => trim((string) $r->topic), 'engine' => $r->engine, 'run_on' => substr((string) $r->run_on, 0, 10), 'mentioned' => (bool) $r->brand_mentioned,
                'cited' => (bool) $r->brand_cited, 'sentiment' => $r->sentiment, 'sources' => $r->sources ?? [], 'brands' => $r->brands ?? []])->all();
        $tables = $snapshot?->report_tables ?? [];
        $siteHost = collect($snapshot?->top_ai_pages ?? [])->pluck('url')->map(fn ($u) => parse_url((string) $u, PHP_URL_HOST))->filter()->first();

        return [
            'client' => ['name' => $clientName, 'domain' => $profile?->domain, 'aliases' => $profile?->aliases ?? []],
            'competitors' => $competitors,
            'semrush' => $semrush,
            'months' => $months,
            'tables' => $tables,
            'runs' => $runs,
            'siteHost' => $siteHost ?: $profile?->domain,
            'trackerEngines' => AiEngineClient::available(),
            'month' => $month,
            'from' => $from,
            'to' => $to,
            'today' => Carbon::today()->toDateString(),
        ];
    }

    public static function build(array $in): array
    {
        $months = collect($in['months'] ?? [])->filter(fn ($m) => ($m['ai_sessions'] ?? null) !== null || ($m['total_sessions'] ?? null) !== null)->sortKeys();
        $today = Carbon::parse($in['today'] ?? 'today');
        $choices = $months->keys()->values();
        // Default to the latest complete month: the current month is still filling.
        $complete = $choices->filter(fn ($ym) => $ym < $today->format('Y-m'));
        $ym = $in['month'] && $choices->contains($in['month']) ? $in['month'] : ($complete->last() ?? $choices->last() ?? $today->copy()->subMonth()->format('Y-m'));
        // Until the tracker has a complete month, open on the latest month that has its answers,
        // so sentiment and the visibility sections are not empty by default.
        if (! $in['month']) {
            $trackerMonths = collect($in['runs'] ?? [])->reject(fn ($r) => AiEngineClient::simulated($r['engine']))
                ->map(fn ($r) => substr($r['run_on'], 0, 7))->unique();
            if ($trackerMonths->isNotEmpty() && ! $trackerMonths->contains($ym)) {
                $latest = $trackerMonths->filter(fn ($m) => $choices->contains($m))->max();
                $ym = $latest && $latest > $ym ? $latest : $ym;
            }
        }

        // Date-range mode: any from/to (presets, last N days). Monthly-only sources (Semrush) use the month of 'to'.
        $range = null;
        if (! empty($in['from']) && ! empty($in['to'])) {
            [$from, $to] = [min($in['from'], $in['to']), max($in['from'], $in['to'])];
            $range = ['from' => $from, 'to' => $to, 'days' => (int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1];
            $ym = substr($to, 0, 7);
        }
        $inPeriod = $range ? fn ($d) => $d >= $range['from'] && $d <= $range['to'] : fn ($d) => str_starts_with((string) $d, $ym);

        $brands = self::brands($in);
        $sem = self::semrushFor($in['semrush'] ?? [], $ym, $brands);
        $nonBranded = fn (string $prompt) => ! self::isBranded($prompt, $brands);

        $out = [
            'month' => $ym,
            'range' => $range,
            'monthLabel' => $range ? self::rangeLabel($range['from'], $range['to']) : Carbon::parse($ym.'-01')->format('F Y'),
            'shortMonth' => $range ? self::rangeLabel($range['from'], $range['to'], true) : Carbon::parse($ym.'-01')->format('M Y'),
            'months' => $choices->reverse()->mapWithKeys(fn ($m) => [$m => Carbon::parse($m.'-01')->format('F Y')])->all(),
            'client' => $brands[0]['name'],
            'brands' => $brands,
        ];

        // The weekly tracker replaces Semrush wherever it has answers for the month; Semrush only fills older months.
        // The Semrush AI Visibility tab ('source' => 'semrush') shows the same report from Semrush alone.
        $semrushOnly = ($in['source'] ?? null) === 'semrush';
        $out['source'] = $semrushOnly ? 'semrush' : 'report';
        $runs = $semrushOnly ? [] : ($in['runs'] ?? []);
        $trk = self::trackerVisibility($runs, $inPeriod, $brands, $nonBranded);
        $vis = $trk['available'] ? $trk : ['source' => 'semrush'] + self::visibility($sem, $brands, $nonBranded);
        // Impressions: observed Search Console numbers beat the Semrush estimate whenever they exist.
        $gsc = $semrushOnly ? null : ($range ? self::gscAiRange($in['tables']['gsc_daily'] ?? [], $range['from'], $range['to'])
            : self::gscAi($months->get($ym) ?? [], $in['tables']['gsc_daily'] ?? [], $ym));
        if ($vis['available'] || $gsc) {
            $vis['volume'] = ['imp' => $gsc['imp'] ?? ($vis['volume']['imp'] ?? null), 'impSource' => $gsc ? 'gsc' : (($vis['volume']['imp'] ?? null) !== null ? 'semrush' : null), 'gsc' => $gsc]
                + ($vis['volume'] ?? ['men' => null, 'cit' => null]);
        }
        $out['visibility'] = $vis;
        $out['tracker'] = self::tracker($runs, $inPeriod, $brands, $nonBranded);
        if ($range) {
            [$m, $tables] = self::rangeTraffic($in['tables'] ?? [], $range['from'], $range['to']);
            $out['traffic'] = self::traffic($m, $tables, '__range', $in['siteHost'] ?? null, $range);
        } else {
            $out['traffic'] = self::traffic($months->get($ym) ?? [], $in['tables'] ?? [], $ym, $in['siteHost'] ?? null);
        }
        $out['coverage'] = self::coverage($out, $in['trackerEngines'] ?? []);

        return $out;
    }

    /** Per brand key: did this tracker answer name the brand (m), did it link to the brand's site (c). */
    private static function brandHits(array $run, array $brands): array
    {
        $found = collect($run['brands'] ?? [])->keyBy('name');
        $per = [];
        foreach ($brands as $b) {
            $f = $b['client'] ? null : ($found[$b['name']] ?? null);
            $per[$b['key']] = $b['client']
                ? ['m' => (bool) $run['mentioned'], 'c' => (bool) $run['cited']]
                : ['m' => ($f['rank'] ?? null) !== null, 'c' => (bool) ($f['cited'] ?? false)];
        }

        return $per;
    }

    /** A question in a form that matches across sources: lower case, one Arabic letter form, no punctuation. */
    public static function normPrompt(string $p): string
    {
        $p = str_replace(['أ', 'إ', 'آ', 'ة', 'ى'], ['ا', 'ا', 'ا', 'ه', 'ي'], mb_strtolower($p));

        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}]+/u', ' ', $p)));
    }

    /**
     * The weekly tracker set against the latest Semrush AI Visibility capture, for the comparison page.
     * Semrush's prompt export only lists answers in which the brand shows up, so it gives counts and splits
     * but no rates; the tracker stores every answer to every tracked question, so it gives both.
     */
    public static function semrushComparison(array $in): array
    {
        $brands = self::brands($in);
        $B = collect($brands)->keyBy('key');
        $today = Carbon::parse($in['today'] ?? 'today');
        $from = $in['from'] ?: $today->copy()->subDays(29)->toDateString();
        $to = $in['to'] ?: $today->toDateString();
        [$from, $to] = [min($from, $to), max($from, $to)];
        $inPeriod = fn ($d) => $d >= $from && $d <= $to;
        $nonBranded = fn (string $p) => ! self::isBranded($p, $brands);

        $latest = collect($in['semrush'] ?? [])->max('report_month');
        $sem = $latest ? self::semrushFor($in['semrush'], $latest, $brands) : ['available' => false, 'byBrand' => []];
        $sv = self::visibility($sem, $brands, $nonBranded);
        $tv = self::trackerVisibility($in['runs'] ?? [], $inPeriod, $brands, $nonBranded);
        $out = [
            'client' => $brands[0]['name'],
            'brands' => $brands,
            'from' => $from,
            'to' => $to,
            'periodLabel' => self::rangeLabel($from, $to),
            'semrush' => ['available' => $sv['available'], 'captured' => $sv['captured'] ?? null],
            'tracker' => ['available' => $tv['available'], 'runDates' => $tv['runDates'] ?? []],
        ];
        if (! $sv['available'] || ! $tv['available']) {
            return $out;
        }

        $runs = collect($in['runs'] ?? [])->filter(fn ($r) => $inPeriod($r['run_on']) && ! AiEngineClient::simulated($r['engine']))->values()
            ->map(fn ($r) => ['prompt' => (string) $r['prompt'], 'norm' => self::normPrompt((string) $r['prompt']), 'llm' => $r['engine'], 'country' => strtolower((string) $r['country']),
                'topic' => trim((string) ($r['topic'] ?? '')), 'run_on' => $r['run_on'], 'per' => self::brandHits($r, $brands)]);
        $semRows = collect($sem['byBrand']['b0']['prompts'] ?? [])->map(fn ($p) => ['prompt' => (string) ($p['prompt'] ?? ''), 'norm' => self::normPrompt((string) ($p['prompt'] ?? '')),
            'llm' => (string) ($p['llm'] ?? ''), 'country' => strtolower((string) ($p['country'] ?? '')),
            'm' => str_contains((string) ($p['categories'] ?? ''), 'mentions_target'), 'c' => str_contains((string) ($p['categories'] ?? ''), 'cites_target')]);
        $metrics = fn (string $k) => $sem['byBrand'][$k]['metrics'] ?? [];
        $semLlms = $semRows->pluck('llm')->filter()->unique()->values();
        $trkLlms = $runs->pluck('llm')->unique()->values();
        $semCountries = $semRows->pluck('country')->filter()->countBy()->sortDesc();
        $trkCountries = $runs->pluck('country')->filter()->countBy()->sortDesc();
        $named = $runs->filter(fn ($r) => $r['per']['b0']['m'])->count();
        $linked = $runs->filter(fn ($r) => $r['per']['b0']['c'])->count();
        $gsc = self::gscAiRange($in['tables']['gsc_daily'] ?? [], $from, $to);

        // How each one measures.
        $out['method'] = [
            ['Questions', number_format($semRows->pluck('norm')->unique()->count()).' prompts in which '.$out['client'].' shows up, picked by Semrush from its own prompt database',
                number_format($runs->pluck('norm')->unique()->count()).' tracked questions, picked from real Google and AI search data'],
            ['AI sources', $semLlms->map(fn ($l) => self::llmLabel($l))->implode(', '), $trkLlms->map(fn ($l) => self::llmLabel($l))->implode(', ')],
            ['Asked from', $semCountries->count().' countries ('.$semCountries->keys()->take(4)->map(fn ($c) => self::countryName($c))->implode(', ').($semCountries->count() > 4 ? '…' : '').')',
                $trkCountries->keys()->map(fn ($c) => self::countryName($c))->implode(', ')],
            ['Answers kept', number_format($semRows->count()).' (only answers naming or linking '.$out['client'].')', number_format($runs->count()).' (every answer, whoever it names)'],
            ['How often', 'One capture, '.$sv['captured'], 'Every Monday · runs '.implode(', ', $tv['runDates'])],
            ['Share of answers naming '.$out['client'], 'Not available: answers without the brand are not exported', number_format($named / max(1, $runs->count()) * 100, 1).'% named, '.number_format($linked / max(1, $runs->count()) * 100, 1).'% linked'],
            ['Google AI impressions', ($sv['volume']['imp'] ?? null) !== null ? number_format($sv['volume']['imp']).' a month, estimated from topic search volume' : 'None',
                $gsc ? number_format($gsc['imp']).' observed in Search Console ('.$gsc['from'].' to '.$gsc['to'].')' : 'No Search Console days in this period'],
        ];

        // Share of voice among the brands Semrush has a summary for; the tracker's counts are shared out over the same brands.
        $keys = collect($sv['sov'])->pluck('key');
        $tc = $keys->mapWithKeys(fn ($k) => [$k => ['m' => $runs->filter(fn ($r) => $r['per'][$k]['m'])->count(), 'c' => $runs->filter(fn ($r) => $r['per'][$k]['c'])->count()]]);
        $tTotal = max(1, $tc->sum(fn ($x) => $x['m'] + $x['c']));
        $out['sov'] = collect($sv['sov'])->map(fn ($r) => [
            'key' => $r['key'], 'name' => $B[$r['key']]['name'], 'client' => $B[$r['key']]['client'],
            'sem' => $r['sov'], 'trk' => ($tc[$r['key']]['m'] + $tc[$r['key']]['c']) / $tTotal,
            'semMen' => (int) ($metrics($r['key'])['mentions'] ?? 0), 'semCit' => (int) ($metrics($r['key'])['citations'] ?? 0),
            'semPrompts' => $metrics($r['key'])['prompts'] ?? null, 'semScore' => $metrics($r['key'])['overall_score'] ?? null,
            'trkMen' => $tc[$r['key']]['m'], 'trkCit' => $tc[$r['key']]['c'],
        ])->sortByDesc('trk')->values()->all();

        // The client by AI source: each side's split of mentions, plus how often the tracker's answers name the client.
        $llmKeys = $semLlms->merge($trkLlms)->unique()->sortBy(fn ($l) => array_search($l, array_keys(self::LLM_LABELS)))->values();
        $sMen = max(1, $semRows->where('m', true)->count());
        $tMen = max(1, $named);
        $out['llm'] = $llmKeys->map(function ($l) use ($semRows, $runs, $semLlms, $trkLlms, $sMen, $tMen) {
            $g = $runs->where('llm', $l);

            return [
                'label' => self::llmLabel($l),
                'sem' => $semLlms->contains($l) ? $semRows->where('llm', $l)->where('m', true)->count() / $sMen : null,
                'trk' => $trkLlms->contains($l) ? $g->filter(fn ($r) => $r['per']['b0']['m'])->count() / $tMen : null,
                'rate' => $g->isNotEmpty() ? $g->filter(fn ($r) => $r['per']['b0']['m'])->count() / $g->count() : null,
                'answers' => $g->count(),
            ];
        })->all();

        // The client by country asked from.
        $cc = $semRows->where('m', true)->pluck('country')->merge($runs->filter(fn ($r) => $r['per']['b0']['m'])->pluck('country'))->filter()->countBy()->sortDesc()->keys()->take(6);
        $out['countries'] = $cc->map(fn ($c) => [
            $c, self::countryName($c),
            $semRows->where('m', true)->where('country', $c)->count() / $sMen,
            $runs->filter(fn ($r) => $r['per']['b0']['m'] && $r['country'] === $c)->count() / $tMen,
        ])->values()->all();
        $out['semCountries'] = $semCountries->count();

        // Same question, same AI, same country: Semrush says the client showed up. Did the tracker's latest answer agree?
        $latestRun = $runs->sortBy('run_on')->keyBy(fn ($r) => $r['norm'].'|'.$r['llm'].'|'.$r['country']);
        $pairs = $semRows->filter(fn ($p) => $p['norm'] !== '' && $latestRun->has($p['norm'].'|'.$p['llm'].'|'.$p['country']))
            ->unique(fn ($p) => $p['norm'].'|'.$p['llm'].'|'.$p['country'])
            ->map(fn ($p) => $p + ['we' => $latestRun[$p['norm'].'|'.$p['llm'].'|'.$p['country']]])->values();
        $agree = fn (Collection $g, string $f) => ['n' => $g->where($f, true)->count(), 'we' => $g->where($f, true)->filter(fn ($p) => $p['we']['per']['b0'][$f])->count()];
        $out['check'] = [
            'questions' => $pairs->pluck('norm')->unique()->count(),
            'pairs' => $pairs->count(),
            'semQuestions' => $semRows->pluck('norm')->unique()->count(),
            'm' => $agree($pairs, 'm'),
            'c' => $agree($pairs, 'c'),
            'byLlm' => $pairs->groupBy('llm')->map(fn ($g, $l) => ['label' => self::llmLabel($l), 'pairs' => $g->count(), 'm' => $agree($g, 'm'), 'c' => $agree($g, 'c')])
                ->sortByDesc('pairs')->values()->all(),
            'rows' => $pairs->sortBy([['llm', 'asc'], ['prompt', 'asc']])->map(fn ($p) => [
                'prompt' => $p['prompt'], 'llm' => self::llmLabel($p['llm']), 'country' => $p['country'], 'run_on' => Carbon::parse($p['we']['run_on'])->format('j M'),
                'sem' => ['m' => $p['m'], 'c' => $p['c']], 'we' => $p['we']['per']['b0'],
            ])->values()->all(),
        ];

        // Topics: Semrush's own topics for the client, and the tracker's question groups.
        $out['topics'] = [
            'sem' => collect($sem['byBrand']['b0']['topics'] ?? [])->filter(fn ($t) => trim((string) ($t['name'] ?? '')) !== '' && (float) ($t['visibility'] ?? 0) > 0)->sortByDesc(fn ($t) => (float) ($t['volume'] ?? 0))->take(7)
                ->map(fn ($t) => [(string) $t['name'], (int) ($t['volume'] ?? 0), (float) ($t['visibility'] ?? 0) / 100])->values()->all(),
            'trk' => $runs->groupBy('topic')->filter(fn ($g, $t) => $t !== '')->map(fn ($g, $t) => [$t, $g->count(), $g->filter(fn ($r) => $r['per']['b0']['m'])->count() / $g->count()])
                ->filter(fn ($r) => $r[2] > 0)->sortByDesc(fn ($r) => $r[1] * $r[2])->take(7)->values()->all(),
        ];

        return $out;
    }

    /** Client first, then competitors, each with a fixed colour and its Semrush key. */
    private static function brands(array $in): array
    {
        $list = [['name' => $in['client']['name'] ?? 'Client', 'domain' => self::host($in['client']['domain'] ?? null), 'aliases' => $in['client']['aliases'] ?? [], 'client' => true]];
        foreach ($in['competitors'] ?? [] as $c) {
            $list[] = ['name' => $c['name'], 'domain' => self::host($c['domain'] ?? null), 'aliases' => $c['aliases'] ?? [], 'client' => false];
        }
        foreach ($list as $i => &$b) {
            $b['key'] = 'b'.$i;
            $b['color'] = $b['client'] ? self::ACCENT : self::OTHERS[($i - 1) % count(self::OTHERS)];
        }

        return $list;
    }

    /**
     * GA4's daily tables totalled over a date range, in the same shape traffic() reads for a month
     * (under the key '__range'), plus the month-row style totals. Empty when the sync has no daily data.
     */
    private static function rangeTraffic(array $tables, string $from, string $to): array
    {
        $in = fn ($rows) => collect($rows ?? [])->filter(fn ($v, $d) => $d >= $from && $d <= $to);
        $sum3 = function ($days) {
            $out = [];
            foreach ($days as $byKey) {
                foreach ($byKey as $k => [$s, $e, $r]) {
                    $o = $out[$k] ?? [0, 0, 0.0];
                    $out[$k] = [$o[0] + $s, $o[1] + $e, round($o[2] + $r, 2)];
                }
            }

            return $out;
        };
        $channels = $sum3($in($tables['channels_daily'] ?? []));
        $sources = $sum3($in($tables['ai_source_value_daily'] ?? []));
        $countries = $sum3($in($tables['ai_countries_daily'] ?? []));
        $countrySources = [];
        foreach ($in($tables['ai_country_sources_daily'] ?? []) as $byName) {
            foreach ($byName as $name => $cs) {
                foreach ($cs as $cc => $n) {
                    $countrySources[$name][$cc] = ($countrySources[$name][$cc] ?? 0) + $n;
                }
            }
        }
        $ai = $channels[GA4AnalyticsService::AI_CHANNEL] ?? null;
        $m = $channels ? [
            'ai_sessions' => $ai[0] ?? 0, 'ai_key_events' => $ai[1] ?? 0, 'ai_revenue' => $ai[2] ?? 0.0,
            'total_sessions' => array_sum(array_column($channels, 0)), 'total_key_events' => array_sum(array_column($channels, 1)),
        ] : [];
        $newUsers = $in($tables['ai_new_users_daily'] ?? []);
        $purchases = [];
        foreach ($in($tables['purchases_daily'] ?? []) as $byChannel) {
            foreach ($byChannel as $ch => [$n, $rev]) {
                $o = $purchases[$ch] ?? [0, 0.0];
                $purchases[$ch] = [$o[0] + $n, round($o[1] + $rev, 2)];
            }
        }
        $k = '__range';
        $tables['purchases_monthly'][$k] = $purchases;
        $tables['channels_monthly'][$k] = $channels;
        $tables['ai_sources_monthly'][$k] = array_map(fn ($v) => $v[0], $sources);
        $tables['ai_source_value_monthly'][$k] = $sources;
        $tables['ai_countries_monthly'][$k] = $countries;
        $tables['ai_country_sources_monthly'][$k] = $countrySources;
        $tables['ai_new_users_monthly'][$k] = $newUsers->isNotEmpty() ? (int) $newUsers->sum() : null;

        return [$m, $tables];
    }

    /** "24 Oct – 23 Nov 2026", or "1 – 23 Nov 2026" inside one month; short form drops the year. */
    public static function rangeLabel(string $from, string $to, bool $short = false): string
    {
        $f = Carbon::parse($from);
        $t = Carbon::parse($to);
        $y = $short ? '' : ' '.$t->format('Y');
        if ($f->isSameMonth($t)) {
            return ($f->day === $t->day ? '' : $f->format('j').' – ').$t->format('j M').$y;
        }

        return $f->format('j M').($f->year !== $t->year && ! $short ? ' '.$f->format('Y') : '').' – '.$t->format('j M').$y;
    }

    /** The Semrush capture that covers this month: the latest one taken by the end of the following month. */
    private static function semrushFor(array $reports, string $ym, array $brands): array
    {
        $limit = Carbon::parse($ym.'-01')->addMonth()->format('Y-m');
        $month = collect($reports)->pluck('report_month')->filter(fn ($m) => $m <= $limit)->max();
        if (! $month) {
            return ['available' => false, 'byBrand' => []];
        }
        $rows = collect($reports)->where('report_month', $month);
        $byBrand = [];
        foreach ($brands as $b) {
            $r = $b['client'] ? ($rows->firstWhere('is_client', true) ?? null) : null;
            $r ??= $b['domain'] ? $rows->first(fn ($x) => ! $x['is_client'] && AnswerAnalyzer::sameSite((string) $x['domain'], $b['domain'])) : null;
            if ($r) {
                $byBrand[$b['key']] = $r;
            }
        }
        $client = $byBrand['b0'] ?? null;

        return [
            'available' => (bool) $client,
            'month' => $month,
            'captured' => $client['captured_at'] ?? $rows->max('captured_at'),
            'byBrand' => $byBrand,
        ];
    }

    /**
     * Every visibility section from the weekly tracker's answers in this month (real AI sources only).
     * Same shape as visibility(), so the view does not care which source it got.
     */
    private static function trackerVisibility(array $runs, callable $inPeriod, array $brands, callable $nonBranded): array
    {
        $runs = collect($runs)->filter(fn ($r) => $inPeriod($r['run_on']) && ! AiEngineClient::simulated($r['engine']))->values();
        if ($runs->isEmpty()) {
            return ['available' => false];
        }
        // One row per answer and brand: did the answer name it, did it link to the brand's site.
        $rows = $runs->map(fn ($r) => ['prompt' => (string) $r['prompt'], 'llm' => $r['engine'], 'country' => strtolower((string) ($r['country'] ?? '')), 'topic' => trim((string) ($r['topic'] ?? '')), 'per' => self::brandHits($r, $brands)]);
        $count = fn (Collection $set, string $key, string $f) => $set->filter(fn ($r) => $r['per'][$key][$f])->count();
        $keys = collect($brands)->pluck('key');

        // Overview, client: every answer, branded questions included.
        $men = $count($rows, 'b0', 'm');
        $cit = $count($rows, 'b0', 'c');
        $menTotal = max(1, $men);
        $citTotal = max(1, $cit);
        $mc = fn (Collection $g, string $k) => $count($g, $k, 'm') + $count($g, $k, 'c');
        $topics = $rows->groupBy('topic')->map(fn ($g, $t) => [$t, $mc($g, 'b0')])->filter(fn ($r) => $r[0] !== '' && $r[1] > 0)->sortByDesc(1)->take(5)->values()->all();
        $countries = $rows->groupBy('country')->map(fn ($g, $cc) => [
            $cc, self::countryName($cc), $count($g, 'b0', 'm'), $count($g, 'b0', 'm') / $menTotal, $count($g, 'b0', 'c'), $count($g, 'b0', 'c') / $citTotal,
        ])->filter(fn ($r) => $r[0] !== '' && ($r[2] + $r[4]) > 0)->sortByDesc(2)->take(5)->values()->all();
        $llm = $rows->groupBy('llm')->map(fn ($g, $l) => [self::llmLabel($l), $count($g, 'b0', 'm') / $menTotal, $count($g, 'b0', 'c') / $citTotal, $count($g, 'b0', 'm')])
            ->sortByDesc(3)->values()->map(fn ($r) => array_slice($r, 0, 3))->all();

        // Share of voice: each brand's mentions + citations over all tracked brands', every answer.
        $sv = $keys->mapWithKeys(fn ($k) => [$k => ['mv' => $count($rows, $k, 'm'), 'cv' => $count($rows, $k, 'c')]]);
        $tm = max(1, $sv->sum('mv'));
        $tc = max(1, $sv->sum('cv'));
        $ta = max(1, $sv->sum(fn ($r) => $r['mv'] + $r['cv']));
        $sov = $sv->filter(fn ($r) => $r['mv'] + $r['cv'] > 0)->map(fn ($r, $k) => ['key' => $k, 'sov' => ($r['mv'] + $r['cv']) / $ta, 'm' => $r['mv'] / $tm, 'c' => $r['cv'] / $tc])
            ->sortByDesc('sov')->values()->all();

        // Market, topics and models: non-branded questions only.
        $nbRows = $rows->filter(fn ($r) => $nonBranded($r['prompt'].' | '.$r['topic']))->values();
        $share = function (string $f) use ($keys, $nbRows, $count) {
            $v = $keys->mapWithKeys(fn ($k) => [$k => $count($nbRows, $k, $f)]);

            return $v->map(fn ($n) => $n / max(1, $v->sum()))->sortDesc()->map(fn ($s, $k) => [$k, $s])->values()->all();
        };
        $topCountries = $nbRows->flatMap(fn ($r) => collect($r['per'])->filter(fn ($p) => $p['m'])->map(fn () => $r['country']))->filter()->countBy()->sortDesc()->take(5)->keys()->values();
        $cb = fn (string $f) => $keys->mapWithKeys(fn ($k) => [$k => $topCountries->map(fn ($cc) => $count($nbRows->where('country', $cc), $k, $f))->all()])->all();
        $heat = function (string $f) use ($nbRows, $keys, $count) {
            $totals = $nbRows->groupBy('topic')->map(fn ($g) => $keys->sum(fn ($k) => $count($g, $k, $f)))->filter(fn ($n, $t) => $t !== '' && $n > 0)->sortDesc()->take(7);

            return $totals->map(function ($n, $t) use ($nbRows, $keys, $count, $f) {
                $g = $nbRows->where('topic', $t);

                return [$t, $keys->map(fn ($k) => $count($g, $k, $f) / $n)->all()];
            })->values()->all();
        };
        // Share of voice by AI: the client and its main competitors only (the first SOV_LLM_COMPETITORS in the Competitors tab order).
        $focus = $keys->take(1 + self::SOV_LLM_COMPETITORS)->values();
        $sovLlm = $nbRows->groupBy('llm')->sortByDesc(fn ($g) => $g->count())->mapWithKeys(function ($g, $l) use ($focus, $mc) {
            $v = $focus->mapWithKeys(fn ($k) => [$k => $mc($g, $k)]);

            return [self::llmLabel($l) => $v->map(fn ($n) => $n / max(1, $v->sum()))->all()];
        })->all();
        $dates = $runs->pluck('run_on')->unique()->sort()->values();

        return [
            'available' => true,
            'source' => 'tracker',
            'captured' => Carbon::parse($dates->last())->format('j M Y'),
            'runDates' => $dates->map(fn ($d) => Carbon::parse($d)->format('j M'))->all(),
            'answers' => $rows->count(),
            'prompts' => $rows->pluck('prompt')->unique()->count(),
            'nonBrandedPrompts' => $nbRows->pluck('prompt')->unique()->count(),
            'models' => $rows->pluck('llm')->unique()->count(),
            'volume' => ['imp' => null, 'men' => $men, 'cit' => $cit],
            'sov' => $sov,
            'sovMissing' => [],
            'topics' => $topics,
            'countries' => $countries,
            'llm' => $llm,
            'market' => [
                'brands' => $keys->all(),
                'missing' => [],
                'bm' => $share('m'),
                'bc' => $share('c'),
                'countries' => $topCountries->map(fn ($cc) => [$cc, self::countryName($cc)])->all(),
                'cbm' => $cb('m'),
                'cbc' => $cb('c'),
            ],
            'heatM' => $heat('m'),
            'heatC' => $heat('c'),
            'sovLlm' => $sovLlm,
            'sovLlmBrands' => $focus->all(),
        ];
    }

    /** Observed Google AI Overviews + AI Mode impressions for the month, and which days Search Console covers. */
    /** Observed Google AI impressions summed over a date range, from the daily Search Console rows. */
    private static function gscAiRange(array $daily, string $from, string $to): ?array
    {
        $days = collect($daily)->filter(fn ($d) => ($d[0] ?? '') >= $from && ($d[0] ?? '') <= $to && ($d[3] ?? null) !== null)->sortBy(0)->values();
        if ($days->isEmpty()) {
            return null;
        }
        $span = (int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;

        return [
            'imp' => (int) $days->sum(3),
            'days' => $days->count(),
            'from' => Carbon::parse($days->first()[0])->format('j M'),
            'to' => Carbon::parse($days->last()[0])->format('j M'),
            'partial' => $days->count() < $span,
        ];
    }

    private static function gscAi(array $month, array $daily, string $ym): ?array
    {
        $imp = $month['ai_impressions'] ?? null;
        if ($imp === null) {
            return null;
        }
        $days = collect($daily)->filter(fn ($d) => str_starts_with((string) ($d[0] ?? ''), $ym) && ($d[3] ?? null) !== null)->pluck(0)->sort()->values();
        $inMonth = Carbon::parse($ym.'-01')->daysInMonth;

        return [
            'imp' => (int) $imp,
            'days' => $days->count() ?: null,
            'from' => $days->first() ? Carbon::parse($days->first())->format('j M') : null,
            'to' => $days->last() ? Carbon::parse($days->last())->format('j M') : null,
            'partial' => $days->isNotEmpty() && $days->count() < $inMonth,
        ];
    }

    /** Overview, market, topics and competitor share of voice from the Semrush exports. */
    private static function visibility(array $sem, array $brands, callable $nonBranded): array
    {
        if (! $sem['available']) {
            return ['available' => false];
        }
        $client = $sem['byBrand']['b0'];
        $rows = fn (string $key) => collect($sem['byBrand'][$key]['prompts'] ?? [])->map(fn ($p) => [
            'prompt' => (string) ($p['prompt'] ?? ''), 'llm' => (string) ($p['llm'] ?? ''), 'country' => strtolower((string) ($p['country'] ?? '')),
            'topic' => trim((string) ($p['topic_name'] ?? '')), 'm' => str_contains((string) ($p['categories'] ?? ''), 'mentions_target'),
            'c' => str_contains((string) ($p['categories'] ?? ''), 'cites_target'),
        ]);
        $mine = $rows('b0');

        // Volume: estimated impressions = Σ topic volume × share of answers naming the brand.
        $metrics = $client['metrics'] ?? [];
        $imp = collect($client['topics'] ?? [])->sum(fn ($t) => (float) ($t['volume'] ?? 0) * (float) ($t['visibility'] ?? 0) / 100);
        $volume = [
            'imp' => $client['topics'] ? (int) round($imp) : null,
            'men' => $mine->isNotEmpty() ? $mine->where('m', true)->count() : ($metrics['mentions'] ?? null),
            'cit' => $mine->isNotEmpty() ? $mine->where('c', true)->count() : ($metrics['citations'] ?? null),
            'topics' => count($client['topics'] ?? []),
            'demand' => (int) collect($client['topics'] ?? [])->sum(fn ($t) => (float) ($t['volume'] ?? 0)),
        ];

        // Share of voice: brand summaries (mentions + citations), every tracked brand with a Semrush summary.
        $sv = collect($brands)->filter(fn ($b) => isset($sem['byBrand'][$b['key']]['metrics']['mentions']))
            ->map(fn ($b) => ['key' => $b['key'], 'mv' => (int) $sem['byBrand'][$b['key']]['metrics']['mentions'], 'cv' => (int) ($sem['byBrand'][$b['key']]['metrics']['citations'] ?? 0)]);
        $tm = max(1, $sv->sum('mv'));
        $tc = max(1, $sv->sum('cv'));
        $ta = max(1, $sv->sum(fn ($r) => $r['mv'] + $r['cv']));
        $sov = $sv->map(fn ($r) => ['key' => $r['key'], 'sov' => ($r['mv'] + $r['cv']) / $ta, 'm' => $r['mv'] / $tm, 'c' => $r['cv'] / $tc])->sortByDesc('sov')->values()->all();

        // Overview breakdowns for the client (all prompts).
        $topics = $mine->groupBy('topic')->map(fn ($g, $t) => [$t, $g->where('m', true)->count() + $g->where('c', true)->count()])
            ->filter(fn ($r) => $r[0] !== '' && $r[1] > 0)->sortByDesc(1)->take(5)->values()->all();
        $menTotal = max(1, $mine->where('m', true)->count());
        $citTotal = max(1, $mine->where('c', true)->count());
        $countries = $mine->groupBy('country')->map(fn ($g, $cc) => [
            $cc, self::countryName($cc), $g->where('m', true)->count(), $g->where('m', true)->count() / $menTotal,
            $g->where('c', true)->count(), $g->where('c', true)->count() / $citTotal,
        ])->filter(fn ($r) => $r[0] !== '')->sortByDesc(2)->take(5)->values()->all();
        $llm = $mine->groupBy('llm')->map(fn ($g, $l) => [self::llmLabel($l), $g->where('m', true)->count() / $menTotal, $g->where('c', true)->count() / $citTotal, $g->where('m', true)->count()])
            ->sortByDesc(3)->values()->map(fn ($r) => array_slice($r, 0, 3))->all();

        // Market: non-branded answers, brands that have a prompt export.
        $withPrompts = collect($brands)->filter(fn ($b) => ! empty($sem['byBrand'][$b['key']]['prompts']))->values();
        $missing = collect($brands)->filter(fn ($b) => empty($sem['byBrand'][$b['key']]['prompts']))->pluck('name')->values()->all();
        $nb = $withPrompts->mapWithKeys(fn ($b) => [$b['key'] => $rows($b['key'])->filter(fn ($r) => $nonBranded($r['prompt'].' | '.$r['topic']))->values()]);
        $sumBy = fn (string $f) => $nb->map(fn ($r) => $r->where($f, true)->count());
        $mAll = $sumBy('m');
        $cAll = $sumBy('c');
        $share = fn (Collection $v) => $v->map(fn ($n) => $n / max(1, $v->sum()))->sortDesc()->map(fn ($s, $k) => [$k, $s])->values()->all();

        $topCountries = $nb->flatMap(fn ($r) => $r->where('m', true)->pluck('country'))->filter()->countBy()->sortDesc()->take(5)->keys()->values();
        $cb = fn (string $f) => $nb->map(fn ($r) => $topCountries->map(fn ($cc) => $r->where($f, true)->where('country', $cc)->count())->all())->all();

        $heat = function (string $f) use ($nb, $brands) {
            $topicTotals = $nb->flatMap(fn ($r) => $r->where($f, true)->pluck('topic'))->filter()->countBy()->sortDesc()->take(7);

            return $topicTotals->keys()->map(function ($t) use ($nb, $f, $brands) {
                $counts = $nb->map(fn ($r) => $r->where($f, true)->where('topic', $t)->count());
                $sum = max(1, $counts->sum());

                return [$t, collect($brands)->map(fn ($b) => $counts->has($b['key']) ? $counts[$b['key']] / $sum : null)->all()];
            })->values()->all();
        };

        $models = $nb->flatMap(fn ($r) => $r->pluck('llm'))->filter()->countBy()->sortDesc()->keys()->values();
        $sovLlm = $models->mapWithKeys(function ($l) use ($nb) {
            $v = $nb->map(fn ($r) => $r->where('llm', $l)->filter(fn ($x) => $x['m'])->count() + $r->where('llm', $l)->filter(fn ($x) => $x['c'])->count());

            return [self::llmLabel($l) => $v->map(fn ($n) => $n / max(1, $v->sum()))->all()];
        })->all();

        return [
            'available' => true,
            'captured' => $sem['captured'] ? Carbon::parse($sem['captured'])->format('j M Y') : $sem['month'],
            'answers' => $mine->count(),
            'prompts' => $mine->pluck('prompt')->unique()->count(),
            'nonBrandedPrompts' => $mine->filter(fn ($r) => $nonBranded($r['prompt'].' | '.$r['topic']))->pluck('prompt')->unique()->count(),
            'models' => $mine->pluck('llm')->filter()->unique()->count(),
            'volume' => $volume,
            'sov' => $sov,
            'sovMissing' => collect($brands)->filter(fn ($b) => ! isset($sem['byBrand'][$b['key']]['metrics']['mentions']))->pluck('name')->values()->all(),
            'topics' => $topics,
            'countries' => $countries,
            'llm' => $llm,
            'market' => [
                'brands' => $withPrompts->pluck('key')->all(),
                'missing' => $missing,
                'bm' => $share($mAll),
                'bc' => $share($cAll),
                'countries' => $topCountries->map(fn ($cc) => [$cc, self::countryName($cc)])->all(),
                'cbm' => $cb('m'),
                'cbc' => $cb('c'),
            ],
            'heatM' => $heat('m'),
            'heatC' => $heat('c'),
            'sovLlm' => $sovLlm,
            'sovLlmBrands' => $withPrompts->pluck('key')->take(1 + self::SOV_LLM_COMPETITORS)->values()->all(),
        ];
    }

    /** Sentiment and third-party sources from the weekly prompt tracker (real AI answers). */
    private static function tracker(array $runs, callable $inPeriod, array $brands, callable $nonBranded): array
    {
        $first = collect($runs)->reject(fn ($r) => AiEngineClient::simulated($r['engine']))->min('run_on');
        $runs = collect($runs)->filter(fn ($r) => $inPeriod($r['run_on']) && ! AiEngineClient::simulated($r['engine']));
        $named = $runs->where('mentioned', true)->filter(fn ($r) => $r['sentiment']);
        $own = collect($brands)->pluck('domain')->filter()->all();
        $domains = $runs->filter(fn ($r) => $nonBranded($r['prompt']))
            ->flatMap(fn ($r) => collect($r['sources'])->pluck('domain')->filter()->map(fn ($d) => preg_replace('/^www\./', '', strtolower($d)))->unique())
            ->reject(fn ($d) => collect($own)->contains(fn ($o) => AnswerAnalyzer::sameSite($d, $o)))
            ->countBy()->sortDesc();
        $dTotal = max(1, $domains->sum());

        // Each brand's own pages that answers link to: one count per answer and page, top 5 per brand.
        $pages = collect($brands)->filter(fn ($b) => $b['domain'])->mapWithKeys(function ($b) use ($runs) {
            $links = $runs->flatMap(fn ($r) => collect($r['sources'] ?? [])
                ->filter(fn ($x) => AnswerAnalyzer::sameSite((string) ($x['domain'] ?? parse_url((string) ($x['url'] ?? ''), PHP_URL_HOST) ?? ''), $b['domain']))
                ->map(fn ($x) => self::pageKey((string) ($x['url'] ?? '')))->filter()
                ->unique(fn ($u) => self::pageGroup($u))->values());
            // The same article under different slugs counts once; it is shown by its most linked address.
            $hits = $links->groupBy(fn ($u) => self::pageGroup($u))->map(fn ($g) => [$g->countBy()->sortDesc()->keys()->first(), $g->count()])->sortByDesc(1);
            $total = max(1, $links->count());

            return [$b['key'] => ['total' => $links->count(), 'pages' => $hits->take(5)->map(fn ($h) => [$h[0], $h[1], $h[1] / $total])->values()->all()]];
        })->all();

        // Tone per brand: every rated mention of the client or a competitor this month.
        $tones = [];
        foreach ($runs as $r) {
            foreach ((array) ($r['brands'] ?? []) as $b) {
                if (($b['rank'] ?? null) === null) {
                    continue;
                }
                $tone = $b['sentiment'] ?? (! empty($b['client']) ? $r['sentiment'] : null);
                if ($tone) {
                    $k = ! empty($b['client']) ? '__client' : $b['name'];
                    $tones[$k]['men'] = ($tones[$k]['men'] ?? 0) + 1;
                    $tones[$k]['pos'] = ($tones[$k]['pos'] ?? 0) + ($tone === 'positive' ? 1 : 0);
                    $tones[$k]['neu'] = ($tones[$k]['neu'] ?? 0) + ($tone === 'neutral' ? 1 : 0);
                    $tones[$k]['neg'] = ($tones[$k]['neg'] ?? 0) + ($tone === 'negative' ? 1 : 0);
                }
            }
        }
        $brandTone = collect($brands)->map(function ($b) use ($tones) {
            $t = $tones[$b['client'] ? '__client' : $b['name']] ?? null;

            return $t ? ['key' => $b['key'], 'name' => $b['name'], 'client' => $b['client'], 'pos' => $t['pos'], 'neu' => $t['neu'], 'neg' => $t['neg'], 'men' => $t['men'], 's' => $t['pos'] / $t['men']] : null;
        })->filter()->sortBy([fn ($a, $b) => $b['client'] <=> $a['client'], fn ($a, $b) => $b['men'] <=> $a['men']])->values();
        // The client, its 5 most-rated competitors, and every other competitor summed into one row.
        $rest = $brandTone->where('client', false)->slice(self::SOV_LLM_COMPETITORS);
        $brandTone = $brandTone->where('client', true)->merge($brandTone->where('client', false)->take(self::SOV_LLM_COMPETITORS))->values();
        if ($rest->isNotEmpty()) {
            $sum = fn ($f) => $rest->sum($f);
            $brandTone->push(['key' => 'other', 'name' => 'Other competitors ('.$rest->count().')', 'client' => false, 'other' => true,
                'pos' => $sum('pos'), 'neu' => $sum('neu'), 'neg' => $sum('neg'), 'men' => $sum('men'), 's' => $sum('pos') / max(1, $sum('men')),
                'names' => $rest->pluck('name')->all()]);
        }
        $brandTone = $brandTone->all();

        return [
            'answers' => $runs->count(),
            // When the month has no answers: when the tracker started, and the first month that has them.
            'firstRun' => $first ? Carbon::parse($first)->format('j M Y') : null,
            'firstMonth' => $first ? Carbon::parse($first)->format('F Y') : null,
            'brandSentiment' => $brandTone,
            'sentiment' => $named->isNotEmpty() ? ['pos' => $named->where('sentiment', 'positive')->count(), 'neu' => $named->where('sentiment', 'neutral')->count(), 'neg' => $named->where('sentiment', 'negative')->count(),
                'men' => $named->count(), 's' => $named->where('sentiment', 'positive')->count() / $named->count()] : null,
            'domains' => $domains->take(10)->map(fn ($n, $d) => [$d, $n / $dTotal])->values()->all(),
            'pages' => $pages,
        ];
    }

    /** A cited page as host + path: no scheme, www, query (utm tags), fragment or trailing slash. */
    public static function pageKey(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! $host) {
            return null;
        }
        $path = rtrim(str_replace(' ', '-', rawurldecode((string) parse_url($url, PHP_URL_PATH))), '/');

        return preg_replace('/^www\./', '', strtolower($host)).$path;
    }

    /** Store blogs (Salla) put the article id last, after a slug that varies: /ar/blog/<slug>/a-123 is one page whatever the slug. */
    private static function pageGroup(string $page): string
    {
        return preg_replace('#/blog/[^/]*/(a-\d+)$#u', '/blog/*/$1', $page);
    }

    /** GA4 and Clarity numbers for the month. */
    private static function traffic(array $m, array $tables, string $ym, ?string $siteHost, ?array $range = null): array
    {
        // Purchases and average order value: AI Assistant channel against the whole site (GA4).
        $byChannel = $tables['purchases_monthly'][$ym] ?? null;
        $orders = $byChannel ? [
            'ai' => $byChannel[GA4AnalyticsService::AI_CHANNEL] ?? [0, 0.0],
            'site' => [array_sum(array_column($byChannel, 0)), array_sum(array_column($byChannel, 1))],
        ] : [];
        $clarity = $tables['clarity'] ?? [];
        $clarityMonth = self::captureMonth($tables['captions']['Clarity_AI'] ?? null);
        // Clarity is a 30-day snapshot: in a date range it shows when its capture day falls inside the range.
        $captured = self::captureDate($tables['captions']['Clarity_AI'] ?? null);
        $clarityOn = $clarity && ($range ? ($captured && $captured >= $range['from'] && $captured <= $range['to']) : $clarityMonth === $ym);
        $sessions = $m['ai_sessions'] ?? null;
        $total = $m['total_sessions'] ?? null;
        $aiRate = $sessions ? ($m['ai_key_events'] ?? 0) / $sessions : null;
        $siteRate = $total && ($m['total_key_events'] ?? null) !== null ? $m['total_key_events'] / $total : null;

        $assistants = collect($tables['ai_sources_monthly'][$ym] ?? [])->sortDesc();
        $silent = collect(self::ASSISTANTS)->reject(fn ($a) => ($assistants[$a] ?? 0) > 0)->values()->all();

        // Channels: GA4 default channel groups, grouped the way the report compares them.
        $groupOf = fn (string $ch) => match ($ch) {
            'Paid Search' => 'Google Ads',
            'Organic Search' => 'Google organic',
            'Direct' => 'Direct',
            'AI Assistant' => 'AI assistants',
            'Paid Social', 'Paid Other', 'Paid Video', 'Paid Shopping', 'Display', 'Cross-network', 'Audio' => 'Paid social and other paid',
            default => 'Everything else',
        };
        $groups = [];
        $members = [];
        foreach ($tables['channels_monthly'][$ym] ?? [] as $ch => [$s, $k, $r]) {
            $g = $groupOf($ch);
            $groups[$g] ??= [0, 0, 0.0];
            $groups[$g] = [$groups[$g][0] + $s, $groups[$g][1] + $k, $groups[$g][2] + $r];
            $members[$g][] = $ch;
        }
        $groupOrders = [];
        foreach ($byChannel ?? [] as $ch => [$n, $rev]) {
            $g = $groupOf($ch);
            $groupOrders[$g] = [($groupOrders[$g][0] ?? 0) + $n, ($groupOrders[$g][1] ?? 0) + $rev];
        }
        // One row per channel group, best revenue per visit first, the whole site last as the benchmark.
        $siteRow = $groups ? [array_sum(array_column($groups, 0)), array_sum(array_column($groups, 1)), array_sum(array_column($groups, 2))] : null;
        $row = fn (string $label, array $g, ?array $o, array $mem) => [
            'label' => $label, 'sessions' => $g[0], 'rate' => $g[0] ? $g[1] / $g[0] : null, 'rpv' => $g[0] ? $g[2] / $g[0] : null,
            'purchases' => $o[0] ?? null, 'aov' => ($o[0] ?? 0) > 0 ? $o[1] / $o[0] : null, 'members' => $mem,
            'ai' => $label === 'AI assistants', 'site' => $label === 'Whole site',
        ];
        $channelRows = collect($groups)->filter(fn ($g) => $g[0] > 0)->map(fn ($g, $l) => $row($l, $g, $groupOrders[$l] ?? null, $members[$l] ?? []))
            ->sortByDesc('rpv')->values();
        if ($siteRow && $siteRow[0] > 0) {
            $channelRows->push($row('Whole site', $siteRow, $orders['site'] ?? null, []));
        }
        if ($groups) {
            $groups['Whole site'] = [array_sum(array_column($groups, 0)), array_sum(array_column($groups, 1)), array_sum(array_column($groups, 2))];
        }
        $per = fn (int $i) => collect($groups)->filter(fn ($g) => $g[0] > 0)->map(fn ($g) => $g[$i] / $g[0])->sortDesc()->map(fn ($v, $l) => [$l, $v])->values()->all();
        $kev = $per(1);
        $ai = collect($kev)->firstWhere(0, 'AI assistants');
        $site = collect($kev)->firstWhere(0, 'Whole site');

        $beh = $clarity['behaviour'] ?? [];
        $pages = $clarityOn ? collect($clarity['pages'] ?? [])->sortByDesc('citations') : collect();
        $pageTotal = (int) ($clarity['summary']['Citations'] ?? $pages->sum('citations'));
        $host = $siteHost ? preg_replace('/^www\./', '', strtolower($siteHost)) : '';

        // Where AI visitors are (GA4 country of sessions from AI assistants): top 5 by sessions.
        $byCountry = collect($tables['ai_countries_monthly'][$ym] ?? []);
        $cSess = max(1, $byCountry->sum(fn ($c) => $c[0]));
        $cKev = max(1, $byCountry->sum(fn ($c) => $c[1]));
        $countries = $byCountry->sortByDesc(fn ($c) => $c[0])->take(5)
            ->map(fn ($c, $cc) => [strtolower($cc), self::countryName($cc), (int) $c[0], $c[0] / $cSess, (int) $c[1], $c[1] / $cKev])->values()->all();
        // Countries where AI visitors bought: ranked by key events, then revenue.
        $kevCountries = $byCountry->filter(fn ($c) => $c[1] > 0)->sortBy([[1, 'desc'], [2, 'desc']])->take(5)
            ->map(fn ($c, $cc) => [strtolower($cc), self::countryName($cc), (int) $c[1], $c[1] / $cKev, (float) $c[2]])->values()->all();
        // Each assistant's biggest country, e.g. ChatGPT: Saudi Arabia 70%.
        $assistantTop = collect($tables['ai_country_sources_monthly'][$ym] ?? [])->map(function ($cs, $name) {
            $total = max(1, array_sum($cs));
            arsort($cs);
            $cc = (string) array_key_first($cs);

            return ['assistant' => $name, 'country' => self::countryName($cc), 'share' => $cs[$cc] / $total, 'sessions' => $total];
        })->sortByDesc('sessions')->values()->all();

        return [
            'available' => $sessions !== null,
            'clarity' => $clarityOn,
            'clarityLabel' => $clarityMonth ? Carbon::parse($clarityMonth.'-01')->format('M Y') : null,
            'sessions' => $sessions,
            'share' => $sessions !== null && $total ? $sessions / $total : null,
            'aiRate' => $aiRate,
            'siteRate' => $siteRate,
            'lift' => $aiRate !== null && $siteRate ? $aiRate / $siteRate : null,
            'revenue' => $m['ai_revenue'] ?? null,
            'keyEvents' => $m['ai_key_events'] ?? null,
            'newUsers' => $tables['ai_new_users_monthly'][$ym] ?? null,
            'purchases' => $orders['ai'][0] ?? null,
            'aov' => ($orders['ai'][0] ?? 0) > 0 ? $orders['ai'][1] / $orders['ai'][0] : null,
            'sitePurchases' => $orders['site'][0] ?? null,
            'siteAov' => ($orders['site'][0] ?? 0) > 0 ? $orders['site'][1] / $orders['site'][0] : null,
            'referrals' => $clarityOn ? ($clarity['summary']['AI-referred sessions (Clarity)'] ?? null) : null,
            'assistants' => $assistants->map(fn ($n, $a) => [$a, (int) $n])->values()->all(),
            // What each assistant brought in this month: [name, sessions, key events, revenue], most revenue first.
            'assistantValue' => collect($tables['ai_source_value_monthly'][$ym] ?? [])
                ->map(fn ($v, $name) => [$name, (int) $v[0], (int) $v[1], (float) $v[2]])
                ->sortBy([[3, 'desc'], [1, 'desc']])->values()->all(),
            'countries' => $countries,
            // A month still in progress: GA4 is synced only up to this day.
            'through' => ($to = $tables['live_sync']['to'] ?? null) && ($range
                    ? $to < $range['to'] && $to >= $range['from']
                    : str_starts_with($to, $ym) && $to < Carbon::parse($ym.'-01')->endOfMonth()->toDateString())
                ? Carbon::parse($to)->format('j M') : null,
            'kevCountries' => $kevCountries,
            'countryKeyEvents' => $byCountry->isNotEmpty() ? (int) $byCountry->sum(fn ($c) => $c[1]) : null,
            'countrySessions' => $byCountry->isNotEmpty() ? (int) $byCountry->sum(fn ($c) => $c[0]) : null,
            'assistantTop' => $assistantTop,
            'silent' => $silent,
            'behaviour' => $clarityOn && $beh ? [
                'sessions' => $beh['Sessions']['ai'] ?? null, 'scroll' => $beh['Scroll depth']['ai'] ?? null,
                'dead' => $beh['Dead clicks']['ai'] ?? null, 'quick' => $beh['Quick backs']['ai'] ?? null,
                'site' => ['sessions' => $beh['Sessions']['site'] ?? null, 'scroll' => $beh['Scroll depth']['site'] ?? null, 'dead' => $beh['Dead clicks']['site'] ?? null, 'quick' => $beh['Quick backs']['site'] ?? null],
            ] : null,
            'kev' => $kev,
            'channelRows' => $channelRows->all(),
            'rps' => $per(2),
            'aiLeads' => $ai && $site ? $ai[1] > $site[1] : null,
            'pages' => $pages->take(5)->map(fn ($p) => [$host.$p['page'], (int) $p['citations'], $pageTotal ? $p['citations'] / $pageTotal : 0])->values()->all(),
        ];
    }

    /** "What each section runs on today" rows, from what is actually loaded. */
    private static function coverage(array $d, array $engines): array
    {
        $v = $d['visibility'];
        $t = $d['traffic'];
        $tr = $d['tracker'];
        $isTrk = ($v['source'] ?? null) === 'tracker';
        $trPages = collect($tr['pages'] ?? [])->sum('total') > 0;
        $real = array_filter($engines, fn ($e) => ! AiEngineClient::simulated($e));
        $trackerName = 'Weekly AI question tracker'.($real ? ' ('.count($real).' AI sources)' : '');
        $trackerTag = [$trackerName, $tr['answers'] > 0];
        $stack = fn (array $tags) => array_map(fn ($x) => is_array($x) ? $x : [$x, true], $tags);
        $missing = $v['available'] ? $v['market']['missing'] : [];
        $g = $v['volume']['gsc'] ?? null;
        $gscTag = ['Search Console (AI Overviews + AI Mode)', (bool) $g];
        $status = ! $v['available'] ? 'No AI answers for this month'
            : ($isTrk ? 'Real · tracker, '.number_format($v['answers']).' answers ('.self::list($v['runDates']).')' : 'Real · Semrush capture '.$v['captured'].' (being replaced)');
        $none = 'No tracker answers or Semrush capture for this month.';
        $retire = $isTrk ? [] : [['Semrush AI Visibility (CSV upload, being retired)', true]];
        $impNote = $g ? 'Impressions are observed in Search Console'.($g['partial'] && $g['to'] ? ', '.$g['from'].' to '.$g['to'].' only' : '').'.' : 'No Search Console AI impressions for this month'.($v['available'] && ! $isTrk ? '; Semrush estimate shown' : '').'.';

        return [
            ['Overview', 'Volume, share of voice, sentiment, topics, countries, AI sources',
                $v['available'] ? ($tr['sentiment'] && $g && ! $g['partial'] && $isTrk ? 'ok' : 'part') : ($g ? 'part' : 'no'),
                $status,
                $v['available'] ? trim($impNote.' '.($tr['sentiment'] ? 'Sentiment from the tracker.' : 'Sentiment waits for tracker answers.')) : $none.' '.$impNote,
                $stack(array_merge([$trackerTag, $gscTag, ['GA4 Data API (AI visitors by country)', (bool) $t['countries']]], $retire, ['MySQL']))],
            ['Market and competitors', 'Brand shares, top countries',
                ! $v['available'] ? 'no' : ($missing ? 'part' : 'ok'),
                $status,
                ! $v['available'] ? $none : ($missing ? 'No prompt export yet for '.self::list($missing).'. ' : '').'Counts non-branded questions only'.($isTrk ? ', all '.count($d['brands']).' tracked brands.' : '.'),
                $stack(array_merge([$trackerTag], $retire, ['MySQL']))],
            ['Topics', 'Topic by brand tables',
                ! $v['available'] ? 'no' : 'part',
                $status,
                $isTrk ? 'Topic labels come from the tracked questions; most hold one question each until the new question list groups them.' : 'Uses the Semrush topic names: the 7 topics with the most non-branded mentions or citations.',
                $stack(array_merge([$trackerTag], $retire, [['Topic groups on the new question list', false], 'MySQL']))],
            ['Competitors', 'Sentiment, share of voice by AI source, pages, domains',
                ! $v['available'] ? 'no' : ($tr['sentiment'] && $tr['domains'] && ($trPages || $t['pages']) ? 'ok' : 'part'),
                $status,
                trim(($tr['answers'] ? '' : 'Competitor sentiment, cited pages and third-party domains need tracker answers. ')
                    .($trPages ? 'Cited pages come from the links in tracker answers, for every brand.' : ($t['pages'] ? 'Cited pages come from Clarity (Copilot), '.$d['client'].' only.' : 'No cited pages: no links in tracker answers and no Clarity export.'))),
                $stack(array_merge([$trackerTag], $retire, $trPages ? [] : ['Microsoft Clarity (workbook upload)'], ['MySQL']))],
            ['AI traffic', 'GA4 sessions, conversion, revenue, purchases, AOV, new users',
                $t['available'] ? 'ok' : 'no',
                $t['available'] ? 'Real · '.$d['monthLabel'] : 'No GA4 data for this month',
                'GA4 live sync. AI sessions are a floor.',
                $stack(['GA4 Data API (live sync)', 'MySQL'])],
            ['Behaviour', 'Clarity sessions, scroll, dead clicks, quick backs',
                $t['behaviour'] ? 'ok' : 'no',
                $t['behaviour'] ? 'Real · AI visitors' : 'Not captured for this month',
                $t['behaviour'] ? 'Clarity export filtered to AI referrers ('.$t['clarityLabel'].').' : 'Upload the Clarity export for this month'.($t['clarityLabel'] ? ' (latest is '.$t['clarityLabel'].')' : '').'.',
                $stack(['Microsoft Clarity (workbook upload)', 'MySQL'])],
            ['Trend over time', '', 'no', 'Not built yet', 'Specified later.', $stack([['Monthly snapshots in MySQL', false]])],
        ];
    }

    public static function isBranded(string $prompt, array $brands): bool
    {
        foreach ($brands as $b) {
            foreach (AnswerAnalyzer::spellings($b) as $s) {
                $pattern = preg_match('/^[\p{Latin}0-9 .\-&\']+$/u', $s)
                    ? '/(?<![\p{L}\p{N}])'.preg_quote($s, '/').'(?![\p{L}\p{N}])/iu'
                    : '/'.preg_quote($s, '/').'/u';
                if (preg_match($pattern, $prompt)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function captureDate(?string $caption): ?string
    {
        if ($caption && preg_match('/(\d{1,2})\s+([A-Za-z]{3})[a-z]*\s+(\d{4})/', $caption, $m)) {
            try {
                return Carbon::parse("{$m[1]} {$m[2]} {$m[3]}")->toDateString();
            } catch (\Throwable) {
            }
        }

        return null;
    }

    private static function captureMonth(?string $caption): ?string
    {
        if ($caption && preg_match('/(\d{1,2})\s+([A-Za-z]{3})[a-z]*\s+(\d{4})/', $caption, $m)) {
            try {
                return Carbon::parse("{$m[1]} {$m[2]} {$m[3]}")->format('Y-m');
            } catch (\Throwable) {
            }
        }

        return null;
    }

    public static function llmLabel(string $key): string
    {
        return self::LLM_LABELS[$key] ?? ucwords(str_replace('_', ' ', $key));
    }

    public static function countryName(string $cc): string
    {
        $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.strtoupper($cc), 'en') : '';

        return $name && strtoupper($name) !== strtoupper($cc) ? $name : strtoupper($cc);
    }

    private static function host(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $h = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);

        return $h ? preg_replace('/^www\./', '', strtolower($h)) : null;
    }

    private static function list(array $names): string
    {
        return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' and '.end($names) : implode('', $names);
    }
}
