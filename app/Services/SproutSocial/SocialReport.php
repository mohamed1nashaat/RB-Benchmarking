<?php

namespace App\Services\SproutSocial;

use App\Models\SproutPost;
use App\Models\SproutProfile;
use App\Models\SproutProfileDay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The client dashboard's Social tab: organic numbers for the client's linked Sprout Social profiles over a
 * period, against the same number of days just before it.
 */
class SocialReport
{
    public const NETWORKS = [
        'facebook' => 'Facebook',
        'fb_instagram_account' => 'Instagram',
        'twitter' => 'X',
        'linkedin_company' => 'LinkedIn page',
        'linkedin' => 'LinkedIn profile',
        'tiktok' => 'TikTok',
        'youtube' => 'YouTube',
        'pinterest' => 'Pinterest',
        'threads' => 'Threads',
    ];

    /** Numbers summed over the days of the period. */
    public const SUMS = ['net_follower_growth', 'impressions', 'impressions_paid', 'engagements', 'reactions', 'comments', 'shares', 'link_clicks', 'video_views', 'posts_sent'];

    public static function network(string $type): string
    {
        return self::NETWORKS[$type] ?? ucwords(str_replace('_', ' ', $type));
    }

    public static function forTenant(int $tenantId, string $from, string $to): array
    {
        $profiles = SproutProfile::where('tenant_id', $tenantId)->orderBy('network_type')->orderBy('name')->get();
        $ids = $profiles->pluck('customer_profile_id')->all();
        [$pFrom, $pTo] = self::previous($from, $to);
        $days = $ids ? SproutProfileDay::whereIn('customer_profile_id', $ids)->whereBetween('date', [$pFrom, $to])->orderBy('date')->get()
            ->map(fn ($d) => ['id' => (int) $d->customer_profile_id, 'date' => $d->date->toDateString()] + $d->only(array_merge(['followers'], self::SUMS)))->all() : [];
        $posts = $ids ? SproutPost::whereIn('customer_profile_id', $ids)->whereBetween('created_time', [$from.' 00:00:00', $to.' 23:59:59'])
            ->orderByDesc('engagements')->limit(200)->get()
            ->map(fn ($p) => ['id' => (int) $p->customer_profile_id, 'created' => $p->created_time->toIso8601String(), 'type' => $p->post_type, 'text' => $p->text, 'link' => $p->perma_link]
                + $p->only(['impressions', 'engagements', 'reactions', 'comments', 'shares', 'link_clicks', 'video_views']))->all() : [];

        return self::build([
            'profiles' => $profiles->map(fn ($p) => ['id' => (int) $p->customer_profile_id, 'network' => $p->network_type, 'name' => $p->name ?: $p->native_name, 'handle' => $p->native_name, 'link' => $p->link])->all(),
            'days' => $days,
            'posts' => $posts,
            'postCount' => $ids ? SproutPost::whereIn('customer_profile_id', $ids)->whereBetween('created_time', [$from.' 00:00:00', $to.' 23:59:59'])->count() : 0,
            'from' => $from,
            'to' => $to,
            'syncedAt' => optional($profiles->max('synced_at'))->toDateTimeString(),
        ]);
    }

    /** The same number of days just before from..to. @return array{0: string, 1: string} */
    public static function previous(string $from, string $to): array
    {
        $a = Carbon::parse($from);
        $n = $a->diffInDays(Carbon::parse($to)) + 1;

        return [$a->copy()->subDays($n)->toDateString(), $a->copy()->subDay()->toDateString()];
    }

