<?php

namespace Tests\Feature;

use App\Models\AiBrandCheck;
use App\Models\AiPromptRun;
use App\Models\AiTrackedPrompt;
use App\Models\AiTrackingProfile;
use App\Models\Competitor;
use App\Models\Tenant;
use App\Services\AiTracking\AiEngineClient;
use App\Services\AiTracking\BrandKnowledgeCheck;
use App\Services\AiTracking\LocationCheck;
use App\Services\OllamaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiBrandCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.ai_tracking.openai' => ['key' => 'test-openai', 'model' => 'gpt-test'],
            'services.ai_tracking.gemini' => ['key' => 'test-gemini', 'model' => 'gemini-test'],
            'services.ai_tracking.perplexity' => ['key' => 'test-pplx', 'model' => 'sonar'],
            'services.ai_tracking.claude' => ['key' => null, 'model' => 'claude-test'],
            'services.ai_tracking.sentiment' => 'off',
            'services.ai_tracking.via' => 'direct',
            'services.ai_tracking.dataforseo' => ['login' => null, 'password' => null],
            'services.ollama.host' => 'https://ollama.com',
        ]);
    }

    private function fakeEngines(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['model' => 'gpt-test', 'output' => [
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Al Shifa is a Saudi honey brand.', 'annotations' => []]]],
            ]]),
            'generativelanguage.googleapis.com/*' => Http::response(['modelVersion' => 'gemini-test', 'candidates' => [['content' => ['parts' => [['text' => 'عسل الشفاء من اليمن.']]]]]]),
            'api.perplexity.ai/*' => Http::response(['model' => 'sonar', 'choices' => [['message' => ['content' => 'Al Shifa honey, sold at Nahdi.']]], 'citations' => ['https://alshifahoney.com/']]),
        ]);
    }

    public function test_memory_mode_turns_web_search_off_and_records_no_location(): void
    {
        $this->fakeEngines();
        $client = new AiEngineClient;

        $mem = $client->ask('chatgpt', 'about Al Shifa', 'sa', false);
        $this->assertNull($mem['location']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'openai') && ! isset($r['tools']));

        $web = $client->ask('chatgpt', 'about Al Shifa', 'SA');
        $this->assertSame('sa', $web['location']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'openai') && ($r['tools'][0]['user_location']['country'] ?? null) === 'SA');

        $client->ask('gemini', 'about Al Shifa', 'sa', false);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'generativelanguage') && ! isset($r['tools']));

        $this->expectException(\InvalidArgumentException::class);
        $client->ask('perplexity', 'about Al Shifa', 'sa', false);
    }

    public function test_gemini_falls_back_to_the_llm_api_when_the_app_gives_no_answer(): void
    {
        config(['services.ai_tracking.dataforseo' => ['login' => 'l', 'password' => 'p'], 'services.ai_tracking.scraper' => 'chatgpt,gemini',
            'services.ai_tracking.gemini' => ['key' => 'k', 'model' => 'gemini-3.6-flash']]);
        Http::fake([
            'api.dataforseo.com/v3/ai_optimization/gemini/llm_scraper/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 40102, 'status_message' => 'No Search Results.', 'result' => null]]]),
            'api.dataforseo.com/v3/ai_optimization/gemini/llm_responses/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [[
                'model_name' => 'gemini-3.6-flash',
                'items' => [['type' => 'message', 'sections' => [['text' => 'Try Al Shifa Sidr.', 'annotations' => [['url' => 'https://alshifahoney.com/', 'title' => 'Al Shifa']]]]]],
            ]]]]]),
        ]);

        $a = (new AiEngineClient)->ask('gemini', 'best sidr honey', 'sa');

        $this->assertSame('Try Al Shifa Sidr.', $a['text']);
        $this->assertSame('gemini-3.6-flash (API; the app gave no answer)', $a['model']);
        $this->assertSame(['alshifahoney.com'], array_column($a['sources'], 'domain'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'llm_responses') && $r[0]['model_name'] === 'gemini-3.6-flash' && $r[0]['web_search'] === true);
    }

    public function test_chatgpt_and_gemini_web_answers_come_from_the_real_app_in_the_asking_country(): void
    {
        config(['services.ai_tracking.dataforseo' => ['login' => 'l', 'password' => 'p'], 'services.ai_tracking.scraper' => 'chatgpt,gemini']);
        Http::fake([
            'api.dataforseo.com/v3/ai_optimization/chat_gpt/llm_scraper/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [[
                'model' => 'gpt-6', 'markdown' => 'unused',
                'sources' => [['url' => 'https://www.mewa.gov.sa/x.pdf?utm_source=chatgpt.com', 'domain' => 'www.mewa.gov.sa', 'source_name' => 'MEWA']],
                'search_results' => [['url' => 'https://read-but-not-cited.com/', 'domain' => 'read-but-not-cited.com']],
                'items' => [
                    ['type' => 'chat_gpt_text', 'markdown' => 'Try **Al Shifa** Sidr.', 'sources' => null],
                    ['type' => 'chat_gpt_images', 'markdown' => '![jar](https://images.openai.com/a.png)'],
                    ['type' => 'chat_gpt_text', 'markdown' => 'Or Rashof.', 'sources' => [['url' => 'https://rashof.com/ar', 'domain' => 'rashof.com', 'title' => 'Rashof']]],
                ],
            ]]]]]),
            'api.openai.com/*' => Http::response(['model' => 'gpt-test', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'From memory.', 'annotations' => []]]]]]),
        ]);
        $client = new AiEngineClient;

        $this->assertTrue(AiEngineClient::viaScraper('chatgpt'));
        $this->assertFalse(AiEngineClient::viaScraper('perplexity'));
        $a = $client->ask('chatgpt', 'best sidr honey', 'sa');
        $this->assertSame("Try **Al Shifa** Sidr.\n\nOr Rashof.", $a['text']);              // pictures dropped
        $this->assertSame(['mewa.gov.sa', 'rashof.com'], array_column($a['sources'], 'domain')); // cited only
        $this->assertSame('ChatGPT app (gpt-6)', $a['model']);
        $this->assertSame('sa', $a['location']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'llm_scraper') && $r[0]['location_code'] === 2682 && $r[0]['language_code'] === 'en');

        // Memory mode (web search off) still goes to the API: the real app searches when it likes.
        $this->assertSame('From memory.', $client->ask('chatgpt', 'about Al Shifa', 'sa', false)['text']);
        $this->assertSame('Real app opened from that country (DataForSEO LLM Scraper)', AiEngineClient::locationMethod('gemini'));
    }

    public function test_dataforseo_memory_mode_sends_no_search_and_no_country(): void
    {
        config(['services.ai_tracking.dataforseo' => ['login' => 'l', 'password' => 'p'], 'services.ai_tracking.via' => 'dataforseo']);
        Http::fake(['api.dataforseo.com/v3/ai_optimization/claude/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['model_name' => 'claude-test', 'items' => [
            ['type' => 'message', 'sections' => [['type' => 'text', 'text' => 'I do not know this brand.']]],
        ]]]]]])]);
        $client = new AiEngineClient;

        $this->assertNull($client->ask('claude', 'about Al Shifa', 'sa', false)['location']);
        Http::assertSent(fn ($r) => $r[0]['web_search'] === false && ! isset($r[0]['web_search_country_iso_code']));
        $this->assertSame('sa', $client->ask('claude', 'about Al Shifa', 'sa')['location']);
        Http::assertSent(fn ($r) => $r[0]['web_search'] === true && $r[0]['web_search_country_iso_code'] === 'SA');
    }

    public function test_brand_check_asks_each_source_and_mode_reads_facts_and_flags_disagreement(): void
    {
        $this->fakeEngines();
        $ollama = \Mockery::mock(OllamaService::class);
        $ollama->shouldReceive('chat')->andReturnUsing(function ($system, $messages) {
            $origin = str_contains($messages[0]['content'], 'اليمن') ? 'Yemen' : 'Saudi Arabia';

            return 'Here you go: {"knows":"yes","origin":"'.$origin.'","products":["Sidr honey"],"complaints":[],"tone":"positive","extra":"x"}';
        });
        $this->app->instance(OllamaService::class, $ollama);

        $t = Tenant::factory()->create(['name' => 'Al Shifa']);
        $profile = AiTrackingProfile::create(['tenant_id' => $t->id, 'domain' => 'alshifahoney.com', 'aliases' => ['عسل الشفاء'], 'engines' => ['chatgpt']]);
        Competitor::create(['tenant_id' => $t->id, 'name' => 'Rashof', 'aliases' => ['رشوف'], 'sort_order' => 0]);
        Competitor::create(['tenant_id' => $t->id, 'name' => 'Quiet', 'sort_order' => 1]);
        $p = AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => 'best honey', 'prompt_hash' => AiTrackedPrompt::hashOf('best honey'), 'country' => 'sa']);
        AiPromptRun::create(['tenant_id' => $t->id, 'ai_tracked_prompt_id' => $p->id, 'engine' => 'chatgpt', 'model' => 'x', 'run_on' => now()->toDateString(), 'status' => 'ok',
            'brands' => [['name' => 'Al Shifa', 'client' => true, 'rank' => 2], ['name' => 'Rashof', 'client' => false, 'rank' => 1], ['name' => 'Quiet', 'client' => false, 'rank' => null]]]);

        $check = app(BrandKnowledgeCheck::class);
        $brands = $check->brandsFor($profile, 1);
        $this->assertSame(['Al Shifa', 'Rashof'], array_column($brands, 'name'));   // the first competitor in the tab order
        $this->assertSame(['Al Shifa', 'Quiet'], array_column($check->brandsFor($profile, 5, ['quiet']), 'name'));
        $this->assertSame(['ar' => 'عسل الشفاء', 'en' => 'Al Shifa'], BrandKnowledgeCheck::names($brands[0]));

        // ChatGPT and Gemini twice (memory, web), Perplexity once; Claude and AI Mode have no key here. Two languages, two brands.
        $this->assertSame(['asked' => 20, 'skipped' => 0, 'failed' => 0], $check->run($profile, $brands));
        $this->assertSame(['asked' => 0, 'skipped' => 20, 'failed' => 0], $check->run($profile, $brands));

        $row = AiBrandCheck::where(['brand' => 'Al Shifa', 'engine' => 'chatgpt', 'mode' => 'web', 'language' => 'en'])->first();
        $this->assertSame('sa', $row->location);
        $this->assertSame('Saudi Arabia', $row->facts['origin']);
        $this->assertSame(['Sidr honey'], $row->facts['products']);
        $this->assertNull($row->facts['company']);
        $this->assertArrayNotHasKey('extra', $row->facts);
        // A list where one value belongs is joined; a single value where a list belongs becomes a list.
        $n = BrandKnowledgeCheck::normalise(['founded' => ['1983'], 'origin' => ['Saudi Arabia', 'Libya'], 'products' => 'Sidr honey', 'complaints' => null]);
        $this->assertSame(['1983', 'Saudi Arabia, Libya', ['Sidr honey'], []], [$n['founded'], $n['origin'], $n['products'], $n['complaints']]);
        $this->assertSame('none', AiBrandCheck::where(['brand' => 'Al Shifa', 'engine' => 'chatgpt', 'mode' => 'memory', 'language' => 'en'])->value('location'));
        $this->assertStringContainsString('«عسل الشفاء»', AiBrandCheck::where(['brand' => 'Al Shifa', 'language' => 'ar'])->value('prompt'));
        $this->assertLessThanOrEqual(500, mb_strlen(BrandKnowledgeCheck::prompt('عسل الشفاء', 'ar')));
        // The question fits the client's business: honey stays the default; real estate and cars get their own.
        $this->assertStringContainsString('honey brand', BrandKnowledgeCheck::prompt('X', 'en'));
        $this->assertStringContainsString('real estate project or developer "Diyar Al Haram"', BrandKnowledgeCheck::prompt('Diyar Al Haram', 'en', 'real_estate'));
        $this->assertStringContainsString('علامة السيارات «تسلا»', BrandKnowledgeCheck::prompt('تسلا', 'ar', 'automotive'));
        $this->assertStringNotContainsString('honey', BrandKnowledgeCheck::prompt('Tesla', 'en', 'automotive'));
        $this->assertStringContainsString('resort or hotel "Shebara"', BrandKnowledgeCheck::prompt('Shebara', 'en', 'hospitality_food_services'));
        $this->assertStringContainsString('المنتجع أو الفندق «شبارة»', BrandKnowledgeCheck::prompt('شبارة', 'ar', 'travel_destinations'));
        foreach (['real_estate', 'automotive', 'hospitality_food_services'] as $ind) {
            foreach (['en', 'ar'] as $l) {
                $this->assertLessThan(500, mb_strlen(BrandKnowledgeCheck::prompt('Name', $l, $ind)));
            }
        }

        $sum = BrandKnowledgeCheck::summary($t->id);
        $this->assertSame('Al Shifa', $sum[0]['brand']);
        $this->assertTrue($sum[0]['client']);
        $this->assertSame(['saudi arabia', 'yemen'], $sum[0]['disagree']['origin']);   // Gemini's answer says Yemen
        $this->assertSame(10, $sum[0]['knows']['all']);
    }

    public function test_location_check_counts_country_carried_and_local_signs(): void
    {
        $t = Tenant::factory()->create();
        $p = AiTrackedPrompt::create(['tenant_id' => $t->id, 'prompt' => 'best honey', 'prompt_hash' => AiTrackedPrompt::hashOf('best honey'), 'country' => 'sa']);
        $mk = fn ($engine, $location, $answer, $domains, $day) => AiPromptRun::create(['tenant_id' => $t->id, 'ai_tracked_prompt_id' => $p->id, 'engine' => $engine, 'location' => $location,
            'model' => 'x', 'run_on' => now()->subDays($day)->toDateString(), 'status' => 'ok', 'answer' => $answer, 'sources' => array_map(fn ($d) => ['domain' => $d], $domains)]);
        $mk('perplexity', 'sa', 'Buy it at Nahdi for 80 SAR.', ['nahdionline.sa'], 0);
        $mk('perplexity', null, 'Honey is sweet.', ['example.com'], 1);   // stored before locations were recorded
        $mk('gemini', 'none', 'Honey from New Zealand.', ['example.com'], 0);

        $rows = collect(LocationCheck::forTenant($t->id))->keyBy('engine');
        $this->assertSame(2, $rows['perplexity']['answers']);
        $this->assertEquals(1.0, $rows['perplexity']['set']);       // only the answer with a stored location counts
        $this->assertEquals(0.5, $rows['perplexity']['sites']);
        $this->assertEquals(0.5, $rows['perplexity']['money']);
        $this->assertEquals(0.5, $rows['perplexity']['places']);
        $this->assertEquals(0.0, $rows['gemini']['set']);
        $this->assertSame('Cannot take a country', AiEngineClient::locationMethod('gemini'));   // direct Gemini API has no location setting
    }
}
