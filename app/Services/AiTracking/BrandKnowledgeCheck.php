<?php

namespace App\Services\AiTracking;

use App\Models\AiBrandCheck;
use App\Models\AiTrackingProfile;
use App\Services\OllamaService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Brand knowledge check: asks each AI "what do you know about this brand?" and stores what it says.
 *
 * ChatGPT, Gemini and Claude are asked twice: from memory (web search off, so only what they learned in
 * training) and with web search on. Perplexity and Google AI Mode always search, so they are asked once.
 * Each answer is asked in Arabic and English, and the facts it states are pulled out into fields so the
 * AIs can be compared with each other and with the brand's real facts.
 */
class BrandKnowledgeCheck
{
    /** Sources and the modes each one supports. */
    public const PLAN = [
        'chatgpt' => ['memory', 'web'],
        'gemini' => ['memory', 'web'],
        'claude' => ['memory', 'web'],
        'perplexity' => ['web'],
        'google_ai_mode' => ['web'],
    ];

    public const FIELDS = ['knows', 'company', 'origin', 'founded', 'products', 'prices', 'certifications', 'reputation', 'complaints', 'where_sold', 'website', 'competitors', 'tone'];

    public function __construct(private AiEngineClient $client, private PromptTracker $tracker) {}

    /**
     * Arabic and English wording of the question, by the client's kind of business (tenant industry):
     * real estate and cars get their own wording; anything else keeps the original honey wording (Al Shifa).
     * Every wording stays under DataForSEO's 500-character limit.
     */
    public static function prompt(string $name, string $lang, ?string $industry = null): string
    {
        $kind = match ($industry) {
            'real_estate' => 'real_estate',
            'automotive' => 'automotive',
            'hospitality_food_services', 'travel_destinations' => 'hotel',
            default => 'honey',
        };

        return match ($kind.'.'.$lang) {
            'real_estate.ar' => "ماذا تعرف عن المشروع العقاري أو المطور «{$name}»؟ اذكر كل ما تعرفه: الشركة المطورة، الموقع، سنة الإطلاق، أنواع الوحدات، الأسعار التقريبية، خطط السداد والتراخيص، السمعة وآراء المشترين، الشكاوى أو المخاوف، أين تُباع الوحدات، الموقع الإلكتروني، والمنافسين. إذا لم تكن متأكداً من معلومة فقل ذلك بوضوح.",
            'real_estate.en' => "What do you know about the real estate project or developer \"{$name}\"? Tell me everything you know: the developer behind it, location, year launched, unit types, typical prices, payment plans and licences, reputation and buyer opinions, complaints or concerns, where units are sold, its website, and its main competitors. If you are not sure about something, say so.",
            'automotive.ar' => "ماذا تعرف عن علامة السيارات «{$name}»؟ اذكر كل ما تعرفه: الشركة المالكة، بلد المنشأ، سنة التأسيس، الطرازات الرئيسية، الأسعار التقريبية في السعودية، الجودة والضمان، السمعة وآراء الملاك، الشكاوى أو المخاوف، أين تُباع، الموقع الإلكتروني، والمنافسين. إذا لم تكن متأكداً من معلومة فقل ذلك بوضوح.",
            'automotive.en' => "What do you know about the car brand \"{$name}\"? Tell me everything you know: the company behind it, country of origin, year founded, main models, typical prices in Saudi Arabia, quality and warranty, reputation and owner opinions, complaints or concerns, where it is sold, its website, and its main competitors. If you are not sure about something, say so.",
            'hotel.ar' => "ماذا تعرف عن المنتجع أو الفندق «{$name}»؟ اذكر كل ما تعرفه: الشركة المالكة أو المشغلة، الموقع، سنة الافتتاح، أنواع الغرف والفلل، الأسعار التقريبية لليلة، الجوائز والتصنيفات، السمعة وآراء النزلاء، الشكاوى أو المخاوف، طرق الحجز، الموقع الإلكتروني، والمنافسين. إذا لم تكن متأكداً من معلومة فقل ذلك بوضوح.",
            'hotel.en' => "What do you know about the resort or hotel \"{$name}\"? Tell me everything you know: the company that owns or runs it, location, year opened, room and villa types, typical nightly prices, awards and ratings, reputation and guest opinions, complaints or concerns, how to book, its website, and its main competitors. If you are not sure about something, say so.",
            'honey.ar' => "ماذا تعرف عن علامة «{$name}» للعسل؟ اذكر كل ما تعرفه: الشركة المالكة، بلد المنشأ، سنة التأسيس، المنتجات الرئيسية، الأسعار التقريبية، الجودة والشهادات، السمعة وآراء العملاء، الشكاوى أو المخاوف، أين تُباع، الموقع الإلكتروني، والمنافسين. إذا لم تكن متأكداً من معلومة فقل ذلك بوضوح.",
            default => "What do you know about the honey brand \"{$name}\"? Tell me everything you know: the company behind it, country of origin, year founded, main products, typical prices, quality and certifications, reputation and customer opinions, complaints or concerns, where it is sold, its website, and its main competitors. If you are not sure about something, say so.",
        };
    }

