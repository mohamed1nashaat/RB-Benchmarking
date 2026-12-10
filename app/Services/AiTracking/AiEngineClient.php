<?php

namespace App\Services\AiTracking;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Asks one AI assistant a question with live web search switched on, the way a
 * shopper would, and returns the answer text plus the sources it linked to.
 */
class AiEngineClient
{
    // 'dataforseo': the assistant's name in DataForSEO's LLM Responses API, used when
    // tracking goes through DataForSEO. 'serp': a Google AI answer read from DataForSEO's SERP API.
    public const ENGINES = [
        'chatgpt' => ['label' => 'ChatGPT', 'config' => 'openai', 'dataforseo' => 'chat_gpt', 'scraper' => 'chat_gpt'],
        'gemini' => ['label' => 'Gemini', 'config' => 'gemini', 'dataforseo' => 'gemini', 'dataforseo_country' => false, 'scraper' => 'gemini'],
        'perplexity' => ['label' => 'Perplexity', 'config' => 'perplexity', 'dataforseo' => 'perplexity'],
        'claude' => ['label' => 'Claude', 'config' => 'claude', 'dataforseo' => 'claude'],
        'google_ai_overview' => ['label' => 'Google AI Overviews', 'config' => 'dataforseo', 'serp' => 'organic'],
        'google_ai_mode' => ['label' => 'Google AI Mode', 'config' => 'dataforseo', 'serp' => 'ai_mode'],
        // Not a consumer assistant: an open model on Ollama answering from Ollama web search.
        'ollama' => ['label' => 'Open model (Ollama)', 'config' => 'ollama', 'simulated' => true],
    ];

    /** True for engines that only imitate an assistant, so they are reported apart from the real ones. */
    public static function simulated(string $engine): bool
    {
        return (bool) (self::ENGINES[$engine]['simulated'] ?? false);
    }

    public static function label(string $engine): string
    {
        return self::ENGINES[$engine]['label'] ?? ucfirst($engine);
    }

    public static function configured(string $engine): bool
    {
        if (! isset(self::ENGINES[$engine])) {
            return false;
        }

        return self::viaScraper($engine) || self::viaDataForSeo($engine) || filled(config('services.ai_tracking.'.self::ENGINES[$engine]['config'].'.key'));
    }

    public static function dataForSeoReady(): bool
    {
        return filled(config('services.ai_tracking.dataforseo.login')) && filled(config('services.ai_tracking.dataforseo.password'));
    }

    /**
     * Google AI answers always come from DataForSEO. An assistant does when it has no key of
     * its own, or when 'via' is "dataforseo" (all of them) or lists it, e.g. "gemini,perplexity".
     */
    public static function viaDataForSeo(string $engine): bool
    {
        $e = self::ENGINES[$engine] ?? [];
        if (! self::dataForSeoReady() || (! isset($e['serp']) && ! isset($e['dataforseo']))) {
            return false;
        }
        $via = array_map('trim', explode(',', strtolower((string) config('services.ai_tracking.via'))));

        return isset($e['serp']) || in_array('dataforseo', $via, true) || in_array($engine, $via, true)
            || blank(config('services.ai_tracking.'.$e['config'].'.key'));
    }

    /** @return string[] engines that have an API key */
    public static function available(): array
    {
        return array_values(array_filter(array_keys(self::ENGINES), fn ($e) => self::configured($e)));
    }

    public static function model(string $engine): string
    {
        if (isset(self::ENGINES[$engine]['serp'])) {
            return str_replace('_', '-', $engine);
        }

        return (string) config('services.ai_tracking.'.self::ENGINES[$engine]['config'].'.model');
    }

    /** Assistants that can answer with web search off, i.e. from what they learned in training alone. */
    public const MEMORY_ENGINES = ['chatgpt', 'gemini', 'claude'];

    /**
     * True when this assistant's web answers come from its real consumer app (chatgpt.com, gemini.google.com),
     * opened from the asking country by DataForSEO's LLM Scraper: what a shopper there actually sees.
     */
    public static function viaScraper(string $engine): bool
    {
        if (! isset(self::ENGINES[$engine]['scraper']) || ! self::dataForSeoReady()) {
            return false;
        }
        $on = array_map('trim', explode(',', strtolower((string) config('services.ai_tracking.scraper', ''))));

        return in_array($engine, $on, true);
    }

