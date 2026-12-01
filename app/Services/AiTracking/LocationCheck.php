<?php

namespace App\Services\AiTracking;

use App\Models\AiPromptRun;
use Illuminate\Support\Carbon;

/**
 * Did the AI really answer from the country we asked from? Two kinds of evidence per source:
 *  - set: the country the request actually carried ('none' when the source took none; null on answers stored before 23 Nov 2026), and
 *  - seen: signs in the answer itself — links to that country's sites, its currency, its cities and shops.
 */
class LocationCheck
{
    /** Local signs per country: site endings, currency, places and shops. */
    public const SIGNS = [
        'sa' => ['tld' => '/\.sa$/', 'money' => '/ريال|ر\.س|\bSAR\b|riyal/iu', 'place' => '/السعودي|المملكة|الرياض|جدة|الدمام|مكة|المدينة المنورة|أبها|الطائف|Saudi|KSA|Riyadh|Jeddah|Dammam|Makkah|Mecca|صيدليات النهدي|النهدي|Nahdi|صيدلية الدواء|Al-?Dawaa|بنده|Panda|التميمي|Tamimi|الدانوب|Danube|العثيم|Othaim|noon\.com|Salla/iu'],
        'ae' => ['tld' => '/\.ae$/', 'money' => '/درهم|AED|dirham/iu', 'place' => '/الإمارات|دبي|أبوظبي|الشارقة|UAE|Dubai|Abu Dhabi|Sharjah|Carrefour UAE|Lulu/iu'],
        'kw' => ['tld' => '/\.kw$/', 'money' => '/دينار كويتي|KWD/iu', 'place' => '/الكويت|Kuwait/iu'],
        'eg' => ['tld' => '/\.eg$/', 'money' => '/جنيه|EGP/iu', 'place' => '/مصر|القاهرة|الإسكندرية|Egypt|Cairo|Alexandria/iu'],
        'qa' => ['tld' => '/\.qa$/', 'money' => '/ريال قطري|QAR/iu', 'place' => '/قطر|الدوحة|Qatar|Doha/iu'],
        'jo' => ['tld' => '/\.jo$/', 'money' => '/دينار أردني|دينار اردني|JOD/iu', 'place' => '/الأردن|الاردن|عمّان|عمان|Jordan|Amman/iu'],
    ];

    /** @return array<int, array{engine: string, label: string, method: string, answers: int, set: ?float, sites: ?float, money: ?float, places: ?float}> */
    public static function forTenant(int $tenantId, string $country = 'sa', int $days = 30): array
    {
        $s = self::SIGNS[$country] ?? null;
        $runs = AiPromptRun::where('ai_prompt_runs.tenant_id', $tenantId)->where('ai_prompt_runs.status', 'ok')
            ->where('ai_prompt_runs.run_on', '>=', Carbon::today()->subDays($days))
            ->join('ai_tracked_prompts', 'ai_tracked_prompts.id', '=', 'ai_prompt_runs.ai_tracked_prompt_id')
            ->where('ai_tracked_prompts.country', $country)
            ->get(['ai_prompt_runs.engine', 'ai_prompt_runs.location', 'ai_prompt_runs.answer', 'ai_prompt_runs.sources']);

        return collect(AiEngineClient::ENGINES)->keys()->map(function ($e) use ($runs, $s, $country) {
            $g = $runs->where('engine', $e)->filter(fn ($r) => trim((string) $r->answer) !== '');
            $n = $g->count();
            $tagged = $g->whereNotNull('location');
            $share = fn ($fn) => $n && $s ? $g->filter($fn)->count() / $n : null;

            return [
                'engine' => $e,
                'label' => AiEngineClient::label($e),
                'method' => AiEngineClient::locationMethod($e),
                'answers' => $n,
                'set' => $tagged->count() ? $tagged->where('location', $country)->count() / $tagged->count() : null,
                'sites' => $share(fn ($r) => collect($r->sources)->contains(fn ($x) => preg_match($s['tld'], (string) ($x['domain'] ?? '')))),
                'money' => $share(fn ($r) => preg_match($s['money'], (string) $r->answer)),
                'places' => $share(fn ($r) => preg_match($s['place'], (string) $r->answer)),
            ];
        })->filter(fn ($r) => $r['answers'] > 0)->values()->all();
    }
}