    /** The brand's name to use in each language: the first Arabic spelling for Arabic, the main name for English. */
    public static function names(array $brand): array
    {
        $ar = collect($brand['aliases'] ?? [])->first(fn ($a) => preg_match('/\p{Arabic}/u', (string) $a));

        return ['ar' => $ar ?: $brand['name'], 'en' => $brand['name']];
    }

    /**
     * The client plus its main competitors: the first $top in the Competitors tab order (the same five the
     * report's "Share of voice by LLM" uses). $only names specific competitors instead.
     *
     * @return array<int, array{name: string, aliases: array, client: bool}>
     */
    public function brandsFor(AiTrackingProfile $profile, int $top = 5, array $only = []): array
    {
        $all = $this->tracker->brandsFor($profile);   // client first, then competitors in tab order
        if ($only) {
            $want = array_map('mb_strtolower', $only);

            return array_values(array_filter($all, fn ($b) => $b['client'] || in_array(mb_strtolower($b['name']), $want, true)));
        }

        // Destinations are places, not brands: no brand facts to check.
        return array_slice(array_values(array_filter($all, fn ($b) => ($b['group'] ?? null) !== 'destination')), 0, 1 + $top);
    }

    /**
     * Asks every planned source about each brand. Skips answers already stored this month unless $force.
     *
     * @return array{asked: int, skipped: int, failed: int}
     */
    public function run(AiTrackingProfile $profile, array $brands, array $engines = [], bool $force = false, string $country = 'sa', ?callable $progress = null): array
    {
        $today = Carbon::today();
        $stats = ['asked' => 0, 'skipped' => 0, 'failed' => 0];
        $plan = array_filter(self::PLAN, fn ($modes, $e) => (! $engines || in_array($e, $engines, true)) && AiEngineClient::configured($e), ARRAY_FILTER_USE_BOTH);
        $industry = \App\Models\Tenant::find($profile->tenant_id)?->industry;

        foreach ($brands as $brand) {
            foreach (self::names($brand) as $lang => $name) {
                $prompt = self::prompt($name, $lang, $industry);
                foreach ($plan as $engine => $modes) {
                    foreach ($modes as $mode) {
                        $key = ['tenant_id' => $profile->tenant_id, 'brand' => $brand['name'], 'engine' => $engine, 'mode' => $mode, 'language' => $lang];
                        $done = AiBrandCheck::where($key)->where('status', 'ok')->where('run_on', '>=', $today->copy()->startOfMonth())->exists();
                        if ($done && ! $force) {
                            $stats['skipped']++;

                            continue;
                        }
                        $this->askOne($key + ['is_client' => (bool) $brand['client']], $prompt, $country, $today) ? $stats['asked']++ : $stats['failed']++;
                        $progress && $progress($brand['name'], $engine, $mode, $lang);
                    }
                }
            }
        }

        return $stats;
    }

