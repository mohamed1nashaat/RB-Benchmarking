<?php

namespace Tests\Unit;

use App\Services\AiVisibilityPartOne;
use Tests\TestCase;

class AiVisibilityPartOneTest extends TestCase
{
    private function prompt(string $llm, string $country, string $topic, string $cat, string $text = 'best honey shop'): array
    {
        return ['llm' => $llm, 'country' => $country, 'topic_name' => $topic, 'categories' => $cat, 'prompt' => $text];
    }

    private function input(array $over = []): array
    {
        $client = [
            $this->prompt('chatgpt', 'sa', 'Honey shops', 'mentions_target'),
            $this->prompt('chatgpt', 'sa', 'Honey shops', 'mentions_target;cites_target', 'where to buy honey'),
            $this->prompt('gemini', 'ae', 'Sidr honey', 'cites_target', 'sidr honey price'),
            // Branded: names the client in Arabic, so it counts in the overview but not the market.
            $this->prompt('gemini', 'sa', 'Honey shops', 'mentions_target', 'هل عسل الشفاء أصلي'),
        ];
        $rival = [
            $this->prompt('chatgpt', 'sa', 'Honey shops', 'cites_target'),
            $this->prompt('chatgpt', 'sa', 'Honey shops', 'cites_target', 'رشوف عسل'),
        ];

        return array_replace([
            'client' => ['name' => 'Brand', 'domain' => 'brand.com', 'aliases' => ['عسل الشفاء']],
            'competitors' => [
                ['name' => 'Rival', 'domain' => 'rival.com', 'aliases' => ['رشوف']],
                ['name' => 'Quiet', 'domain' => 'quiet.com', 'aliases' => []],
            ],
            'semrush' => [
                ['domain' => 'brand.com', 'is_client' => true, 'report_month' => '2026-11', 'captured_at' => '2026-11-10',
                    'metrics' => ['mentions' => 3, 'citations' => 2], 'topics' => [['volume' => 1000, 'visibility' => 20], ['volume' => 500, 'visibility' => 10]], 'prompts' => $client],
                ['domain' => 'rival.com', 'is_client' => false, 'report_month' => '2026-11', 'captured_at' => '2026-11-10',
                    'metrics' => ['mentions' => 1, 'citations' => 4], 'topics' => [], 'prompts' => $rival],
                ['domain' => 'quiet.com', 'is_client' => false, 'report_month' => '2026-11', 'captured_at' => '2026-11-10',
                    'metrics' => ['mentions' => 0, 'citations' => 0], 'topics' => [], 'prompts' => []],
            ],
            'months' => [
                '2026-10' => ['ai_sessions' => 200, 'ai_key_events' => 8, 'ai_revenue' => 2000, 'total_sessions' => 10000, 'total_key_events' => 200],
                '2026-11' => ['ai_sessions' => 50, 'ai_key_events' => 1, 'ai_revenue' => 100, 'total_sessions' => 3000, 'total_key_events' => 30],
            ],
            'tables' => [
                'channels_monthly' => ['2026-10' => ['AI Assistant' => [200, 8, 2000], 'Paid Search' => [1000, 50, 9000], 'Referral' => [800, 2, 100], 'Paid Social' => [8000, 140, 20000]]],
                'ai_sources_monthly' => ['2026-10' => ['ChatGPT' => 190, 'Gemini' => 10]],
                'ai_new_users_monthly' => ['2026-10' => 150],
                'ai_source_value_monthly' => ['2026-10' => ['Gemini' => [10, 0, 0.0], 'ChatGPT' => [190, 8, 2000.0]]],
                'ai_countries_monthly' => ['2026-10' => ['AE' => [20, 0, 0.0], 'SA' => [80, 4, 900.0]]],
                'ai_country_sources_monthly' => ['2026-10' => ['ChatGPT' => ['SA' => 70, 'AE' => 20], 'Perplexity' => ['SA' => 10]]],
                'captions' => ['Clarity_AI' => 'Captured 27 Oct 2026, last 30 days.'],
                'clarity' => ['pages' => [['page' => '/en', 'citations' => 30], ['page' => '/ar', 'citations' => 10]], 'summary' => ['Citations' => 40, 'AI-referred sessions (Clarity)' => 120],
                    'behaviour' => ['Sessions' => ['ai' => 100, 'site' => 9000], 'Scroll depth' => ['ai' => .5, 'site' => .4], 'Dead clicks' => ['ai' => .05, 'site' => .07], 'Quick backs' => ['ai' => .1, 'site' => .12]]],
            ],
            'runs' => [],
            'siteHost' => 'store.brand.com',
            'month' => null,
            'today' => '2026-11-18',
        ], $over);
    }

    public function test_defaults_to_the_latest_complete_month_and_uses_the_capture_that_covers_it(): void
    {
        $d = AiVisibilityPartOne::build($this->input());

        $this->assertSame('2026-10', $d['month']);
        $this->assertTrue($d['visibility']['available']);
        $this->assertSame('10 Nov 2026', $d['visibility']['captured']);
        // No Semrush capture by the end of the following month: visibility sections stay empty.
        $this->assertFalse(AiVisibilityPartOne::build($this->input(['month' => '2026-08', 'months' => ['2026-08' => ['ai_sessions' => 1, 'total_sessions' => 10]]]))['visibility']['available']);
    }