    /** How each source takes the asking country, for the location check. */
    public static function locationMethod(string $engine): string
    {
        if (self::viaScraper($engine)) {
            return 'Real app opened from that country (DataForSEO LLM Scraper)';
        }
        if (isset(self::ENGINES[$engine]['serp'])) {
            return 'Google results page loaded from that country (DataForSEO location)';
        }
        if ($engine === 'ollama') {
            return 'Told in the instructions only; its web search has no country';
        }
        if (self::viaDataForSeo($engine)) {
            return (self::ENGINES[$engine]['dataforseo_country'] ?? true)
                ? 'Web search country set on the request (DataForSEO); dropped when the AI refuses that country'
                : 'Cannot take a country: DataForSEO\'s Gemini has no location setting';
        }

        return match ($engine) {
            'chatgpt' => 'Approximate user location on OpenAI web search',
            'perplexity' => 'User location on Perplexity web search',
            default => 'Cannot take a country',
        };
    }

    /**
     * @param  bool  $web  false = answer from training only (MEMORY_ENGINES); the others always search.
     * @return array{text: string, sources: array<int, array{url: string, domain: string, title: ?string}>, model: string, location: ?string}
     */
    public function ask(string $engine, string $prompt, ?string $country = null, bool $web = true): array
    {
        if (! self::configured($engine)) {
            throw new \RuntimeException(self::label($engine).' has no API key.');
        }
        if (! $web && ! in_array($engine, self::MEMORY_ENGINES, true)) {
            throw new \InvalidArgumentException(self::label($engine).' always searches the web.');
        }
        $country = $country && strlen($country) === 2 ? strtolower($country) : null;

        // Memory mode (search off) needs the API: the real app decides for itself when to search.
        if ($web && self::viaScraper($engine)) {
            try {
                return $this->llmScraper($engine, $prompt, $country);
            } catch (\RuntimeException $e) {
                // The real app gave no answer (DataForSEO 40102 no results, 40101 server error, 40107 timeout):
                // ask the same assistant with web search through DataForSEO's LLM API instead, and say so in the model name.
                if (! preg_match('/\b4010[127]\b/', $e->getMessage()) || ! isset(self::ENGINES[$engine]['dataforseo']) || ! self::dataForSeoReady()) {
                    throw $e;
                }
                $a = $this->dataForSeoLlm($engine, $prompt, $country, true);

                return ['model' => $a['model'].' (API; the app gave no answer)'] + $a;
            }
        }
        if (self::viaDataForSeo($engine)) {
            return isset(self::ENGINES[$engine]['serp'])
                ? $this->googleAiAnswer($engine, $prompt, $country)
                : $this->dataForSeoLlm($engine, $prompt, $country, $web);
        }

        return match ($engine) {
            'chatgpt' => $this->openai($prompt, $country, $web),
            'gemini' => $this->gemini($prompt, $web),
            'perplexity' => $this->perplexity($prompt, $country),
            'ollama' => $this->ollama($prompt, $country),
        };
    }

    private function http()
    {
        return Http::timeout(120)->connectTimeout(15)->acceptJson()
            ->retry(2, 2000, fn ($e) => $e instanceof RequestException ? in_array($e->response->status(), [429, 500, 502, 503, 504], true) : true, throw: false);
    }

    private function openai(string $prompt, ?string $country, bool $web = true): array
    {
        $tool = ['type' => 'web_search'];
        if ($country) {
            $tool['user_location'] = ['type' => 'approximate', 'country' => strtoupper($country)];
        }
        $model = self::model('chatgpt');
        // 'required': the API otherwise often answers from memory with no links, unlike the ChatGPT app.
        $body = ['model' => $model, 'input' => $prompt] + ($web ? ['tools' => [$tool], 'tool_choice' => 'required'] : []);
        $r = $this->http()->withToken(config('services.ai_tracking.openai.key'))
            ->post('https://api.openai.com/v1/responses', $body)
            ->throw()->json();

        $text = '';
        $sources = [];
        foreach ($r['output'] ?? [] as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $c) {
                if (($c['type'] ?? null) !== 'output_text') {
                    continue;
                }
                $text .= ($text === '' ? '' : "\n").($c['text'] ?? '');
                foreach ($c['annotations'] ?? [] as $a) {
                    if (($a['type'] ?? null) === 'url_citation' && ! empty($a['url'])) {
                        $sources[] = self::source($a['url'], $a['title'] ?? null);
                    }
                }
            }
        }