    /** Pure: everything the tab shows, from stored rows. */
    public static function build(array $in): array
    {
        $from = $in['from'];
        $to = $in['to'];
        [$pFrom, $pTo] = self::previous($from, $to);
        $profiles = collect($in['profiles'] ?? [])->keyBy('id');
        $days = collect($in['days'] ?? []);
        $cur = $days->filter(fn ($d) => $d['date'] >= $from && $d['date'] <= $to);
        $prev = $days->filter(fn ($d) => $d['date'] >= $pFrom && $d['date'] <= $pTo);

        $kpis = self::totals($cur);
        $before = self::totals($prev);
        $change = fn ($k) => ($kpis[$k] ?? null) !== null && ($before[$k] ?? null) ? ($kpis[$k] - $before[$k]) / $before[$k] : null;

        $byProfile = $profiles->map(function ($p) use ($cur) {
            $t = self::totals($cur->where('id', $p['id']));

            return $p + ['label' => self::network($p['network'])] + $t;
        })->sortByDesc(fn ($p) => [$p['impressions'] ?? -1, $p['followers'] ?? -1])->values()->all();

        $byNetwork = collect($byProfile)->groupBy('network')->map(function ($g, $net) use ($cur) {
            return ['network' => $net, 'label' => self::network($net), 'profiles' => $g->count()] + self::totals($cur->whereIn('id', $g->pluck('id')->all()));
        })->sortByDesc(fn ($n) => $n['impressions'] ?? -1)->values()->all();

        $dates = collect();
        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to)); $d->addDay()) {
            $dates->push($d->toDateString());
        }
        $daily = $dates->map(fn ($date) => ['date' => $date] + collect(['impressions', 'engagements', 'net_follower_growth', 'video_views'])
            ->mapWithKeys(fn ($k) => [$k => self::sum($cur->where('date', $date), $k)])->all())->all();

        $posts = collect($in['posts'] ?? [])->map(fn ($p) => $p + [
            'network' => $profiles[$p['id']]['network'] ?? null,
            'label' => self::network($profiles[$p['id']]['network'] ?? ''),
            'profile' => $profiles[$p['id']]['name'] ?? null,
            'rate' => ($p['impressions'] ?? 0) > 0 && $p['engagements'] !== null ? $p['engagements'] / $p['impressions'] : null,
        ])->sortByDesc(fn ($p) => $p['engagements'] ?? -1)->values();

        return [
            'from' => $from,
            'to' => $to,
            'prevFrom' => $pFrom,
            'prevTo' => $pTo,
            'label' => Carbon::parse($from)->format('j M Y').' – '.Carbon::parse($to)->format('j M Y'),
            'prevLabel' => Carbon::parse($pFrom)->format('j M').' – '.Carbon::parse($pTo)->format('j M Y'),
            'profiles' => $profiles->count(),
            'hasData' => $cur->isNotEmpty(),
            'syncedAt' => $in['syncedAt'] ?? null,
            'kpis' => $kpis,
            'before' => $before,
            'change' => collect(['followers', 'net_follower_growth', 'impressions', 'engagements', 'rate', 'video_views', 'link_clicks', 'posts_sent'])->mapWithKeys(fn ($k) => [$k => $change($k)])->all(),
            'byNetwork' => $byNetwork,
            'byProfile' => $byProfile,
            'daily' => $daily,
            'topPosts' => $posts->take(10)->all(),
            'postCount' => $in['postCount'] ?? $posts->count(),   // the post list is capped; this is every post
            // X does not report impressions through Sprout; say so instead of showing a zero.
            'noImpressions' => collect($byProfile)->filter(fn ($p) => $p['impressions'] === null && $p['engagements'] !== null)->pluck('label')->unique()->values()->all(),
        ];
    }

    /** Sums over the days (null when no day has the number), followers at the end, engagement rate. */
    private static function totals(Collection $days): array
    {
        $t = collect(self::SUMS)->mapWithKeys(fn ($k) => [$k => self::sum($days, $k)])->all();
        // Followers: each profile's latest count in the period, added up.
        $last = $days->whereNotNull('followers')->sortBy('date')->groupBy('id')->map(fn ($g) => $g->last()['followers']);
        $t['followers'] = $last->isNotEmpty() ? (int) $last->sum() : null;
        // Engagement rate: engagements on profiles that report impressions, over those impressions.
        $withImp = $days->filter(fn ($d) => $d['impressions'] !== null);
        $imp = $withImp->sum('impressions');
        $t['rate'] = $imp > 0 ? $withImp->sum(fn ($d) => (int) ($d['engagements'] ?? 0)) / $imp : null;
        // Paid share: only days whose network splits paid from organic (Facebook, Instagram).
        $split = $days->filter(fn ($d) => ($d['impressions_paid'] ?? null) !== null && $d['impressions'] !== null);
        $t['paidShare'] = $imp > 0 && $split->isNotEmpty() ? $split->sum('impressions_paid') / $imp : null;

        return $t;
    }

    private static function sum(Collection $days, string $k): ?int
    {
        $v = $days->pluck($k)->filter(fn ($x) => $x !== null);

        return $v->isEmpty() ? null : (int) $v->sum();
    }
}
