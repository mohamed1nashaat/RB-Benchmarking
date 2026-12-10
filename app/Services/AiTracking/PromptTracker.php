<?php

namespace App\Services\AiTracking;

use App\Models\AiPromptRun;
use App\Models\AiTrackedPrompt;
use App\Models\AiTrackingProfile;
use App\Models\Competitor;
use App\Models\SemrushReport;
use App\Models\Tenant;
use App\Services\OllamaService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Runs a client's tracked prompts through each AI assistant once a month and
 * stores who was named, in what order, and which sites were cited.
 */
class PromptTracker
{
    public function __construct(private AiEngineClient $client, private AnswerAnalyzer $analyzer) {}

    /** Client first, then the competitors from the Competitors tab. */
    public function brandsFor(AiTrackingProfile $profile): array
    {
        $tenant = Tenant::find($profile->tenant_id);
        $brands = [['name' => $tenant?->name ?? 'Client', 'domain' => $profile->domain, 'aliases' => $profile->aliases ?? [], 'client' => true]];
        foreach (Competitor::where('tenant_id', $profile->tenant_id)->orderBy('sort_order')->orderBy('name')->get() as $c) {
            $brands[] = ['name' => $c->name, 'domain' => $c->website ? AiEngineClient::domainOf($c->website) : null, 'path' => AiEngineClient::sitePath($c->website), 'aliases' => $c->aliases ?? [], 'client' => false, 'group' => $c->brand_group];
        }

        return $brands;
    }

    /** Engines this profile asks that also have an API key. */
    public function enginesFor(AiTrackingProfile $profile, array $only = []): array
    {
        $wanted = $profile->engines ?: array_keys(AiEngineClient::ENGINES);
        if ($only) {
            $wanted = array_intersect($wanted, $only);
        }

        return array_values(array_filter($wanted, fn ($e) => AiEngineClient::configured($e)));
    }