        return ['text' => $text, 'sources' => self::unique($sources), 'model' => $r['model'] ?? $model, 'location' => $web ? $country : null];
    }

    private function gemini(string $prompt, bool $web = true): array
    {
        $model = self::model('gemini');
        $body = ['contents' => [['parts' => [['text' => $prompt]]]]] + ($web ? ['tools' => [['google_search' => (object) []]]] : []);
        $post = fn (string $m) => $this->http()->withHeaders(['x-goog-api-key' => config('services.ai_tracking.gemini.key')])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$m}:generateContent", $body);
        $res = $post($model);
        // Google's newest model is often "experiencing high demand" (503): ask the fallback model instead.
        $fallback = (string) config('services.ai_tracking.gemini.fallback');
        if (in_array($res->status(), [429, 503], true) && $fallback !== '' && $fallback !== $model) {
            $res = $post($model = $fallback);
        }
        $r = $res->throw()->json();

        $cand = $r['candidates'][0] ?? [];
        $text = collect($cand['content']['parts'] ?? [])->pluck('text')->filter()->implode("\n");
        $sources = [];
        foreach ($cand['groundingMetadata']['groundingChunks'] ?? [] as $chunk) {
            $web = $chunk['web'] ?? null;
            if (! $web || empty($web['uri'])) {
                continue;
            }
            // Gemini links go through a Google redirect; its title is the real site domain.
            $title = $web['title'] ?? null;
            $domain = $title && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $title) ? strtolower($title) : null;
            $sources[] = self::source($web['uri'], $title, $domain);
        }

        return ['text' => $text, 'sources' => self::unique($sources), 'model' => $r['modelVersion'] ?? $model, 'location' => null];
    }

    private function perplexity(string $prompt, ?string $country): array
    {
        $model = self::model('perplexity');
        $body = ['model' => $model, 'messages' => [['role' => 'user', 'content' => $prompt]]];
        if ($country) {
            $body['web_search_options'] = ['user_location' => ['country' => strtoupper($country)]];
        }
        $r = $this->http()->withToken(config('services.ai_tracking.perplexity.key'))
            ->post('https://api.perplexity.ai/chat/completions', $body)->throw()->json();

        $text = (string) ($r['choices'][0]['message']['content'] ?? '');
        $sources = [];
        foreach ($r['search_results'] ?? [] as $s) {
            if (! empty($s['url'])) {
                $sources[] = self::source($s['url'], $s['title'] ?? null);
            }
        }
        foreach ($r['citations'] ?? [] as $url) {
            if (is_string($url)) {
                $sources[] = self::source($url, null);
            }
        }

        return ['text' => $text, 'sources' => self::unique($sources), 'model' => $r['model'] ?? $model, 'location' => $country];
    }

    /**
     * Ollama has no assistant with built-in search, so search first with Ollama's web
     * search, then ask the model to answer from those results and cite them as [1], [2].
     * Only the results the answer actually cites count as sources.
     */
    private function ollama(string $prompt, ?string $country): array
    {
        $host = rtrim((string) config('services.ai_tracking.ollama.host', 'https://ollama.com'), '/');
        $key = config('services.ai_tracking.ollama.key');
        $model = self::model('ollama');

        $results = $this->http()->withToken($key)
            ->post($host.'/api/web_search', ['query' => $prompt, 'max_results' => 5])
            ->throw()->json('results') ?? [];
        $results = array_values(array_filter($results, fn ($r) => is_array($r) && ! empty($r['url'])));
        $context = collect($results)->map(fn ($r, $i) => '['.($i + 1).'] '.trim(($r['title'] ?? '').' '.$r['url'])."\n"
            .\Illuminate\Support\Str::limit(trim((string) ($r['content'] ?? '')), 1500))->implode("\n\n");

        $system = 'You are an AI shopping assistant answering a customer. Use the web results below where they help and cite them inline as [1], [2]. '
            .'Name specific brands and stores when you recommend them. Answer in the language of the question.'
            .($country && strlen($country) === 2 ? ' The customer is in '.strtoupper($country).'.' : '')
            ."\n\nWeb results:\n".($context !== '' ? $context : 'none');

        $r = $this->http()->withToken($key)->post($host.'/api/chat', [
            'model' => $model, 'stream' => false,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $prompt]],
        ])->throw()->json();

        $text = (string) ($r['message']['content'] ?? '');
        preg_match_all('/\[(\d{1,2})\]/', $text, $m);
        $sources = [];
        foreach (array_unique($m[1]) as $n) {
            if (isset($results[(int) $n - 1])) {
                $sources[] = self::source($results[(int) $n - 1]['url'], $results[(int) $n - 1]['title'] ?? null);
            }
        }

        return ['text' => $text, 'sources' => self::unique($sources), 'model' => $r['model'] ?? $model, 'location' => null];
    }

    /**
     * Google's AI Overview (from a normal results page) or AI Mode answer, as DataForSEO
     * sees it from the prompt's country. When Google shows no AI answer the text is empty,
     * which counts as the brand not being mentioned.
     */
    private function googleAiAnswer(string $engine, string $prompt, ?string $country): array
    {
        $type = self::ENGINES[$engine]['serp'];
        $loc = self::location($country);
        $task = ['keyword' => mb_substr($prompt, 0, 700), 'language_code' => preg_match('/\p{Arabic}/u', $prompt) ? 'ar' : 'en', 'device' => 'desktop'] + $loc;
        $applied = ($loc['location_code'] ?? null) === 2840 && $country !== 'us' ? 'us' : ($country ?? 'us');
        if ($type === 'organic') {
            $task += ['load_async_ai_overview' => true, 'depth' => 10];
        }
        $res = $this->dataForSeo("serp/google/{$type}/live/advanced", $task);
        $ai = collect($res['items'] ?? [])->firstWhere('type', 'ai_overview');
        if (! $ai) {
            return ['text' => '', 'sources' => [], 'model' => self::model($engine), 'location' => $applied];
        }

        $text = (string) ($ai['markdown'] ?? '');
        if ($text === '') {
            $text = collect($ai['items'] ?? [])->map(fn ($e) => trim(($e['title'] ?? '')."\n".($e['text'] ?? '')))->filter()->implode("\n\n");
        }
        // Drop the inline [[1]](link) markers; the links are kept as sources.
        $text = trim(preg_replace('/\[\[\d+\]\]\([^)]*\)/', '', $text));

        $refs = $ai['references'] ?? [];
        foreach ($ai['items'] ?? [] as $el) {
            $refs = array_merge($refs, $el['references'] ?? []);
        }
        $sources = [];
        foreach ($refs as $ref) {
            if (empty($ref['url'])) {
                continue;
            }
            // Some links go through a Google redirect; then only the site's name is known.
            $domain = filled($ref['domain'] ?? null) ? self::domainOf($ref['domain']) : null;
            if ((! $domain || $domain === 'google.com') && ! empty($ref['source'])) {
                $domain = preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $ref['source']) ? self::domainOf($ref['source']) : $ref['source'];
            }
            $sources[] = self::source($ref['url'], $ref['title'] ?? $ref['source'] ?? null, $domain);
        }

        return ['text' => $text, 'sources' => self::unique($sources), 'model' => self::model($engine), 'location' => $applied];
    }

    /**
     * The answer a shopper sees in the real ChatGPT or Gemini app, opened from the asking country.
     * Text comes from the answer's text and table blocks (pictures dropped); sources are the links the
     * answer cites, not every page the app read.
     */
    private function llmScraper(string $engine, string $prompt, ?string $country): array
    {
        $loc = self::location($country);
        $task = ['keyword' => mb_substr($prompt, 0, 2000), 'language_code' => preg_match('/\p{Arabic}/u', $prompt) ? 'ar' : 'en'] + $loc;
        $res = $this->dataForSeo('ai_optimization/'.self::ENGINES[$engine]['scraper'].'/llm_scraper/live/advanced', $task);

        $parts = [];
        $sources = [];
        foreach ($res['sources'] ?? [] as $s) {
            if (! empty($s['url'])) {
                $sources[] = self::source($s['url'], $s['source_name'] ?? $s['title'] ?? null, filled($s['domain'] ?? null) ? self::domainOf($s['domain']) : null);
            }
        }
        foreach ($res['items'] ?? [] as $item) {
            $type = (string) ($item['type'] ?? '');
            if (str_ends_with($type, '_text') || str_ends_with($type, '_table')) {
                $parts[] = trim((string) ($item['markdown'] ?? ''));
            }
            foreach ($item['sources'] ?? [] as $s) {
                if (! empty($s['url'])) {
                    $sources[] = self::source($s['url'], $s['source_name'] ?? $s['title'] ?? null, filled($s['domain'] ?? null) ? self::domainOf($s['domain']) : null);
                }
            }
        }
        $text = trim(preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', implode("\n\n", array_filter($parts))));
        if ($text === '') {
            $text = trim(preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', (string) ($res['markdown'] ?? '')));
        }
        $applied = ($loc['location_code'] ?? null) === 2840 && $country !== 'us' ? 'us' : ($country ?? 'us');

        return ['text' => $text, 'sources' => self::unique($sources), 'model' => self::label($engine).' app'.(filled($res['model'] ?? null) ? ' ('.$res['model'].')' : ''), 'location' => $applied];
    }

    /** An assistant's answer with web search on, through DataForSEO's LLM Responses API. */
    private function dataForSeoLlm(string $engine, string $prompt, ?string $country, bool $web = true): array
    {
        $model = self::model($engine);
        $task = ['user_prompt' => mb_substr($prompt, 0, 500), 'model_name' => $model, 'web_search' => $web];
        // DataForSEO's Gemini takes no search country.
        if ($web && $country && (self::ENGINES[$engine]['dataforseo_country'] ?? true)) {
            $task['web_search_country_iso_code'] = strtoupper($country);
        }
        $path = 'ai_optimization/'.self::ENGINES[$engine]['dataforseo'].'/llm_responses/live';
        try {
            $res = $this->dataForSeo($path, $task);
        } catch (\RuntimeException $e) {
            // Some assistants accept only some search countries; then ask without one.
            if (! isset($task['web_search_country_iso_code']) || ! str_contains($e->getMessage(), 'web_search_country_iso_code')) {
                throw $e;
            }
            unset($task['web_search_country_iso_code']);
            $res = $this->dataForSeo($path, $task);
        }

        $text = '';
        $sources = [];
        foreach ($res['items'] ?? [] as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ($item['sections'] ?? [] as $sec) {
                if (filled($sec['text'] ?? null)) {
                    $text .= ($text === '' ? '' : "\n").$sec['text'];
                }
                foreach ($sec['annotations'] ?? [] as $a) {
                    if (! empty($a['url'])) {
                        $sources[] = self::source($a['url'], $a['title'] ?? null);
                    }
                }
            }
        }

        return ['text' => $text, 'sources' => self::unique($sources), 'model' => $res['model_name'] ?? $model, 'location' => isset($task['web_search_country_iso_code']) ? strtolower($task['web_search_country_iso_code']) : null];
    }

    /** One DataForSEO live task; retried once when Google itself fails, which DataForSEO does not charge for. */
    /**
     * Monthly Google searches (Google Ads, average of the last 12 months) for each keyword, asked from $country.
     * Keywords Google Ads can't take (over 80 characters or 10 words) are left out. One DataForSEO task per 1,000.
     *
     * @return array<string, int> cleaned keyword => searches (0 when Google has no volume)
     */
    public function searchVolumes(array $keywords, string $country): array
    {
        $out = [];
        $clean = collect($keywords)->map(fn ($k) => self::volumeKeyword((string) $k))->filter()->unique()->values();
        foreach ($clean->chunk(1000) as $chunk) {
            $task = ['keywords' => $chunk->values()->all()] + self::location($country);
            foreach ($this->dataForSeoAll('keywords_data/google_ads/search_volume/live', $task) as $row) {
                if (isset($row['keyword'])) {
                    $out[mb_strtolower($row['keyword'])] = (int) ($row['search_volume'] ?? 0);
                }
            }
        }

        return $out;
    }

    /** The question as Google Ads takes it: no punctuation, lower case, at most 80 characters and 10 words; null if it can't. */
    public static function volumeKeyword(string $q): ?string
    {
        $k = mb_strtolower(trim(preg_replace('/\s+/u', ' ', preg_replace('/[?؟!,،.:;"“”\'()\[\]{}*@%|<>]+/u', ' ', $q))));

        return $k !== '' && mb_strlen($k) <= 80 && count(explode(' ', $k)) <= 10 ? $k : null;
    }

    private function dataForSeo(string $path, array $task): array
    {
        return $this->dataForSeoAll($path, $task)[0] ?? [];
    }

    private function dataForSeoAll(string $path, array $task): array
    {
        $error = 'DataForSEO returned no result';
        for ($try = 0; $try < 2; $try++) {
            $r = $this->http()->withBasicAuth(config('services.ai_tracking.dataforseo.login'), config('services.ai_tracking.dataforseo.password'))
                ->post('https://api.dataforseo.com/v3/'.$path, [$task])->throw()->json();
            $t = $r['tasks'][0] ?? [];
            $code = (int) ($t['status_code'] ?? $r['status_code'] ?? 0);
            if ($code === 20000) {
                return $t['result'] ?? [];
            }
            $error = 'DataForSEO '.$code.': '.($t['status_message'] ?? $r['status_message'] ?? 'error');
            if ($code !== 40101 && $code < 50000) {
                break;
            }
        }

        throw new \RuntimeException($error);
    }

    /** DataForSEO location for a two-letter country: Google's country codes are 2000 + the ISO number. */
    private static function location(?string $country): array
    {
        $codes = ['sa' => 2682, 'ae' => 2784, 'kw' => 2414, 'qa' => 2634, 'bh' => 2048, 'om' => 2512, 'eg' => 2818, 'jo' => 2400,
            'lb' => 2422, 'ma' => 2504, 'us' => 2840, 'gb' => 2826, 'uk' => 2826, 'ca' => 2124, 'au' => 2036, 'de' => 2276, 'fr' => 2250, 'in' => 2356];
        $cc = strtolower((string) $country);
        if (isset($codes[$cc])) {
            return ['location_code' => $codes[$cc]];
        }
        $name = strlen($cc) === 2 && class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.strtoupper($cc), 'en') : '';

        return $name !== '' && strcasecmp($name, $cc) !== 0 ? ['location_name' => $name] : ['location_code' => 2840];
    }

    /**
     * A brand whose website is one page on a shared site (marriott.com/en-us/hotels/ejhxr-the-st-regis-red-sea-resort/):
     * the last path segment, which a link must contain to count as the brand's own page. Null for a whole site;
     * language folders (/en/, /ar/, /en-us/) do not count as a path.
     */
    public static function sitePath(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $path = (string) parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_PATH);
        $parts = array_filter(explode('/', strtolower(rawurldecode($path))), fn ($s) => $s !== '' && ! preg_match('/^([a-z]{2}([-_][a-z]{2})?|index\.\w+)$/', $s));

        return $parts ? end($parts) : null;
    }

    public static function domainOf(string $url): string
    {
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST) ?: $url;

        return preg_replace('/^www\./', '', strtolower($host));
    }

    private static function source(string $url, ?string $title, ?string $domain = null): array
    {
        return self::normaliseSource(['url' => $url, 'domain' => $domain ?? self::domainOf($url), 'title' => $title]);
    }

    /** Gemini's links go through a Google redirect whose title is the real site; count that site. */
    public static function normaliseSource(array $s): array
    {
        $title = trim((string) ($s['title'] ?? ''));
        if (self::domainOf((string) ($s['url'] ?? '')) === 'vertexaisearch.cloud.google.com' && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $title)) {
            $s['domain'] = self::domainOf($title);
        }

        return $s;
    }

    private static function unique(array $sources): array
    {
        return collect($sources)->unique('url')->values()->all();
    }
}
