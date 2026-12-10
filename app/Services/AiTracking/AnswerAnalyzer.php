<?php

namespace App\Services\AiTracking;

/**
 * Reads one AI answer: which tracked brands it names and in what order, and
 * whether each brand's own site is among the sources.
 */
class AnswerAnalyzer
{
    /**
     * @param  array<int, array{name: string, domain: ?string, aliases?: string[], client?: bool}>  $brands
     * @return array{mentioned: bool, rank: ?int, cited: bool, brands: array<int, array{name: string, client: bool, rank: ?int, cited: bool}>}
     */
    public function analyze(string $text, array $sources, array $brands): array
    {
        $found = [];
        foreach ($brands as $b) {
            $pos = $this->firstPosition($text, self::spellings($b));
            $cited = collect($sources)->contains(fn ($s) => self::linksTo((array) $s, $b['domain'] ?? null, $b['path'] ?? null));
            $found[] = ['name' => $b['name'], 'client' => (bool) ($b['client'] ?? false), 'pos' => $pos, 'cited' => $cited];
        }

        // Rank = order of first appearance among the tracked brands that are named.
        $named = collect($found)->filter(fn ($f) => $f['pos'] !== null)->sortBy('pos')->values();
        $out = collect($found)->map(function ($f) use ($named) {
            $i = $named->search(fn ($n) => $n['name'] === $f['name']);

            return ['name' => $f['name'], 'client' => $f['client'], 'rank' => $i === false ? null : $i + 1, 'cited' => $f['cited']];
        })->values()->all();
        $client = collect($out)->firstWhere('client', true);

        return [
            'mentioned' => $client && $client['rank'] !== null,
            'rank' => $client['rank'] ?? null,
            'cited' => (bool) ($client['cited'] ?? false),
            'brands' => $out,
        ];
    }

    /**
     * Does this source link to the brand's site? With a path (a brand page on a shared site such as marriott.com),
     * the link must also contain that path segment; a redirect link (Google's /goto) then cannot be checked, so it does not count.
     */
    public static function linksTo(array $source, ?string $domain, ?string $path = null): bool
    {
        $url = (string) ($source['url'] ?? '');
        $urlHost = (string) parse_url($url, PHP_URL_HOST);
        $host = (string) ($source['domain'] ?? '') ?: $urlHost;
        if (! $domain || $host === '' || ! self::sameSite($host, $domain)) {
            return false;
        }
        if (! $path) {
            return true;
        }

        return $urlHost !== '' && self::sameSite($urlHost, $domain)
            && str_contains(rtrim(strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH))), '/').'/', '/'.$path.'/');
    }

    /** Name, name without spaces or with hyphens, domain, domain stem and any extra aliases. */
    public static function spellings(array $brand): array
    {
        $name = trim($brand['name']);
        $list = [$name, str_replace(' ', '', $name), str_replace(' ', '-', $name)];
        // A brand page on a shared site (marriott.com): the site's name is not the brand's.
        if (! empty($brand['domain']) && empty($brand['path'])) {
            $d = preg_replace('/^www\./', '', strtolower($brand['domain']));
            $list[] = $d;
            $stem = explode('.', $d)[0];
            if (mb_strlen($stem) >= 5) {
                $list[] = $stem;
            }
        }
        foreach ($brand['aliases'] ?? [] as $a) {
            $list[] = trim($a);
        }

        return array_values(array_unique(array_filter($list, fn ($s) => mb_strlen($s) >= 3)));
    }

    private function firstPosition(string $text, array $spellings): ?int
    {
        $best = null;
        foreach ($spellings as $s) {
            if (preg_match(self::pattern($s), $text, $m, PREG_OFFSET_CAPTURE)) {
                $best = $best === null ? $m[0][1] : min($best, $m[0][1]);
            }
        }

        return $best;
    }

    /**
     * Latin spellings must stand alone as words. Arabic ones may carry an attached one- or two-letter prefix
     * (و ف ب ك ل: "وبالعلا") but must not sit inside a longer word: العلا is not العلاج, دبي is not أدبي.
     */
    public static function pattern(string $s): string
    {
        return preg_match('/^[\p{Latin}0-9 .\-&\']+$/u', $s)
            ? '/(?<![\p{L}\p{N}])'.preg_quote($s, '/').'(?![\p{L}\p{N}])/iu'
            : '/(?<![\p{L}\p{N}])(?:[وفبكل]{1,2})?'.preg_quote($s, '/').'(?![\p{L}\p{N}])/u';
    }

    public static function sameSite(string $host, string $domain): bool
    {
        $host = preg_replace('/^www\./', '', strtolower($host));
        $domain = preg_replace('/^www\./', '', strtolower($domain));

        return $host === $domain || str_ends_with($host, '.'.$domain);
    }
}
