<?php

namespace Tests\Feature;

use App\Models\AiPromptRun;
use App\Models\AiTrackedPrompt;
use App\Models\AiTrackingProfile;
use App\Models\Competitor;
use App\Models\SemrushReport;
use App\Models\Tenant;
use App\Services\AiTracking\AiEngineClient;
use App\Services\AiTracking\AnswerAnalyzer;
use App\Services\AiTracking\PromptTracker;
use App\Services\AiTracking\TrackerReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiPromptTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        config([
            'services.ai_tracking.openai' => ['key' => 'test-openai', 'model' => 'gpt-test'],
            'services.ai_tracking.gemini' => ['key' => 'test-gemini', 'model' => 'gemini-test'],
            'services.ai_tracking.perplexity' => ['key' => 'test-pplx', 'model' => 'sonar'],
            'services.ai_tracking.ollama' => ['key' => 'test-ollama', 'host' => 'https://ollama.com', 'model' => 'gpt-oss:120b'],
            'services.ai_tracking.sentiment' => 'off',
            'services.ai_tracking.via' => 'direct',
            'services.ai_tracking.scraper' => '',   // the real-app scraper has its own test
            'services.ai_tracking.dataforseo' => ['login' => null, 'password' => null],
        ]);
    }

    private function fakeEngines(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['model' => 'gpt-test', 'output' => [
                ['type' => 'web_search_call', 'status' => 'completed'],
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Top picks: Rashof sidr honey, then Al Shifa honey.', 'annotations' => [
                    ['type' => 'url_citation', 'url' => 'https://www.alshifahoney.com/en/sidr', 'title' => 'Sidr'],
                    ['type' => 'url_citation', 'url' => 'https://rashof.com/ar', 'title' => 'Rashof'],
                ]]]],
            ]]),
            'generativelanguage.googleapis.com/*' => Http::response(['modelVersion' => 'gemini-test', 'candidates' => [[
                'content' => ['parts' => [['text' => 'جرّب عسل الشفاء أو منتجات أخرى.']]],
                'groundingMetadata' => ['groundingChunks' => [['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc', 'title' => 'noon.com']]]],
            ]]]),
            'api.perplexity.ai/*' => Http::response(['model' => 'sonar', 'choices' => [['message' => ['content' => 'Rashof is popular in Riyadh.']]],
                'search_results' => [['title' => 'Rashof', 'url' => 'https://rashof.com/']], 'citations' => ['https://rashof.com/', 'https://amazon.sa/x']]),
        ]);
    }

    private function brands(): array
    {
        return [
            ['name' => 'Al Shifa', 'domain' => 'alshifahoney.com', 'aliases' => ['عسل الشفاء'], 'client' => true],
            ['name' => 'Rashof', 'domain' => 'rashof.com', 'aliases' => [], 'client' => false],
            ['name' => 'Asalbarri', 'domain' => 'asalbarri.sa', 'aliases' => [], 'client' => false],
        ];
    }

    public function test_analyzer_finds_rank_citations_aliases_and_whole_words(): void
    {
        $a = new AnswerAnalyzer;
        $r = $a->analyze('Rashof first, then AlShifa.', [['domain' => 'shop.alshifahoney.com']], $this->brands());
        $this->assertSame([true, 2, true], [$r['mentioned'], $r['rank'], $r['cited']]);
        $this->assertSame(1, collect($r['brands'])->firstWhere('name', 'Rashof')['rank']);

        $ar = $a->analyze('أنصح بـ عسل الشفاء', [], $this->brands());
        $this->assertSame([true, 1, false], [$ar['mentioned'], $ar['rank'], $ar['cited']]);

        $none = $a->analyze('Rashoffer and Al Shifabad are unrelated.', [['domain' => 'notalshifahoney.com']], $this->brands());
        $this->assertSame([false, null, false], [$none['mentioned'], $none['rank'], $none['cited']]);
        $this->assertNull(collect($none['brands'])->firstWhere('name', 'Rashof')['rank']);
    }

    public function test_arabic_names_take_a_prefix_but_never_match_inside_a_longer_word(): void
    {
        $a = new AnswerAnalyzer;
        $alula = [['name' => 'AlUla', 'domain' => null, 'aliases' => ['العلا'], 'client' => true]];
        $this->assertTrue($a->analyze('أفضل فنادق العلا الفاخرة', [], $alula)['mentioned']);
        $this->assertTrue($a->analyze('ننصح بالإقامة وبالعلا أيضا', [], $alula)['mentioned']);
        $this->assertFalse($a->analyze('مراكز العلاج والعلامات التجارية', [], $alula)['mentioned']);
        $this->assertFalse($a->analyze('نادي أدبي', [], [['name' => 'Dubai', 'domain' => null, 'aliases' => ['دبي'], 'client' => true]])['mentioned']);
    }

    public function test_search_volumes_are_fetched_per_asking_country(): void
    {
        \Illuminate\Support\Sleep::fake();
        config(['services.ai_tracking.dataforseo' => ['login' => 'l', 'password' => 'p']]);
        Http::fake(['api.dataforseo.com/*' => fn ($req) => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [
            ['keyword' => 'best sidr honey', 'search_volume' => $req[0]['location_code'] === 2682 ? 880 : 90],
        ]]]])]);
        $t = Tenant::factory()->create();
        AiTrackingProfile::create(['tenant_id' => $t->id, 'domain' => 'x.com', 'aliases' => [], 'engines' => ['chatgpt']]);
        foreach (['sa', 'ae'] as $cc) {
            AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => 'Best sidr honey?', 'prompt_hash' => AiTrackedPrompt::hashOf('Best sidr honey?'), 'country' => $cc, 'active' => true]);
        }
        AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => str_repeat('very long question ', 6), 'prompt_hash' => 'long', 'country' => 'sa', 'active' => true]);

        $this->artisan('ai:search-volumes', ['--tenant' => [$t->id]])->assertSuccessful();

        $this->assertSame([880, 90], AiTrackedPrompt::where('prompt_hash', AiTrackedPrompt::hashOf('Best sidr honey?'))->orderBy('country', 'desc')->pluck('search_volume')->all());
        $this->assertNull(AiTrackedPrompt::where('prompt_hash', 'long')->value('search_volume'));   // over 10 words: Google Ads can't take it
        Http::assertSent(fn ($req) => $req[0]['keywords'] === ['best sidr honey']);
    }

    public function test_each_engine_response_is_parsed_into_text_and_sources(): void
    {
        $this->fakeEngines();
        $c = new AiEngineClient;

        $gpt = $c->ask('chatgpt', 'best honey', 'sa');
        $this->assertStringContainsString('Al Shifa', $gpt['text']);
        $this->assertSame(['alshifahoney.com', 'rashof.com'], array_column($gpt['sources'], 'domain'));

        $gem = $c->ask('gemini', 'best honey');
        $this->assertSame('noon.com', $gem['sources'][0]['domain']);

        $px = $c->ask('perplexity', 'best honey', 'sa');
        $this->assertSame(['rashof.com', 'amazon.sa'], array_column($px['sources'], 'domain'));

        Http::assertSent(fn ($req) => str_contains($req->url(), 'openai') && $req['tools'][0]['type'] === 'web_search' && $req['tools'][0]['user_location']['country'] === 'SA' && $req['tool_choice'] === 'required');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'generativelanguage') && $req->hasHeader('x-goog-api-key', 'test-gemini') && ! str_contains($req->url(), 'key='));
    }

    public function test_gemini_asks_the_fallback_model_when_the_newest_one_is_busy(): void
    {
        \Illuminate\Support\Sleep::fake();
        config(['services.ai_tracking.gemini.fallback' => 'gemini-spare']);
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-test:*' => Http::response(['error' => ['code' => 503, 'message' => 'high demand']], 503),
            'generativelanguage.googleapis.com/v1beta/models/gemini-spare:*' => Http::response(['modelVersion' => 'gemini-spare', 'candidates' => [[
                'content' => ['parts' => [['text' => 'Try Al Shifa honey.']]],
                'groundingMetadata' => ['groundingChunks' => [['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/x', 'title' => 'noon.com']]]],
            ]]]),
        ]);

        $gem = (new AiEngineClient)->ask('gemini', 'best honey');

        $this->assertSame(['gemini-spare', 'noon.com'], [$gem['model'], $gem['sources'][0]['domain']]);
    }

    public function test_monthly_run_stores_results_skips_repeats_and_records_errors(): void
    {
        $this->fakeEngines();
        $t = Tenant::factory()->create(['name' => 'Al Shifa']);
        Competitor::create(['tenant_id' => $t->id, 'name' => 'Rashof', 'website' => 'https://rashof.com/ar']);
        $profile = AiTrackingProfile::create(['tenant_id' => $t->id, 'domain' => 'alshifahoney.com', 'aliases' => ['عسل الشفاء'], 'engines' => ['chatgpt', 'gemini', 'perplexity']]);
        AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => 'best sidr honey', 'prompt_hash' => AiTrackedPrompt::hashOf('best sidr honey'), 'country' => 'sa']);

        $stats = app(PromptTracker::class)->run($profile);
        $this->assertSame(['asked' => 3, 'skipped' => 0, 'failed' => 0], $stats);
        $runs = AiPromptRun::all()->keyBy('engine');
        $this->assertSame([true, 2, true], [$runs['chatgpt']->brand_mentioned, $runs['chatgpt']->brand_rank, $runs['chatgpt']->brand_cited]);
        $this->assertSame([true, 1, false], [$runs['gemini']->brand_mentioned, $runs['gemini']->brand_rank, $runs['gemini']->brand_cited]);
        $this->assertSame([false, null], [$runs['perplexity']->brand_mentioned, $runs['perplexity']->brand_rank]);

        $this->assertSame(['asked' => 0, 'skipped' => 3, 'failed' => 0], app(PromptTracker::class)->run($profile));
        // One answer per source each month: an answer from the 1st still counts, last month's does not.
        AiPromptRun::where('engine', 'chatgpt')->update(['run_on' => now()->startOfMonth()->toDateString()]);
        $this->assertSame(['asked' => 0, 'skipped' => 3, 'failed' => 0], app(PromptTracker::class)->run($profile));
        AiPromptRun::where('engine', 'chatgpt')->update(['run_on' => now()->startOfMonth()->subDay()->toDateString()]);
        $this->assertSame(['asked' => 1, 'skipped' => 2, 'failed' => 0], app(PromptTracker::class)->run($profile));

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['api.perplexity.ai/*' => Http::response(['error' => 'bad key'], 401)]);
        $this->assertSame(['asked' => 0, 'skipped' => 0, 'failed' => 1], app(PromptTracker::class)->run($profile, ['perplexity'], true));
        $this->assertSame('error', AiPromptRun::where('engine', 'perplexity')->value('status'));

        // Engines without a key are skipped.
        config(['services.ai_tracking.gemini.key' => null]);
        $this->assertSame(['chatgpt', 'perplexity'], app(PromptTracker::class)->enginesFor($profile));
    }

    public function test_seed_copies_one_semrush_prompt_per_topic_first(): void
    {
        $t = Tenant::factory()->create();
        SemrushReport::create(['tenant_id' => $t->id, 'domain' => 'client.com', 'is_client' => true, 'report_month' => '2026-11', 'captured_at' => '2026-11-10', 'topics' => [], 'source_files' => [], 'prompts' => [
            ['prompt' => 'A1', 'topic_name' => 'A', 'topic_volume' => 100, 'country' => 'sa'],
            ['prompt' => 'A2', 'topic_name' => 'A', 'topic_volume' => 100, 'country' => 'sa'],
            ['prompt' => 'B1', 'topic_name' => 'B', 'topic_volume' => 50, 'country' => 'ae'],
            ['prompt' => 'a1 ', 'topic_name' => 'A', 'topic_volume' => 100, 'country' => 'sa'],
        ]]);
        $this->assertSame(2, app(PromptTracker::class)->seedFromSemrush($t->id, 2));
        $this->assertSame(['A1', 'B1'], AiTrackedPrompt::orderBy('id')->pluck('prompt')->all());
        $this->assertSame('client.com', AiTrackingProfile::where('tenant_id', $t->id)->value('domain'));
        $this->assertSame(1, app(PromptTracker::class)->seedFromSemrush($t->id, 3));
    }

    public function test_top_questions_are_copied_to_more_countries_without_home_country_ones(): void
    {
        $t = Tenant::factory()->create();
        $add = fn ($q, $v, $cc = 'sa', $active = true) => AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => $q, 'prompt_hash' => AiTrackedPrompt::hashOf($q),
            'topic' => 'T', 'volume' => $v, 'country' => $cc, 'source' => 'discovery-2026-11', 'active' => $active]);
        $add('رويال جيلي', 3600);
        $add('افضل عسل في السعودية', 3000);   // names the home country: not copied
        $add('عسل مانوكا صيدلية الدواء', 2000); // a Saudi pharmacy chain: not copied
        $add('عسل السمر', 1600);
        $add('paused question', 5000, 'sa', false);
        $add('عسل ابيض', 100);

        $added = app(PromptTracker::class)->copyToCountries($t->id, ['eg', 'AE', 'sa'], 2);

        $this->assertSame(['eg' => 2, 'ae' => 2], $added);
        $this->assertSame(['رويال جيلي', 'عسل السمر'], AiTrackedPrompt::where('country', 'eg')->orderByDesc('volume')->pluck('prompt')->all());
        $copy = AiTrackedPrompt::where('country', 'ae')->where('volume', 3600)->first();
        $this->assertSame(['T', true, 'countries-'.now()->format('Y-m')], [$copy->topic, $copy->active, $copy->source]);
        // Running it again adds nothing; the home-country rows are untouched.
        $this->assertSame(['eg' => 0, 'ae' => 0], app(PromptTracker::class)->copyToCountries($t->id, ['eg', 'ae'], 2));
        $this->assertSame(6, AiTrackedPrompt::where('country', 'sa')->count());
        $this->artisan('ai:add-countries', ['tenant' => $t->id, 'countries' => ['qa'], '--top' => 1])->expectsOutputToContain('QA: 1 questions added.')->assertSuccessful();
    }

    public function test_report_builds_weekly_kpis_share_of_voice_sources_and_gaps(): void
    {
        $b = fn ($client, $rival) => [['name' => 'Brand', 'client' => true, 'rank' => $client, 'cited' => false], ['name' => 'Rival', 'client' => false, 'rank' => $rival, 'cited' => false]];
        $runs = [
            // previous week: 1 of 2 answers name the brand
            ['prompt' => 1, 'engine' => 'chatgpt', 'run_on' => '2026-11-03', 'mentioned' => true, 'rank' => 2, 'cited' => false, 'brands' => $b(2, 1), 'sources' => [], 'sentiment' => null],
            ['prompt' => 2, 'engine' => 'chatgpt', 'run_on' => '2026-11-03', 'mentioned' => false, 'rank' => null, 'cited' => false, 'brands' => $b(null, 1), 'sources' => [], 'sentiment' => null],
            // this week: 3 of 4 name the brand, 1 cites it
            ['prompt' => 1, 'engine' => 'chatgpt', 'run_on' => '2026-11-10', 'mentioned' => true, 'rank' => 1, 'cited' => true, 'brands' => $b(1, 2), 'sources' => [['domain' => 'brand.com'], ['domain' => 'noon.com']], 'sentiment' => 'positive'],
            ['prompt' => 1, 'engine' => 'gemini', 'run_on' => '2026-11-10', 'mentioned' => true, 'rank' => 1, 'cited' => false, 'brands' => $b(1, null), 'sources' => [['domain' => 'noon.com']], 'sentiment' => 'neutral'],
            ['prompt' => 2, 'engine' => 'chatgpt', 'run_on' => '2026-11-10', 'mentioned' => true, 'rank' => 2, 'cited' => false, 'brands' => $b(2, 1), 'sources' => [], 'sentiment' => null],
            ['prompt' => 3, 'engine' => 'gemini', 'run_on' => '2026-11-11', 'mentioned' => false, 'rank' => null, 'cited' => false, 'brands' => $b(null, 1), 'sources' => [], 'sentiment' => null],
        ];
        $prompts = [1 => ['prompt' => 'p1', 'volume' => 10], 2 => ['prompt' => 'p2', 'volume' => 20], 3 => ['prompt' => 'p3', 'volume' => 30]];
        $r = TrackerReport::build($runs, $prompts, 'brand.com');

        $this->assertTrue($r['available']);
        $this->assertSame('2026-11-09', $r['week']);
        $this->assertEqualsWithDelta(75.0, $r['kpis']['visibility'], 0.01);
        $this->assertEqualsWithDelta(25.0, $r['kpis']['citation'], 0.01);
        $this->assertEqualsWithDelta(4 / 3, $r['kpis']['rank'], 0.01);
        $this->assertEqualsWithDelta(50.0, $r['kpis']['sov'], 0.01);
        $this->assertEqualsWithDelta(25.0, $r['deltas']['visibility'], 0.01);
        $this->assertSame([['Brand', 3], ['Rival', 3]], $r['sovPie']);
        $this->assertSame(['noon.com', 2, false], [$r['sources'][0]['l'], $r['sources'][0]['v'], $r['sources'][0]['own']]);
        $this->assertTrue($r['sources'][1]['own']);
        $this->assertSame([3], array_column($r['gaps'], 'id'));
        $this->assertSame(['positive' => 1, 'neutral' => 1, 'negative' => 0], $r['sentiment']);
        $this->assertSame(['ChatGPT', 'Gemini'], array_values($r['engineLabels']));
        $this->assertFalse(TrackerReport::build([], [], null)['available']);
    }

    public function test_ollama_searches_first_and_keeps_only_the_results_it_cites(): void
    {
        Http::fake([
            'ollama.com/api/web_search' => Http::response(['results' => [
                ['title' => 'Rashof', 'url' => 'https://rashof.com/sidr', 'content' => 'Rashof sells sidr honey.'],
                ['title' => 'Al Shifa', 'url' => 'https://www.alshifahoney.com/en', 'content' => 'Al Shifa honey since 1984.'],
                ['title' => 'Noon', 'url' => 'https://noon.com/honey', 'content' => 'Honey on noon.'],
            ]]),
            'ollama.com/api/chat' => Http::response(['model' => 'gpt-oss:120b', 'message' => ['role' => 'assistant', 'content' => 'Try Al Shifa [2], or Rashof [1]. [9]']]),
        ]);

        $r = (new AiEngineClient)->ask('ollama', 'best sidr honey', 'sa');
        $this->assertSame('Try Al Shifa [2], or Rashof [1]. [9]', $r['text']);
        $this->assertSame(['alshifahoney.com', 'rashof.com'], array_column($r['sources'], 'domain'));
        $this->assertSame('gpt-oss:120b', $r['model']);
        $this->assertTrue(AiEngineClient::simulated('ollama'));
        $this->assertFalse(AiEngineClient::simulated('chatgpt'));

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/api/web_search') && $req['query'] === 'best sidr honey' && $req->hasHeader('Authorization', 'Bearer test-ollama'));
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/api/chat') && $req['stream'] === false
            && str_contains($req['messages'][0]['content'], '[2] Al Shifa https://www.alshifahoney.com/en')
            && str_contains($req['messages'][0]['content'], 'The customer is in SA.')
            && $req['messages'][1]['content'] === 'best sidr honey');
    }

    public function test_simulated_engine_is_kept_out_of_headline_numbers(): void
    {
        $b = fn ($client, $rival) => [['name' => 'Brand', 'client' => true, 'rank' => $client, 'cited' => false], ['name' => 'Rival', 'client' => false, 'rank' => $rival, 'cited' => false]];
        $run = fn ($p, $e, $m) => ['prompt' => $p, 'engine' => $e, 'run_on' => '2026-11-10', 'mentioned' => $m, 'rank' => $m ? 1 : null, 'cited' => false,
            'brands' => $b($m ? 1 : null, 2), 'sources' => $m ? [['domain' => 'sim.com']] : [], 'sentiment' => null];
        $prompts = [1 => ['prompt' => 'p1', 'volume' => 10], 2 => ['prompt' => 'p2', 'volume' => 20]];

        // ChatGPT names the brand in neither answer; the open model names it in both.
        $r = TrackerReport::build([$run(1, 'chatgpt', false), $run(2, 'chatgpt', false), $run(1, 'ollama', true), $run(2, 'ollama', true)], $prompts, 'brand.com');
        $this->assertSame('measured', $r['basis']);
        $this->assertEqualsWithDelta(0.0, $r['kpis']['visibility'], 0.01);
        $this->assertSame(2, $r['answers']);
        $this->assertSame([], $r['sources']);
        $this->assertSame([2, 1], array_column($r['gaps'], 'id'));
        $this->assertSame(['Open model (Ollama)'], $r['simulatedLabels']);
        $this->assertSame([['ChatGPT', false], ['Open model (Ollama)', true]], array_map(fn ($e) => [$e['engine'], $e['simulated']], $r['engines']));
        $this->assertEqualsWithDelta(100.0, $r['engines'][1]['visibility'], 0.01);
        $this->assertSame(['chatgpt', 'ollama'], $r['engineKeys']);

        // With only the open model, the headline uses it and says so.
        $sim = TrackerReport::build([$run(1, 'ollama', true), $run(2, 'ollama', false)], $prompts, 'brand.com');
        $this->assertSame('simulated', $sim['basis']);
        $this->assertEqualsWithDelta(50.0, $sim['kpis']['visibility'], 0.01);
        $this->assertSame([2], array_column($sim['gaps'], 'id'));
    }

    public function test_dataforseo_reads_google_ai_overviews_and_routes_assistants(): void
    {
        Http::preventStrayRequests();
        config(['services.ai_tracking.dataforseo' => ['login' => 'l', 'password' => 'p'], 'services.ai_tracking.via' => 'dataforseo']);
        Http::fake([
            'api.dataforseo.com/v3/serp/google/organic/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => [
                ['type' => 'organic'],
                ['type' => 'ai_overview', 'markdown' => 'Top brands: **Acme Honey** and Beta.[[1]](https://google.com/goto?url=x)', 'items' => [], 'references' => [
                    ['url' => 'https://acme.com/shop', 'domain' => 'acme.com', 'title' => 'Acme'],
                    ['url' => 'https://google.com/goto?url=abc', 'domain' => 'google.com', 'source' => 'TasteAtlas', 'title' => 'Best honeys'],
                ]],
            ]]]]]]),
            'api.dataforseo.com/v3/serp/google/ai_mode/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => [['type' => 'organic']]]]]]]),
            'api.dataforseo.com/v3/ai_optimization/chat_gpt/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['model_name' => 'gpt-test', 'items' => [
                ['type' => 'reasoning', 'sections' => [['type' => 'text', 'text' => 'thinking']]],
                ['type' => 'message', 'sections' => [['type' => 'text', 'text' => 'Try Acme.', 'annotations' => [['title' => 'Acme', 'url' => 'https://acme.com/']]]]],
            ]]]]]]),
            'api.dataforseo.com/v3/ai_optimization/claude/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 40101, 'status_message' => 'Internal SE Server Error.']]]),
        ]);
        $client = new AiEngineClient;

        $aio = $client->ask('google_ai_overview', 'best honey', 'sa');
        $this->assertSame('Top brands: **Acme Honey** and Beta.', $aio['text']);
        $this->assertSame(['acme.com', 'TasteAtlas'], array_column($aio['sources'], 'domain'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'organic') && $r[0]['location_code'] === 2682 && $r[0]['load_async_ai_overview'] === true);

        $this->assertSame('', $client->ask('google_ai_mode', 'best honey', 'sa')['text']);

        $gpt = $client->ask('chatgpt', 'best honey', 'sa');
        $this->assertSame('Try Acme.', $gpt['text']);
        $this->assertSame(['acme.com'], array_column($gpt['sources'], 'domain'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'chat_gpt') && $r[0]['web_search_country_iso_code'] === 'SA' && $r[0]['web_search'] === true);

        try {
            $client->ask('claude', 'best honey', 'sa');
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('40101', $e->getMessage());
        }
        Http::assertSentCount(5); // the Google failure is retried once

        config(['services.ai_tracking.gemini.key' => null]);
        Http::fake(['api.dataforseo.com/v3/ai_optimization/gemini/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => []]]]]])]);
        $client->ask('gemini', 'best honey', 'sa');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'gemini') && ! isset($r[0]['web_search_country_iso_code']));

        Http::fake(['api.dataforseo.com/v3/ai_optimization/perplexity/*' => Http::sequence()
            ->push(['status_code' => 20000, 'tasks' => [['status_code' => 40501, 'status_message' => "Invalid Field: 'web_search_country_iso_code'."]]])
            ->push(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => [['type' => 'message', 'sections' => [['type' => 'text', 'text' => 'Try Acme.']]]]]]]]])]);
        config(['services.ai_tracking.perplexity.key' => null]);
        $this->assertSame('Try Acme.', $client->ask('perplexity', 'best honey', 'il')['text']);
    }

    public function test_dataforseo_engines_need_both_login_and_password(): void
    {
        $this->assertFalse(AiEngineClient::configured('google_ai_overview'));
        $this->assertFalse(AiEngineClient::configured('claude'));
        config(['services.ai_tracking.dataforseo' => ['login' => 'l', 'password' => 'p']]);
        $this->assertTrue(AiEngineClient::configured('google_ai_overview'));
        $this->assertTrue(AiEngineClient::configured('claude'));
        $this->assertFalse(AiEngineClient::viaDataForSeo('chatgpt')); // has its own key and via is direct
        $this->assertFalse(AiEngineClient::viaDataForSeo('ollama'));
        config(['services.ai_tracking.via' => 'gemini, perplexity']);
        $this->assertTrue(AiEngineClient::viaDataForSeo('gemini'));
        $this->assertFalse(AiEngineClient::viaDataForSeo('chatgpt'));
    }

    public function test_rescore_counts_a_new_competitor_in_saved_answers(): void
    {
        $t = Tenant::factory()->create(['name' => 'Al Shifa']);
        $profile = AiTrackingProfile::create(['tenant_id' => $t->id, 'domain' => 'alshifahoney.com', 'engines' => ['chatgpt']]);
        $p = AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => 'best honey', 'prompt_hash' => AiTrackedPrompt::hashOf('best honey'), 'country' => 'sa']);
        $run = AiPromptRun::create(['tenant_id' => $t->id, 'ai_tracked_prompt_id' => $p->id, 'engine' => 'chatgpt', 'model' => 'x', 'run_on' => now()->toDateString(), 'status' => 'ok',
            'answer' => 'Try Langnese, or Al Shifa.', 'sources' => [['url' => 'https://langnese-honig.de/x', 'domain' => 'langnese-honig.de', 'title' => null]],
            'brand_mentioned' => true, 'brand_rank' => 1, 'brand_cited' => false, 'brands' => [], 'sentiment' => 'positive']);

        Competitor::create(['tenant_id' => $t->id, 'name' => 'Langnese', 'website' => 'https://www.langnese-honig.de/']);
        $this->artisan('ai:track-prompts', ['--rescore' => true, '--tenant' => [$t->id]])->assertSuccessful();

        $run->refresh();
        $this->assertSame([true, 2, 'positive'], [$run->brand_mentioned, $run->brand_rank, $run->sentiment]);
        $this->assertSame(['rank' => 1, 'cited' => true], collect($run->brands)->firstWhere('name', 'Langnese') ? array_intersect_key(collect($run->brands)->firstWhere('name', 'Langnese'), ['rank' => 0, 'cited' => 0]) : null);
        $this->assertSame(['answers' => 1, 'changed' => 0], app(PromptTracker::class)->rescore($profile));

        $run->update(['sources' => [['url' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc', 'domain' => 'vertexaisearch.cloud.google.com', 'title' => 'langnese-honig.de']]]);
        app(PromptTracker::class)->rescore($profile);
        $this->assertSame('langnese-honig.de', $run->fresh()->sources[0]['domain']);
    }

    public function test_each_named_brand_gets_a_tone_and_rescore_keeps_or_fills_them(): void
    {
        config(['services.ai_tracking.sentiment' => 'ollama', 'services.ollama.host' => 'https://ollama.com']);
        $ollama = $this->mock(\App\Services\OllamaService::class);
        $ollama->shouldReceive('chat')->once()->andReturn("Al Shifa: positive\n**Langnese**: neutral");
        $tracker = app(PromptTracker::class);
        $brands = [['name' => 'Al Shifa', 'client' => true, 'rank' => 2, 'cited' => false], ['name' => 'Langnese', 'client' => false, 'rank' => 1, 'cited' => false], ['name' => 'Rashof', 'client' => false, 'rank' => null, 'cited' => false]];
        $rated = $tracker->withSentiment('Langnese, then Al Shifa.', $brands);
        $this->assertSame(['positive', 'neutral', false], [$rated[0]['sentiment'], $rated[1]['sentiment'], array_key_exists('sentiment', $rated[2])]);

        // Re-score: the client's earlier tone is kept from the run; a newly counted competitor is rated only with --sentiment.
        $t = Tenant::factory()->create(['name' => 'Al Shifa']);
        $profile = AiTrackingProfile::create(['tenant_id' => $t->id, 'domain' => 'alshifahoney.com', 'engines' => ['chatgpt']]);
        $p = AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => 'best honey', 'prompt_hash' => AiTrackedPrompt::hashOf('best honey'), 'country' => 'sa']);
        $run = AiPromptRun::create(['tenant_id' => $t->id, 'ai_tracked_prompt_id' => $p->id, 'engine' => 'chatgpt', 'model' => 'x', 'run_on' => now()->toDateString(), 'status' => 'ok',
            'answer' => 'Try Comvita, or Al Shifa.', 'sources' => [], 'brand_mentioned' => true, 'brand_rank' => 1, 'brand_cited' => false, 'brands' => [], 'sentiment' => 'positive']);
        Competitor::create(['tenant_id' => $t->id, 'name' => 'Comvita', 'website' => 'https://www.comvita.com/']);

        $tracker->rescore($profile);
        $b = collect($run->fresh()->brands)->keyBy('name');
        $this->assertSame('positive', $b['Al Shifa']['sentiment']);
        $this->assertArrayNotHasKey('sentiment', $b['Comvita']);

        $ollama->shouldReceive('chat')->once()->andReturn('Comvita: negative');
        $tracker->rescore($profile, true);
        $this->assertSame('negative', collect($run->fresh()->brands)->firstWhere('name', 'Comvita')['sentiment']);
        $this->assertSame('positive', $run->fresh()->sentiment);
    }

    public function test_date_filter_is_hidden_while_answers_are_from_one_month(): void
    {
        $t = Tenant::factory()->create();
        $p = AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => 'q', 'prompt_hash' => AiTrackedPrompt::hashOf('q'), 'country' => 'sa']);
        $answer = fn (string $engine, string $on) => AiPromptRun::create(['tenant_id' => $t->id, 'ai_tracked_prompt_id' => $p->id, 'engine' => $engine, 'model' => 'x', 'run_on' => $on, 'status' => 'ok']);
        $since = function () use ($t) {
            $c = new \App\Livewire\Pages\ClientDashboard;
            $c->clientId = $t->id;

            return $c->aiLockedSince();
        };

        $this->assertNull($since());                    // no answers yet: the filter stays (GA4 may have data)
        $answer('chatgpt', '2026-12-08');
        $answer('gemini', '2026-12-09');
        $answer('ollama', '2026-11-30');                 // the simulated model does not count
        $this->assertSame('2026-12-08', $since());
        $snapshot = \App\Models\AiVisibilitySnapshot::create(['tenant_id' => $t->id, 'report_month' => '2026-12', 'snapshot_date' => '2026-12-01', 'report_tables' => ['channels_daily' => ['2026-12-01' => ['Direct' => [5, 0, 0]]]]]);
        $this->assertSame('2026-12-08', $since());       // GA4 in the same month: still hidden
        $snapshot->update(['report_tables' => ['channels_daily' => ['2026-10-18' => ['Direct' => [5, 0, 0]]]]]);
        $this->assertNull($since());                    // GA4 from October: the filter can change the traffic, so it stays
        $snapshot->delete();
        $answer('chatgpt', '2027-01-01');
        $this->assertNull($since());                    // two months: the filter is back
    }

    public function test_a_brand_page_on_a_shared_site_counts_only_its_own_links(): void
    {
        $this->assertNull(AiEngineClient::sitePath('https://shebara.sa/en/'));
        $path = AiEngineClient::sitePath('https://www.marriott.com/en-us/hotels/ejhxr-the-st-regis-red-sea-resort/');
        $this->assertSame('ejhxr-the-st-regis-red-sea-resort', $path);
        $brand = ['name' => 'The St. Regis Red Sea Resort', 'domain' => 'marriott.com', 'path' => $path, 'aliases' => []];
        $link = fn (string $url, ?string $domain = null) => ['url' => $url, 'domain' => $domain ?? AiEngineClient::domainOf($url)];

        $this->assertTrue(AnswerAnalyzer::linksTo($link('https://www.marriott.com/ar/hotels/ejhxr-the-st-regis-red-sea-resort/rooms/'), 'marriott.com', $path));
        $this->assertFalse(AnswerAnalyzer::linksTo($link('https://www.marriott.com/en-us/hotels/dxbam-al-maha-a-luxury-collection-desert-resort-and-spa-dubai/'), 'marriott.com', $path));
        $this->assertFalse(AnswerAnalyzer::linksTo($link('https://www.google.com/goto?url=x', 'marriott.com'), 'marriott.com', $path));   // a redirect cannot be checked
        $this->assertTrue(AnswerAnalyzer::linksTo($link('https://www.google.com/goto?url=x', 'shebara.sa'), 'shebara.sa'));            // a whole site still can

        // "Marriott" in an answer is not the St. Regis.
        $this->assertNotContains('marriott', AnswerAnalyzer::spellings($brand));
        $a = (new AnswerAnalyzer)->analyze('Marriott has many hotels.', [$link('https://www.marriott.com/en-us/hotels/ejhxr-the-st-regis-red-sea-resort/')], [['name' => 'Client', 'domain' => null, 'client' => true], $brand]);
        $this->assertSame([null, true], [$a['brands'][1]['rank'], $a['brands'][1]['cited']]);
    }
}