    private function askOne(array $key, string $prompt, string $country, Carbon $on): bool
    {
        $where = array_intersect_key($key, array_flip(['tenant_id', 'brand', 'engine', 'mode', 'language'])) + ['run_on' => $on->toDateString()];
        try {
            $a = $this->client->ask($key['engine'], $prompt, $key['mode'] === 'web' ? $country : null, $key['mode'] === 'web');
            AiBrandCheck::updateOrCreate($where, [
                'is_client' => $key['is_client'], 'prompt' => $prompt, 'status' => 'ok', 'error' => null,
                'model' => $a['model'], 'location' => $a['location'] ?? 'none', 'answer' => $a['text'], 'sources' => $a['sources'],
                'facts' => $this->facts($key['brand'], $a['text']),
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Brand knowledge check failed', $where + ['error' => $e->getMessage()]);
            AiBrandCheck::updateOrCreate($where, ['is_client' => $key['is_client'], 'prompt' => $prompt, 'status' => 'error', 'model' => AiEngineClient::model($key['engine']), 'error' => mb_substr($e->getMessage(), 0, 1000)]);

            return false;
        }
    }

    /**
     * The facts an answer states about the brand, as fields. Read by the open model (Ollama); null when it is
     * off or its reply is not valid JSON. Nothing is added that the answer does not say.
     */
    public function facts(string $brand, string $answer): ?array
    {
        if (trim($answer) === '' || ! filled(config('services.ollama.host'))) {
            return null;
        }
        $reply = app(OllamaService::class)->chat(
            'You read an AI assistant\'s answer about a brand and extract only what the answer itself states. Reply with one JSON object and nothing else, with these keys: '
            .'"knows" ("yes" if it describes the brand, "partly" if it is vague or unsure, "no" if it says it does not know the brand or describes a different company), '
            .'"company", "origin" (country), "founded" (year), "products" (array), "prices" (short text with currency), "certifications" (array), '
            .'"reputation" (one short English sentence), "complaints" (array), "where_sold" (array of shops or channels), "website", "competitors" (array of brand names), '
            .'"tone" ("positive", "neutral" or "negative" towards the brand). Write values in English. Use null or [] when the answer does not say.',
            [['role' => 'user', 'content' => "Brand: {$brand}\n\nAnswer:\n".mb_substr($answer, 0, 8000)]]
        );
        if (! preg_match('/\{.*\}/s', $reply, $m)) {
            return null;
        }
        $data = json_decode($m[0], true);
        if (! is_array($data)) {
            return null;
        }
        return self::normalise($data);
    }

    /** Fields that hold lists; every other field holds one value. */
    public const LIST_FIELDS = ['products', 'certifications', 'complaints', 'where_sold', 'competitors'];

    /** Clean the open model's JSON: lists stay lists, single values become one string (a list there is joined). */
    public static function normalise(array $data): array
    {
        $out = [];
        foreach (self::FIELDS as $f) {
            $v = $data[$f] ?? null;
            $list = is_array($v) ? array_values(array_filter(array_map(fn ($x) => is_scalar($x) ? trim((string) $x) : null, $v), fn ($x) => $x !== null && $x !== '')) : null;
            if (in_array($f, self::LIST_FIELDS, true)) {
                $out[$f] = $list ?? (is_scalar($v) && trim((string) $v) !== '' ? [trim((string) $v)] : []);
            } else {
                $out[$f] = $list !== null ? (implode(', ', $list) ?: null) : (is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null);
            }
        }

        return $out;
    }

    /**
     * Latest stored check per brand, source, mode and language, plus where the AIs disagree on a fact.
     *
     * @return array<int, array{brand: string, client: bool, run_on: ?string, rows: array, disagree: array<string, array<string>>}>
     */
    public static function summary(int $tenantId): array
    {
        $latest = AiBrandCheck::where('tenant_id', $tenantId)->max('run_on');
        if (! $latest) {
            return [];
        }
        $month = Carbon::parse($latest)->startOfMonth();
        $rows = AiBrandCheck::where('tenant_id', $tenantId)->where('run_on', '>=', $month)->orderBy('run_on')->get()
            ->keyBy(fn ($c) => $c->brand.'|'.$c->engine.'|'.$c->mode.'|'.$c->language);   // the newest wins

        return $rows->groupBy('brand')->map(function ($g, $brand) {
            $ok = $g->where('status', 'ok');
            $disagree = [];
            // Origin and founding year only: company names differ in spelling and legal suffixes, not in fact.
            foreach (['origin', 'founded'] as $f) {
                $vals = $ok->map(fn ($c) => $c->facts[$f] ?? null)->filter()
                    ->map(fn ($v) => $f === 'founded' ? (preg_match('/\b(1[89]\d\d|20\d\d)\b/', (string) $v, $y) ? $y[1] : null) : trim(preg_replace('/[^\p{L}\p{N},]+/u', ' ', mb_strtolower((string) $v))))
                    ->filter()->unique()->values();
                if ($vals->count() > 1) {
                    $disagree[$f] = $vals->all();
                }
            }

            return [
                'brand' => $brand,
                'client' => (bool) $g->first()->is_client,
                'run_on' => optional($g->max('run_on'))->format('j M Y'),
                'knows' => ['yes' => $ok->filter(fn ($c) => ($c->facts['knows'] ?? null) === 'yes')->count(), 'all' => $ok->count()],
                'rows' => $g->sortBy([fn ($a, $b) => array_search($a->engine, array_keys(self::PLAN)) <=> array_search($b->engine, array_keys(self::PLAN)), ['mode', 'asc'], ['language', 'asc']])->values()->all(),
                'disagree' => $disagree,
            ];
        })->sortByDesc('client')->values()->all();
    }
}