    public function test_overview_counts_every_answer_and_estimates_impressions_from_topic_demand(): void
    {
        $v = AiVisibilityPartOne::build($this->input())['visibility'];

        // No tracker answers and no Search Console numbers: Semrush fills the month, impressions are its estimate.
        $this->assertSame('semrush', $v['source']);
        $this->assertSame(['imp' => 250, 'impSource' => 'semrush', 'gsc' => null, 'est' => null, 'men' => 3, 'cit' => 2, 'topics' => 2, 'demand' => 1500], $v['volume']);
        $this->assertEquals(['sa', 'Saudi Arabia', 3, 1.0, 1, 0.5], $v['countries'][0]);
        $this->assertSame(['ChatGPT', 2 / 3, 0.5], $v['llm'][0]);
        $this->assertSame([['Honey shops', 4], ['Sidr honey', 1]], $v['topics']);
        // Share of voice from brand summaries: (3+2) / (3+2+1+4+0).
        $this->assertEqualsWithDelta(0.5, collect($v['sov'])->firstWhere('key', 'b0')['sov'], 1e-9);
    }

    public function test_market_uses_non_branded_prompts_in_any_spelling_and_lists_brands_without_exports(): void
    {
        $v = AiVisibilityPartOne::build($this->input())['visibility'];

        // Client: 2 non-branded mentions and 2 citations; Rival: its Arabic-named prompt is dropped, leaving 1 citation.
        $this->assertEquals([['b0', 1.0], ['b1', 0.0]], $v['market']['bm']);
        $this->assertSame([['b0', 0.67], ['b1', 0.33]], array_map(fn ($r) => [$r[0], round($r[1], 2)], $v['market']['bc']));
        $this->assertSame(['Quiet'], $v['market']['missing']);
        $this->assertSame(['b0' => [2], 'b1' => [0]], $v['market']['cbm']);
        // Heat rows carry a null for brands without a prompt export.
        $this->assertEquals([1.0, 0.0, null], $v['heatM'][0][1]);
    }

    public function test_traffic_groups_channels_and_reads_clarity_only_for_its_capture_month(): void
    {
        $t = AiVisibilityPartOne::build($this->input())['traffic'];

        $this->assertEqualsWithDelta(0.02, $t['share'], 1e-9);
        $this->assertEqualsWithDelta(2.0, $t['lift'], 1e-9);
        $this->assertSame(150, $t['newUsers']);
        $this->assertSame(120, $t['referrals']);
        $this->assertSame(['Perplexity', 'Claude', 'Copilot', 'DeepSeek'], $t['silent']);
        $this->assertSame(['store.brand.com/en', 30, 0.75], $t['pages'][0]);
        $labels = array_column($t['kev'], 0);
        $this->assertContains('Whole site', $labels);
        $this->assertContains('Everything else', $labels);
        $this->assertSame('Google Ads', $t['kev'][0][0]);

        $nov = AiVisibilityPartOne::build($this->input(['month' => '2026-11']))['traffic'];
        $this->assertFalse($nov['clarity']);
        $this->assertNull($nov['behaviour']);
        $this->assertSame([], $nov['pages']);
    }