    /**
     * @return array{asked: int, skipped: int, failed: int}
     */
    public function run(AiTrackingProfile $profile, array $only = [], bool $force = false, ?int $limit = null, ?callable $progress = null): array
    {
        $engines = $this->enginesFor($profile, $only);
        $brands = $this->brandsFor($profile);
        $limit = $limit ?? (int) config('services.ai_tracking.max_prompts', 50);
        $prompts = AiTrackedPrompt::where('tenant_id', $profile->tenant_id)->where('active', true)
            ->orderByDesc('volume')->orderBy('id')->limit($limit)->get();
        $today = Carbon::today();
        // One answer per question and source each month: a re-run only asks what has no answer yet.
        $monthStart = $today->copy()->startOfMonth();
        $stats = ['asked' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($prompts as $prompt) {
            foreach ($engines as $engine) {
                $exists = AiPromptRun::where('ai_tracked_prompt_id', $prompt->id)->where('engine', $engine)
                    ->where('status', 'ok')->whereBetween('run_on', [$monthStart->toDateString(), $today->toDateString()])->exists();
                if ($exists && ! $force) {
                    $stats['skipped']++;

                    continue;
                }
                $this->runOne($prompt, $engine, $brands, $today) ? $stats['asked']++ : $stats['failed']++;
                $progress && $progress($prompt, $engine);
            }
        }

        return $stats;
    }

    /**
     * Scores the answers already saved against the current client and competitor names,
     * so a new competitor or alias counts in past answers without asking the AIs again.
     * A brand that is no longer named loses its sentiment; a newly named one gets none.
     *
     * @return array{answers: int, changed: int}
     */
    public function rescore(AiTrackingProfile $profile, bool $rateMissing = false): array
    {
        $brands = $this->brandsFor($profile);
        $stats = ['answers' => 0, 'changed' => 0];
        AiPromptRun::where('tenant_id', $profile->tenant_id)->where('status', 'ok')->orderBy('id')
            ->chunkById(200, function ($runs) use ($brands, $rateMissing, &$stats) {
                foreach ($runs as $run) {
                    $sources = array_map([AiEngineClient::class, 'normaliseSource'], (array) $run->sources);
                    $a = $this->analyzer->analyze((string) $run->answer, $sources, $brands);
                    // Keep tones already rated; the client's may only be on the run itself.
                    $old = collect((array) $run->brands)->keyBy('name');
                    $named = array_map(function ($b) use ($old, $run) {
                        if (($b['rank'] ?? null) === null) {
                            return $b;
                        }
                        if (array_key_exists('sentiment', $old[$b['name']] ?? [])) {
                            return $b + ['sentiment' => $old[$b['name']]['sentiment']];
                        }

                        return $b['client'] && $run->sentiment ? $b + ['sentiment' => $run->sentiment] : $b;
                    }, $a['brands']);
                    if ($rateMissing && collect($named)->contains(fn ($b) => ($b['rank'] ?? null) !== null && ! array_key_exists('sentiment', $b))) {
                        $missing = collect($named)->filter(fn ($b) => ($b['rank'] ?? null) !== null && ! array_key_exists('sentiment', $b))->pluck('name')->all();
                        $tones = $this->brandSentiments((string) $run->answer, $missing);
                        $named = array_map(fn ($b) => in_array($b['name'], $missing, true) && $tones ? $b + ['sentiment' => $tones[$b['name']] ?? null] : $b, $named);
                    }
                    $client = collect($named)->firstWhere('client', true);
                    $new = ['sources' => $sources, 'brand_mentioned' => $a['mentioned'], 'brand_rank' => $a['rank'], 'brand_cited' => $a['cited'], 'brands' => $named,
                        'sentiment' => $a['mentioned'] ? ($client['sentiment'] ?? $run->sentiment) : null];
                    $stats['answers']++;
                    // Loose comparison: MySQL JSON columns hand keys back in their own order.
                    if (array_map(fn ($k) => $run->{$k}, array_combine(array_keys($new), array_keys($new))) != $new) {
                        $run->fill($new)->save();
                        $stats['changed']++;
                    }
                }
            });

        return $stats;
    }

    public function runOne(AiTrackedPrompt $prompt, string $engine, array $brands, ?Carbon $on = null): bool
    {
        $on ??= Carbon::today();
        $key = ['ai_tracked_prompt_id' => $prompt->id, 'engine' => $engine, 'run_on' => $on->toDateString()];
        try {
            $answer = $this->client->ask($engine, $prompt->prompt, $prompt->country);
            $a = $this->analyzer->analyze($answer['text'], $answer['sources'], $brands);
            $a['brands'] = $this->withSentiment($answer['text'], $a['brands']);
            AiPromptRun::updateOrCreate($key, [
                'tenant_id' => $prompt->tenant_id,
                'model' => $answer['model'],
                'location' => $answer['location'] ?? 'none',   // null = asked before locations were stored
                'status' => 'ok',
                'answer' => $answer['text'],
                'brand_mentioned' => $a['mentioned'],
                'brand_rank' => $a['rank'],
                'brand_cited' => $a['cited'],
                'brands' => $a['brands'],
                'sources' => $answer['sources'],
                'sentiment' => $a['mentioned'] ? (collect($a['brands'])->firstWhere('client', true)['sentiment'] ?? null) : null,
                'error' => null,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('AI prompt tracking failed', ['tenant' => $prompt->tenant_id, 'prompt' => $prompt->id, 'engine' => $engine, 'error' => $e->getMessage()]);
            AiPromptRun::updateOrCreate($key, ['tenant_id' => $prompt->tenant_id, 'model' => AiEngineClient::model($engine), 'status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 1000)]);

            return false;
        }
    }

    /** positive / neutral / negative for how the answer describes the brand; null when unavailable. */
    /**
     * Adds each named brand's tone ('positive', 'neutral', 'negative', or null when the
     * rating failed) with one Ollama call per answer. Brands that are not named get none.
     */
    public function withSentiment(string $text, array $brands): array
    {
        $names = collect($brands)->filter(fn ($b) => ($b['rank'] ?? null) !== null)->pluck('name')->all();
        $tones = $this->brandSentiments($text, $names);
        if (! $tones) {
            return $brands;
        }

        return array_map(fn ($b) => ($b['rank'] ?? null) !== null ? $b + ['sentiment' => $tones[$b['name']] ?? null] : $b, $brands);
    }

    /** @return array<string, ?string> tone per brand name; empty when sentiment is off */
    public function brandSentiments(string $text, array $names): array
    {
        if (! $names || config('services.ai_tracking.sentiment') !== 'ollama' || ! filled(config('services.ollama.host'))) {
            return [];
        }
        $reply = app(OllamaService::class)->chat(
            'You rate how an AI answer describes each listed brand. Reply with one line per brand, exactly "Brand: positive", "Brand: neutral" or "Brand: negative", using the brand names as given. '
            .'Use neutral when a brand is only listed, with no praise or criticism.',
            [['role' => 'user', 'content' => "Brands:\n- ".implode("\n- ", $names)."\n\nAnswer:\n".mb_substr($text, 0, 6000)]]
        );
        $out = [];
        foreach ($names as $n) {
            $out[$n] = preg_match('/'.preg_quote($n, '/').'\W{0,4}[:\-–]\s*\**\s*(positive|neutral|negative)/iu', $reply, $m) ? strtolower($m[1]) : null;
        }
        if (count($names) === 1 && $out[$names[0]] === null && preg_match('/\b(positive|neutral|negative)\b/i', $reply, $m)) {
            $out[$names[0]] = strtolower($m[1]);
        }

        return $out;
    }

    /**
     * Asks the client's top questions from more countries: copies the $top active questions with the most
     * search volume from $from (the home country) to each of $countries, as new active questions with the
     * same topic and volume. Questions that name a place, shop or currency of the home country (for
     * example "best honey in Saudi Arabia") are left out, since they make no sense from elsewhere.
     *
     * @return array<string, int> questions added per country
     */
    public function copyToCountries(int $tenantId, array $countries, int $top = 50, string $from = 'sa'): array
    {
        $signs = LocationCheck::SIGNS[$from] ?? null;
        $local = fn (string $q) => $signs && (preg_match($signs['place'], $q) || preg_match($signs['money'], $q));
        $source = AiTrackedPrompt::where('tenant_id', $tenantId)->where('active', true)->where('country', $from)
            ->orderByDesc('volume')->orderBy('id')->get()
            ->reject(fn ($p) => $local($p->prompt))->take($top);

        $added = [];
        foreach (array_unique(array_map('strtolower', $countries)) as $cc) {
            if (strlen($cc) !== 2 || $cc === $from) {
                continue;
            }
            $added[$cc] = 0;
            foreach ($source as $p) {
                $row = AiTrackedPrompt::firstOrCreate(
                    ['tenant_id' => $tenantId, 'prompt_hash' => $p->prompt_hash, 'country' => $cc],
                    ['prompt' => $p->prompt, 'topic' => $p->topic, 'volume' => $p->volume, 'source' => 'countries-'.Carbon::today()->format('Y-m'), 'active' => true]
                );
                $added[$cc] += $row->wasRecentlyCreated ? 1 : 0;
            }
        }

        return $added;
    }

    /**
     * Creates the profile if needed and copies the client's Semrush prompts in,
     * one per topic first (largest topics first), up to $limit active prompts.
     *
     * @return int prompts added
     */
    public function seedFromSemrush(int $tenantId, int $limit = 50): int
    {
        $report = SemrushReport::where('tenant_id', $tenantId)->where('is_client', true)->latest('report_month')->first();
        $profile = AiTrackingProfile::firstOrCreate(['tenant_id' => $tenantId], ['domain' => $report?->domain, 'engines' => array_keys(AiEngineClient::ENGINES)]);
        if (! $profile->domain && $report) {
            $profile->update(['domain' => $report->domain]);
        }
        if (! $report) {
            return 0;
        }

        $have = AiTrackedPrompt::where('tenant_id', $tenantId)->where('active', true)->count();
        $room = max(0, $limit - $have);
        $rows = collect($report->prompts ?? [])->filter(fn ($p) => filled($p['prompt'] ?? null))
            ->unique(fn ($p) => AiTrackedPrompt::hashOf($p['prompt']))
            ->sortByDesc(fn ($p) => (int) ($p['topic_volume'] ?? 0));
        // Spread across topics: the first prompt of every topic, then the rest.
        $firsts = $rows->unique(fn ($p) => $p['topic_name'] ?? $p['prompt']);
        $ordered = $firsts->concat($rows->diffKeys($firsts));

        $added = 0;
        foreach ($ordered as $p) {
            if ($added >= $room) {
                break;
            }
            $prompt = AiTrackedPrompt::firstOrCreate(
                ['tenant_id' => $tenantId, 'prompt_hash' => AiTrackedPrompt::hashOf($p['prompt']), 'country' => strlen($p['country'] ?? '') === 2 ? strtolower($p['country']) : null],
                ['prompt' => trim($p['prompt']), 'topic' => $p['topic_name'] ?? null, 'volume' => $p['topic_volume'] ?? null, 'source' => 'semrush', 'active' => true]
            );
            $added += $prompt->wasRecentlyCreated ? 1 : 0;
        }

        return $added;
    }
}