    public function test_sentiment_and_domains_come_from_tracker_answers(): void
    {
        $runs = [
            ['prompt' => 'best honey shop', 'engine' => 'chatgpt', 'run_on' => '2026-10-06', 'mentioned' => true, 'cited' => false, 'sentiment' => 'positive', 'sources' => [['domain' => 'noon.com'], ['domain' => 'www.brand.com']]],
            ['prompt' => 'best honey shop', 'engine' => 'gemini', 'run_on' => '2026-10-06', 'mentioned' => true, 'cited' => false, 'sentiment' => 'neutral', 'sources' => [['domain' => 'noon.com'], ['domain' => 'amazon.sa']]],
            ['prompt' => 'is rival.com good', 'engine' => 'gemini', 'run_on' => '2026-10-06', 'mentioned' => false, 'cited' => false, 'sentiment' => null, 'sources' => [['domain' => 'reddit.com']]],
        ];
        $tr = AiVisibilityPartOne::build($this->input(['runs' => $runs]))['tracker'];

        $this->assertSame(['pos' => 1, 'neu' => 1, 'neg' => 0, 'men' => 2, 's' => 0.5], $tr['sentiment']);
        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => AiVisibilityPartOne::build($this->input(['runs' => $runs]))])->render();
        foreach (['>Positive<', '>Neutral<', '>Negative<', 'fl neg', '1 of 2 · 50%'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertSame([['noon.com', 2 / 3], ['amazon.sa', 1 / 3]], $tr['domains']);
        $this->assertNull(AiVisibilityPartOne::build($this->input())['tracker']['sentiment']);
        // A month before the tracker started says when it started and which month to pick.
        $nov = [['prompt' => 'best honey shop', 'engine' => 'chatgpt', 'run_on' => '2026-11-18', 'mentioned' => true, 'cited' => false, 'sentiment' => 'positive', 'sources' => []]];
        $oct = AiVisibilityPartOne::build($this->input(['runs' => $nov, 'month' => '2026-10']));
        // With no month picked, the report opens on the tracker's month while October has none.
        $this->assertSame('2026-11', AiVisibilityPartOne::build($this->input(['runs' => $nov]))['month']);
        $this->assertNull($oct['tracker']['sentiment']);
        $this->assertSame(['18 Nov 2026', 'November 2026'], [$oct['tracker']['firstRun'], $oct['tracker']['firstMonth']]);
        $this->assertStringContainsString('the tracker started on 18 Nov 2026. Choose November 2026 in the month menu', view('livewire.pages.client-dashboard.ai-report.av', ['av' => $oct])->render());
    }

    public function test_report_view_renders_with_and_without_data(): void
    {
        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => AiVisibilityPartOne::build($this->input())])->render();
        foreach (['Overview', 'Market and competitors', 'Topics', 'Competitors', 'AI traffic and behaviour', 'Data coverage and tech stack', 'Definitions and method', 'No prompt export yet for Quiet'] as $s) {
            $this->assertStringContainsString($s, $html);
        }

        // Every box has an eye icon that explains how its numbers are worked out.
        $this->assertSame(22, substr_count($html, 'class="av-eye"'));
        $this->assertStringContainsString('monthly searches (1,500 across 2 topics)', $html);

        $empty = AiVisibilityPartOne::build($this->input(['semrush' => [], 'months' => [], 'tables' => []]));
        $emptyHtml = view('livewire.pages.client-dashboard.ai-report.av', ['av' => $empty])->render();
        $this->assertStringContainsString('No AI answers for', $emptyHtml);
        $this->assertSame(22, substr_count($emptyHtml, 'class="av-eye"'));
    }

    public function test_every_card_shows_the_client_and_the_first_5_competitors_only(): void
    {
        $names = ['Comp1', 'Comp2', 'Comp3', 'Comp4', 'Comp5', 'Comp6', 'Comp7'];
        $comps = array_map(fn ($n) => ['name' => $n, 'domain' => strtolower($n).'.com', 'aliases' => []], $names);
        $runs = [];
        foreach ($names as $i => $n) {
            // Comp1 is named 7 times, Comp7 once; the client once.
            for ($k = 0; $k < 7 - $i; $k++) {
                $runs[] = ['prompt' => "q$i$k", 'engine' => 'chatgpt', 'run_on' => '2026-10-06', 'country' => 'sa', 'topic' => 'Honey', 'mentioned' => $i === 0 && $k === 0, 'cited' => false,
                    'sentiment' => $i === 0 && $k === 0 ? 'positive' : null, 'sources' => ['https://'.strtolower($n).'.com/p'],
                    'brands' => [['name' => 'Al Shifa', 'client' => true, 'rank' => $i === 0 && $k === 0 ? 1 : null, 'cited' => false],
                        ['name' => $n, 'client' => false, 'rank' => 1, 'cited' => true, 'sentiment' => $k % 2 ? 'neutral' : 'positive']]];
            }
        }
        // A question naming Comp7 is still branded, though Comp7 is not shown.
        $runs[] = ['prompt' => 'is comp7 honey good', 'engine' => 'chatgpt', 'run_on' => '2026-10-06', 'country' => 'sa', 'topic' => 'Honey', 'mentioned' => false, 'cited' => false, 'sentiment' => null, 'sources' => [],
            'brands' => [['name' => 'Comp1', 'client' => false, 'rank' => 1, 'cited' => false]]];
        $av = AiVisibilityPartOne::build($this->input(['competitors' => $comps, 'runs' => $runs]));
        $shown = ['Brand', 'Comp1', 'Comp2', 'Comp3', 'Comp4', 'Comp5'];

        $this->assertSame($shown, array_column($av['brands'], 'name'));
        $this->assertSame($shown, array_column($av['tracker']['brandSentiment'], 'name'));
        $this->assertCount(6, $av['visibility']['market']['brands']);
        $this->assertCount(6, $av['visibility']['market']['bm']);
        $this->assertCount(6, $av['visibility']['heatM'][0][1]);
        $this->assertLessThanOrEqual(6, count($av['visibility']['sov']));
        $this->assertSame(['b0', 'b1', 'b2', 'b3', 'b4', 'b5'], array_keys($av['tracker']['pages']));
        $this->assertSame(28, $av['visibility']['nonBrandedPrompts']);

        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => $av])->render();
        $this->assertStringNotContainsString('Comp6', $html);
        $this->assertStringNotContainsString('Other competitors', $html);
    }

    public function test_impressions_are_estimated_from_search_volume_when_search_console_has_none(): void
    {
        $run = fn (string $p, string $cc, string $e, bool $me, ?int $sv) => ['prompt' => $p, 'engine' => $e, 'run_on' => '2026-12-07', 'country' => $cc, 'topic' => 'Cars',
            'mentioned' => $me, 'cited' => false, 'sentiment' => null, 'sources' => [], 'brands' => [], 'sv' => $sv];
        $runs = [
            $run('best ev', 'sa', 'chatgpt', true, 1000), $run('best ev', 'sa', 'gemini', false, 1000),   // named in half: 500
            $run('best ev', 'ae', 'chatgpt', true, 200), $run('best ev', 'ae', 'gemini', true, 200),      // named in all: 200
            $run('ev charging', 'sa', 'chatgpt', false, 0),                                             // no Google searches
            $run('long question nobody types', 'sa', 'chatgpt', true, null),                           // volume not fetched yet
        ];
        $v = AiVisibilityPartOne::build($this->input(['runs' => $runs, 'from' => '2026-12-01', 'to' => '2026-12-31', 'today' => '2026-12-08']))['visibility']['volume'];

        $this->assertSame('estimate', $v['impSource']);
        $this->assertEqualsWithDelta(700 * 31 / 30.44, $v['imp'], 1);
        $this->assertSame(2, $v['est']['questions']);

        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => AiVisibilityPartOne::build($this->input(['runs' => $runs, 'from' => '2026-12-01', 'to' => '2026-12-31', 'today' => '2026-12-08']))])->render();
        $this->assertStringContainsString('Estimated: Google searches × AI naming rate', $html);

        $this->assertStringContainsString('Tracking for Brand started on 7 Dec 2026', $html);   // the period starts before the first run
        $only = AiVisibilityPartOne::build($this->input(['runs' => $runs, 'from' => '2026-12-07', 'to' => '2026-12-08', 'today' => '2026-12-08']));
        $this->assertStringNotContainsString('Tracking for Brand started', view('livewire.pages.client-dashboard.ai-report.av', ['av' => $only])->render());

        $none = AiVisibilityPartOne::build($this->input(['runs' => array_map(fn ($r) => ['sv' => null] + $r, $runs), 'from' => '2026-12-01', 'to' => '2026-12-31', 'today' => '2026-12-08']))['visibility']['volume'];
        $this->assertNull($none['imp']);
    }

    public function test_grouped_brands_get_their_own_section_and_stay_off_the_cards(): void
    {
        $comps = [
            ['name' => 'Nujuma', 'domain' => null, 'aliases' => [], 'group' => null],
            ['name' => 'Shebara', 'domain' => 'shebara.sa', 'aliases' => [], 'group' => 'own'],
            ['name' => 'Soneva Jani', 'domain' => null, 'aliases' => [], 'group' => 'peer'],
            ['name' => 'Maldives', 'domain' => null, 'aliases' => [], 'group' => 'destination'],
        ];
        $run = fn (string $p, string $e, array $named, bool $me = false) => ['prompt' => $p, 'engine' => $e, 'run_on' => '2026-10-06', 'country' => 'sa', 'topic' => 'Resorts',
            'mentioned' => $me, 'cited' => false, 'sentiment' => null, 'sources' => [],
            'brands' => array_merge([['name' => 'Brand', 'client' => true, 'rank' => $me ? 1 : null, 'cited' => false]],
                array_map(fn ($n, $i) => ['name' => $n, 'client' => false, 'rank' => $i + ($me ? 2 : 1), 'cited' => false], $named, array_keys($named)))];
        $runs = [
            $run('best overwater villas', 'chatgpt', ['Shebara', 'Soneva Jani', 'Maldives'], true),
            $run('best overwater villas', 'gemini', ['Soneva Jani', 'Maldives']),
            $run('red sea or maldives for a honeymoon', 'chatgpt', ['Maldives', 'Nujuma']),   // names a destination: still non-branded
            $run('soneva jani review', 'chatgpt', ['Soneva Jani']),                          // branded for Soneva Jani only
        ];
        $av = AiVisibilityPartOne::build($this->input(['competitors' => $comps, 'runs' => $runs]));

        // Own brands sit on the cards one by one, in place of the client's combined row, then main competitors and peers; destinations do not.
        $this->assertSame(['Brand', 'Shebara', 'Nujuma', 'Soneva Jani'], array_column($av['brands'], 'name'));
        $this->assertSame(['var(--m1)', 'var(--o1)', 'var(--p1)'], array_column(array_slice($av['brands'], 1), 'color'));
        $v = $av['visibility'];
        // Keys follow the Competitors tab order (Nujuma b1, Shebara b2, Soneva Jani b3); the combined client b0 is not among them.
        $this->assertSame(['b2', 'b1', 'b3'], $v['market']['brands']);
        $this->assertSame(['b2', 'b1', 'b3'], $v['heatKeys']);
        $this->assertSame(['b2', 'b1', 'b3'], $v['sovLlmBrands']);
        $this->assertEqualsCanonicalizing(['b1', 'b2', 'b3'], array_column($v['sov'], 'key'));
        $this->assertSame(1, $v['volume']['men']);   // the overview still counts the client as a whole
        $this->assertSame(2, $av['visibility']['nonBrandedPrompts']);   // 'best overwater villas' and the Maldives question
        $g = collect($av['groups']['groups'])->keyBy('key');
        $this->assertSame(['own', 'main', 'peer', 'destination'], $g->keys()->all());
        $this->assertSame(['Brand', 'Shebara'], array_column($g['own']['rows'], 'name'));
        $soneva = $g['peer']['rows'][0];
        $this->assertSame([2, 3], [$soneva['men'], $soneva['answers']]);   // its own review question is left out
        $this->assertEquals([0.5, 1], [$soneva['byAi']['chatgpt'], $soneva['byAi']['gemini']]);   // ChatGPT: named in 1 of its 2 eligible answers
        $maldives = $g['destination']['rows'][0];
        $this->assertSame([2, 3], [$maldives['men'], $maldives['answers']]);   // the question naming the Maldives is left out
        $this->assertEqualsWithDelta(3.0, $maldives['rank'], 0.001);   // 4th, then 2nd

        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => $av])->render();
        $this->assertStringContainsString('Brands, peers and destinations', $html);
        $this->assertStringContainsString('Global peers', $html);
        $this->assertStringContainsString('<th class="me">Shebara</th><th>Nujuma</th>', $html);

        $plain = AiVisibilityPartOne::build($this->input(['runs' => $runs]));
        $this->assertSame([], $plain['groups']);
        $this->assertStringNotContainsString('Brands, peers and destinations', view('livewire.pages.client-dashboard.ai-report.av', ['av' => $plain])->render());
    }

    public function test_competitor_sentiment_rates_each_named_brand(): void
    {
        $b = fn ($client, $rival, $cs = null, $rs = null) => array_values(array_filter([
            ['name' => 'Al Shifa', 'client' => true, 'rank' => $client, 'cited' => false] + ($cs ? ['sentiment' => $cs] : []),
            ['name' => 'Rival', 'client' => false, 'rank' => $rival, 'cited' => false] + ($rs ? ['sentiment' => $rs] : []),
            ['name' => 'Quiet', 'client' => false, 'rank' => null, 'cited' => false],
        ]));
        $runs = [
            // The client's tone may only be on the run (answers rated before brand tones existed).
            ['prompt' => 'best honey shop', 'engine' => 'chatgpt', 'run_on' => '2026-10-06', 'mentioned' => true, 'cited' => false, 'sentiment' => 'positive', 'sources' => [], 'brands' => $b(1, 2, null, 'positive')],
            ['prompt' => 'sidr honey', 'engine' => 'gemini', 'run_on' => '2026-10-06', 'mentioned' => true, 'cited' => false, 'sentiment' => 'neutral', 'sources' => [], 'brands' => $b(2, 1, 'neutral', 'negative')],
            ['prompt' => 'raw honey', 'engine' => 'gemini', 'run_on' => '2026-10-07', 'mentioned' => false, 'cited' => false, 'sentiment' => null, 'sources' => [], 'brands' => $b(null, 1, null, 'positive')],
            ['prompt' => 'old', 'engine' => 'gemini', 'run_on' => '2026-09-07', 'mentioned' => false, 'cited' => false, 'sentiment' => null, 'sources' => [], 'brands' => $b(null, 1, null, 'negative')],
        ];
        $av = AiVisibilityPartOne::build($this->input(['runs' => $runs]));

        $this->assertSame([
            ['key' => 'b0', 'name' => 'Brand', 'client' => true, 'mine' => true, 'pos' => 1, 'neu' => 1, 'neg' => 0, 'men' => 2, 's' => 0.5],
            ['key' => 'b1', 'name' => 'Rival', 'client' => false, 'mine' => false, 'pos' => 2, 'neu' => 0, 'neg' => 1, 'men' => 3, 's' => 2 / 3],
        ], $av['tracker']['brandSentiment']);

        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => $av])->render();
        $this->assertStringContainsString('Rival · 3 rated', $html);
        $this->assertMatchesRegularExpression('/>67% positive<.*>0% neutral<.*>33% negative</s', $html);
        $this->assertStringContainsString('Grey = neutral, orange = negative', $html);
        $this->assertStringNotContainsString('No competitor sentiment', $html);
        $this->assertStringContainsString('No competitor sentiment', view('livewire.pages.client-dashboard.ai-report.av', ['av' => AiVisibilityPartOne::build($this->input())])->render());
    }

    private function trackerRun(string $prompt, string $engine, string $cc, string $topic, bool $me, bool $meCited, array $rival, string $day = '2026-10-06'): array
    {
        return ['prompt' => $prompt, 'country' => $cc, 'topic' => $topic, 'engine' => $engine, 'run_on' => $day, 'mentioned' => $me, 'cited' => $meCited,
            'sentiment' => $me ? 'positive' : null, 'sources' => [],
            'brands' => [['name' => 'Brand', 'client' => true, 'rank' => $me ? 1 : null, 'cited' => $meCited], ['name' => 'Rival', 'client' => false] + $rival, ['name' => 'Quiet', 'client' => false, 'rank' => null, 'cited' => false]]];
    }

    public function test_top_pages_cited_are_worked_out_for_each_brand_from_tracker_links(): void
    {
        $src = fn (string $url) => ['url' => $url, 'domain' => parse_url($url, PHP_URL_HOST), 'title' => ''];
        $run = fn (array $sources, string $day = '2026-11-23') => ['sources' => $sources] + $this->trackerRun('best honey shop', 'chatgpt', 'sa', 'Honey shops', true, true, ['rank' => 1, 'cited' => true], $day);
        $runs = [
            // The same article under two slugs and a tracking tag counts once per answer.
            $run([$src('https://store.brand.com/ar/blog/عسل-السدر/a-12?utm_source=openai'), $src('https://store.brand.com/ar/blog/-/a-12'), $src('https://www.rival.com/products/sidr/')]),
            $run([$src('https://store.brand.com/ar/blog/عسل-السدر/a-12'), $src('https://store.brand.com/en'), $src('https://rival.com/products/sidr'), $src('https://wikipedia.org/wiki/Honey')]),
            $run([$src('https://rival.com/')]),
            // A Google redirect whose source names the rival's site counts as the rival's site itself.
            $run([['url' => 'https://google.com/goto?url=CAES-abc', 'domain' => 'rival.com', 'title' => 'Rival']]),
            // Outside the period: not counted.
            $run([$src('https://quiet.com/old')], '2026-10-06'),
        ];
        $av = AiVisibilityPartOne::build($this->input(['runs' => $runs, 'from' => '2026-11-01', 'to' => '2026-11-30']));
        $p = $av['tracker']['pages'];

        $this->assertSame(3, $p['b0']['total']);
        $this->assertEquals([['store.brand.com/ar/blog/عسل-السدر/a-12', 2, 2 / 3], ['store.brand.com/en', 1, 1 / 3]], $p['b0']['pages']);
        $this->assertEquals([['rival.com/products/sidr', 2, 2 / 4], ['rival.com', 2, 2 / 4]], $p['b1']['pages']);
        $this->assertSame(['total' => 0, 'pages' => []], $p['b2']);

        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => $av])->render();
        $this->assertStringContainsString('>Top 5 pages cited for <span x-text="n[b]">Brand</span></p>', $html);
        $this->assertStringContainsString('<option value="b1">Rival</option>', $html);
        $this->assertStringContainsString('rival.com/products/sidr', $html);
        $this->assertStringContainsString('No tracker answer linked to Quiet\'s site', html_entity_decode($html, ENT_QUOTES));
        $this->assertStringContainsString('Cited pages come from the links in tracker answers, for every brand.', $html);

        // No tracker links at all: the client falls back to Clarity (Copilot).
        $old = view('livewire.pages.client-dashboard.ai-report.av', ['av' => AiVisibilityPartOne::build($this->input())])->render();
        $this->assertStringContainsString('store.brand.com/en', $old);
        $this->assertStringContainsString('From Clarity (Copilot only)', $old);
    }

    public function test_tracker_answers_replace_semrush_and_leave_the_simulated_model_out(): void
    {
        $runs = [
            $this->trackerRun('best honey shop', 'chatgpt', 'sa', 'Honey shops', true, true, ['rank' => 2, 'cited' => false]),
            $this->trackerRun('best honey shop', 'gemini', 'sa', 'Honey shops', false, false, ['rank' => 1, 'cited' => true]),
            $this->trackerRun('sidr honey price', 'google_ai_overview', 'ae', 'Sidr honey', true, false, ['rank' => null, 'cited' => false]),
            // Branded: counts in the overview, not in the market.
            $this->trackerRun('هل عسل الشفاء أصلي', 'chatgpt', 'sa', 'Brand', true, false, ['rank' => null, 'cited' => false]),
            // Simulated open model: never counted.
            $this->trackerRun('best honey shop', 'ollama', 'sa', 'Honey shops', true, true, ['rank' => null, 'cited' => false]),
            // Another month: not counted in October.
            $this->trackerRun('best honey shop', 'chatgpt', 'sa', 'Honey shops', true, true, ['rank' => null, 'cited' => false], '2026-11-23'),
        ];
        $v = AiVisibilityPartOne::build($this->input(['runs' => $runs]))['visibility'];

        $this->assertSame('tracker', $v['source']);
        $this->assertSame(4, $v['answers']);
        $this->assertSame(3, $v['volume']['men']);
        $this->assertSame(1, $v['volume']['cit']);
        // Share of voice over every answer: Brand 3 + 1, Rival 2 + 1.
        $this->assertEquals([['b0', 4 / 7], ['b1', 3 / 7]], array_map(fn ($r) => [$r['key'], $r['sov']], $v['sov']));
        // Market: the branded question is dropped, every brand is counted, nobody is "missing".
        $this->assertSame([], $v['market']['missing']);
        $this->assertEquals([['b0', 0.5], ['b1', 0.5], ['b2', 0.0]], $v['market']['bm']);
        $this->assertEquals(['sa', 'Saudi Arabia', 2, 2 / 3, 1, 1.0], $v['countries'][0]);
        $this->assertEquals(['ChatGPT', 2 / 3, 1.0], $v['llm'][0]);
        $this->assertSame([['Honey shops', 2], ['Sidr honey', 1], ['Brand', 1]], $v['topics']);
        // Honey shops: Brand named once, Rival twice.
        $this->assertSame('Honey shops', $v['heatM'][0][0]);
        $this->assertEquals([1 / 3, 2 / 3, 0], $v['heatM'][0][1]);
        $this->assertNotContains('Open model (Ollama)', array_keys($v['sovLlm']));
        $this->assertSame(['b0', 'b1', 'b2'], $v['sovLlmBrands']);   // client + up to 5 competitors
    }

    public function test_ai_purchases_and_order_value_against_the_site(): void
    {
        $in = $this->input(['month' => '2026-10']);
        $in['tables']['purchases_monthly'] = ['2026-10' => ['AI Assistant' => [4, 1200.0], 'Direct' => [10, 2000.0], 'Paid Search' => [6, 1800.0]]];
        $t = AiVisibilityPartOne::build($in)['traffic'];

        $this->assertSame(4, $t['purchases']);
        $this->assertEqualsWithDelta(300.0, $t['aov'], 1e-9);
        $this->assertSame(20, $t['sitePurchases']);
        $this->assertEqualsWithDelta(250.0, $t['siteAov'], 1e-9);

        // Any date range totals the daily rows; days outside it are ignored.
        $in = $this->input(['from' => '2026-11-01', 'to' => '2026-11-02']);
        $in['tables']['channels_daily'] = ['2026-11-01' => ['AI Assistant' => [5, 1, 100.0]]];
        $in['tables']['purchases_daily'] = ['2026-10-31' => ['AI Assistant' => [9, 900.0]], '2026-11-01' => ['AI Assistant' => [1, 100.0], 'Direct' => [3, 600.0]], '2026-11-02' => ['AI Assistant' => [1, 300.0]]];
        $av = AiVisibilityPartOne::build($in);
        $this->assertSame(2, $av['traffic']['purchases']);
        $this->assertEqualsWithDelta(200.0, $av['traffic']['aov'], 1e-9);
        $this->assertEqualsWithDelta(1000.0 / 5, $av['traffic']['siteAov'], 1e-9);

        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => $av])->render();
        $this->assertStringContainsString('AI purchases', $html);
        $this->assertStringContainsString('SAR 200', $html);
        $this->assertStringContainsString('40.0% of site', $html);
    }

    public function test_channel_table_ranks_value_per_visit_and_benchmarks_the_site(): void
    {
        $in = $this->input(['month' => '2026-10']);
        $in['tables']['purchases_monthly'] = ['2026-10' => ['AI Assistant' => [4, 2000.0], 'Paid Search' => [30, 9000.0], 'Paid Social' => [60, 20000.0], 'Referral' => [1, 100.0]]];
        $av = AiVisibilityPartOne::build($in);
        $rows = $av['traffic']['channelRows'];

        $this->assertSame(['AI assistants', 'Google Ads', 'Paid social and other paid', 'Everything else', 'Whole site'], array_column($rows, 'label'));
        $this->assertSame(['Paid Search'], $rows[1]['members']);
        $this->assertEqualsWithDelta(10.0, $rows[0]['rpv'], 1e-9);
        $this->assertEqualsWithDelta(500.0, $rows[0]['aov'], 1e-9);
        $this->assertSame(10000, $rows[4]['sessions']);
        $this->assertEqualsWithDelta(0.02, $rows[4]['rate'], 1e-9);

        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => $av])->render();
        $this->assertStringContainsString('above the site on both', $html);
        $this->assertStringContainsString('Revenue per visit', $html);
        $this->assertStringNotContainsString('Left: key events', $html);
    }

    public function test_impressions_come_from_search_console_when_it_has_the_month(): void
    {
        $in = $this->input(['month' => '2026-11']);
        $in['months']['2026-11']['ai_impressions'] = 8988;
        $in['tables']['gsc_daily'] = [['2026-10-31', 10, 100, 2000], ['2026-11-01', 10, 100, 2100], ['2026-11-04', null, null, 1978], ['2026-11-05', 5, 50, null]];
        $v = AiVisibilityPartOne::build($in)['visibility'];

        $this->assertSame(8988, $v['volume']['imp']);
        $this->assertSame('gsc', $v['volume']['impSource']);
        $this->assertSame(['imp' => 8988, 'days' => 2, 'from' => '1 Nov', 'to' => '4 Nov', 'partial' => true], $v['volume']['gsc']);
        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => AiVisibilityPartOne::build($in)])->render();
        $this->assertStringContainsString('Google AI, Search Console · 1 Nov to 4 Nov', $html);
    }

    public function test_ga4_ai_visitors_by_country_are_computed_and_the_overview_keeps_the_agreed_country_boxes(): void
    {
        $t = AiVisibilityPartOne::build($this->input())['traffic'];

        $this->assertEquals(['sa', 'Saudi Arabia', 80, 0.8, 4, 1.0], $t['countries'][0]);
        $this->assertEquals(['ae', 'United Arab Emirates', 20, 0.2, 0, 0.0], $t['countries'][1]);
        $this->assertSame(100, $t['countrySessions']);
        $this->assertEquals([['sa', 'Saudi Arabia', 4, 1.0, 900.0]], $t['kevCountries']);   // UAE made none, so it is not listed
        $this->assertSame([['ChatGPT', 190, 8, 2000.0], ['Gemini', 10, 0, 0.0]], $t['assistantValue']);
        $this->assertNull($t['through']);
        $part = $this->input(['month' => '2026-11']);
        $part['tables']['live_sync'] = ['to' => '2026-11-23'];
        $this->assertSame('23 Nov', AiVisibilityPartOne::build($part)['traffic']['through']);
        $this->assertSame(['assistant' => 'ChatGPT', 'country' => 'Saudi Arabia', 'share' => 70 / 90, 'sessions' => 90], $t['assistantTop'][0]);

        // The overview keeps the agreed boxes: mentions and citations by the country the question was asked from.
        $html = view('livewire.pages.client-dashboard.ai-report.av', ['av' => AiVisibilityPartOne::build($this->input())])->render();
        $this->assertStringContainsString('>Mentions by country</p>', $html);
        $this->assertStringContainsString('>Citations by country</p>', $html);
        $this->assertStringNotContainsString('>AI visitors by country</p>', $html);
        $this->assertStringNotContainsString('>AI key events by country</p>', $html);
        $this->assertStringContainsString('SAR 2,000', $html);   // Sessions by assistant still shows what each one brought in
    }

    public function test_any_date_range_totals_daily_ga4_tracker_answers_and_google_ai_impressions(): void
    {
        $in = $this->input([
            'from' => '2026-11-10', 'to' => '2026-11-16',
            'runs' => [
                ['prompt' => 'best honey shop', 'engine' => 'chatgpt', 'run_on' => '2026-11-12', 'mentioned' => true, 'cited' => false, 'sentiment' => 'positive', 'sources' => [], 'brands' => []],
                ['prompt' => 'best honey shop', 'engine' => 'chatgpt', 'run_on' => '2026-11-20', 'mentioned' => true, 'cited' => false, 'sentiment' => 'negative', 'sources' => [], 'brands' => []],
            ],
        ]);
        $in['tables'] += [
            'channels_daily' => [
                '2026-11-09' => ['AI Assistant' => [99, 9, 999.0]],
                '2026-11-10' => ['AI Assistant' => [10, 1, 100.0], 'Paid Search' => [90, 4, 400.0]],
                '2026-11-16' => ['AI Assistant' => [5, 0, 0.0], 'Paid Search' => [45, 1, 50.0]],
            ],
            'ai_source_value_daily' => ['2026-11-10' => ['ChatGPT' => [10, 1, 100.0]], '2026-11-16' => ['ChatGPT' => [4, 0, 0.0], 'Gemini' => [1, 0, 0.0]]],
            'ai_countries_daily' => ['2026-11-10' => ['SA' => [8, 1, 100.0], 'EG' => [2, 0, 0.0]], '2026-11-16' => ['SA' => [5, 0, 0.0]]],
            'ai_country_sources_daily' => ['2026-11-10' => ['ChatGPT' => ['SA' => 8, 'EG' => 2]]],
            'ai_new_users_daily' => ['2026-11-10' => 7, '2026-11-20' => 50],
            'gsc_daily' => [['2026-11-09', 1, 1, 500], ['2026-11-10', 1, 1, 100], ['2026-11-11', 1, 1, 120]],
        ];
        $av = AiVisibilityPartOne::build($in);

        $this->assertSame('10 – 16 Nov 2026', $av['monthLabel']);
        $this->assertSame(['from' => '2026-11-10', 'to' => '2026-11-16', 'days' => 7], $av['range']);
        $t = $av['traffic'];
        $this->assertSame(15, $t['sessions']);                    // 10 + 5, the 9th is outside
        $this->assertEqualsWithDelta(15 / 150, $t['share'], 1e-9);
        $this->assertSame(7, $t['newUsers']);
        $this->assertEquals(['sa', 'Saudi Arabia', 13, 13 / 15, 1, 1.0], $t['countries'][0]);
        $this->assertSame([['ChatGPT', 14, 1, 100.0], ['Gemini', 1, 0, 0.0]], $t['assistantValue']);
        // Only the answer inside the range counts.
        $this->assertEquals(['pos' => 1, 'neu' => 0, 'neg' => 0, 'men' => 1, 's' => 1.0], $av['tracker']['sentiment']);
        // Google AI impressions: 2 of the 7 days are in Search Console.
        $this->assertSame(['imp' => 220, 'days' => 2, 'from' => '10 Nov', 'to' => '11 Nov', 'partial' => true], $av['visibility']['volume']['gsc']);
        $this->assertSame('3 – 9 Oct', AiVisibilityPartOne::rangeLabel('2026-10-03', '2026-10-09', true));
        $this->assertSame('28 Dec 2025 – 3 Jan 2026', AiVisibilityPartOne::rangeLabel('2025-12-28', '2026-01-03'));
    }

    public function test_period_presets_and_last_n_days(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-23');
        \Carbon\Carbon::setTestNow('2026-11-23');
        $c = new \App\Livewire\Pages\ClientDashboard;
        $c->setAiPeriod('7d');
        $this->assertSame(['2026-11-17', '2026-11-23', '7d'], [$c->aiFrom, $c->aiTo, $c->aiPreset]);
        $c->setAiPeriod('90d');
        $this->assertSame('2026-08-24', $c->aiFrom);
        $c->setAiPeriod('last_month');
        $this->assertSame(['2026-10-01', '2026-10-31'], [$c->aiFrom, $c->aiTo]);
        $c->updatedAiDays('45');
        $this->assertSame(['2026-10-10', '2026-11-23', 'days', 45], [$c->aiFrom, $c->aiTo, $c->aiPreset, $c->aiDays]);
        $c->updatedAiDays('9999');
        $this->assertSame(400, $c->aiDays);
        \Illuminate\Support\Carbon::setTestNow();
        \Carbon\Carbon::setTestNow();
    }

    public function test_top_countries_count_every_answer_not_one_per_brand(): void
    {
        $run = fn (string $cc, string $p) => ['prompt' => $p, 'engine' => 'chatgpt', 'run_on' => '2026-10-06', 'country' => $cc, 'topic' => 'T', 'mentioned' => true, 'cited' => false,
            'sentiment' => null, 'sources' => [], 'brands' => [['name' => 'Brand', 'client' => true, 'rank' => 1, 'cited' => false], ['name' => 'Rival', 'client' => false, 'rank' => 2, 'cited' => false]]];
        $runs = [$run('sa', 'a'), $run('sa', 'b'), $run('ae', 'c'), $run('gb', 'd'), $run('us', 'e'), $run('de', 'f')];
        $av = AiVisibilityPartOne::build($this->input(['runs' => $runs]));

        $this->assertSame(['sa', 'ae', 'gb', 'us', 'de'], array_column($av['visibility']['market']['countries'], 0));
        $this->assertSame([2, 1, 1, 1, 1], $av['visibility']['market']['cbm']['b1']);
    }
}
