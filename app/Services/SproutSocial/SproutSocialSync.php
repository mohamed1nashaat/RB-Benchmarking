<?php

namespace App\Services\SproutSocial;

use App\Models\SproutPost;
use App\Models\SproutProfile;
use App\Models\SproutProfileDay;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Pulls organic social analytics from the Sprout Social Public API (v1):
 * the agency's profiles and groups, each profile's daily numbers, and every post with its lifetime numbers.
 */
class SproutSocialSync
{
    /** Sprout metric name => our column, for the daily profile numbers. */
    public const PROFILE_METRICS = [
        'lifetime_snapshot.followers_count' => 'followers',
        'net_follower_growth' => 'net_follower_growth',
        'impressions' => 'impressions',
        'impressions_organic' => 'impressions_organic',   // Facebook and Instagram only
        'impressions_paid' => 'impressions_paid',         // boosts and ads; Facebook and Instagram only
        'engagements' => 'engagements',
        'reactions' => 'reactions',
        'comments_count' => 'comments',
        'shares_count' => 'shares',
        'post_link_clicks' => 'link_clicks',
        'video_views' => 'video_views',
        'posts_sent_count' => 'posts_sent',
    ];

    /** Sprout metric name => our column, for each post (lifetime totals). */
    public const POST_METRICS = [
        'lifetime.impressions' => 'impressions',
        'lifetime.engagements' => 'engagements',
        'lifetime.reactions' => 'reactions',
        'lifetime.comments_count' => 'comments',
        'lifetime.shares_count' => 'shares',
        'lifetime.post_link_clicks' => 'link_clicks',
        'lifetime.video_views' => 'video_views',
    ];

    /** Sprout's "All Accounts" style groups hold every profile, so they never decide which client a profile belongs to. */
    public const ALL_GROUP_NAMES = ['all accounts'];

    public static function configured(): bool
    {
        return filled(config('services.sprout.token'));
    }

    private function http(): PendingRequest
    {
        if (! self::configured()) {
            throw new RuntimeException('Sprout Social is not configured: set SPROUT_SOCIAL_API_TOKEN in .env.');
        }

        return Http::baseUrl(rtrim((string) config('services.sprout.base_url'), '/'))
            ->withToken((string) config('services.sprout.token'))
            ->acceptJson()->timeout(90)
            // Sprout answers 429 when the per-minute limit is hit: wait and try again.
            ->retry(4, fn (int $attempt) => $attempt * 15000, fn ($e) => $e instanceof RequestException && ($e->response->status() === 429 || $e->response->status() >= 500), false);
    }

    public function customerId(): int
    {
        if ($id = config('services.sprout.customer_id')) {
            return (int) $id;
        }

        return (int) Cache::remember('sprout.customer_id', now()->addDay(), function () {
            $id = $this->http()->get('/metadata/client')->throw()->json('data.0.customer_id');
            if (! $id) {
                throw new RuntimeException('Sprout Social returned no customer for this token.');
            }

            return $id;
        });
    }

    /** @return array<int, array{group_id: int, name: string}> */
    public function groups(): array
    {
        return $this->http()->get('/'.$this->customerId().'/metadata/customer/groups')->throw()->json('data') ?? [];
    }

    /**
     * Stores every profile the token can see. The client a profile belongs to is kept; a new profile is linked
     * to a client when its Sprout group is already linked to that client.
     *
     * @return int profiles stored
     */
    public function syncProfiles(): int
    {
        $rows = $this->http()->get('/'.$this->customerId().'/metadata/customer')->throw()->json('data') ?? [];
        $allGroups = collect($this->groups())->filter(fn ($g) => in_array(mb_strtolower(trim($g['name'] ?? '')), self::ALL_GROUP_NAMES, true))->pluck('group_id')->all();
        $known = SproutProfile::whereNotNull('tenant_id')->get(['group_ids', 'tenant_id']);

        foreach ($rows as $r) {
            $groups = array_values(array_diff(array_map('intval', $r['groups'] ?? []), $allGroups));
            $profile = SproutProfile::firstOrNew(['customer_profile_id' => (int) $r['customer_profile_id']]);
            $profile->fill([
                'network_type' => (string) ($r['network_type'] ?? 'unknown'),
                'name' => $r['name'] ?? null,
                'native_name' => $r['native_name'] ?? null,
                'link' => $r['link'] ?? null,
                'group_ids' => $groups,
            ]);
            if (! $profile->tenant_id && $groups) {
                $profile->tenant_id = $known->first(fn ($k) => array_intersect($groups, $k->group_ids ?? []))?->tenant_id;
            }
            $profile->save();
        }

        return count($rows);
    }

    /**
     * Daily numbers for the given profiles (all stored profiles when empty), from $from to $to.
     * Sprout takes at most one year per request, so longer ranges are asked in yearly slices.
     *
     * @return int days stored
     */
    public function syncDays(string $from, string $to, array $profileIds = []): int
    {
        $ids = $profileIds ?: SproutProfile::pluck('customer_profile_id')->all();
        $stored = 0;
        foreach (array_chunk($ids, 25) as $chunk) {
            foreach (self::slices($from, $to, 364) as [$a, $b]) {
                $page = 1;
                do {
                    $res = $this->http()->post('/'.$this->customerId().'/analytics/profiles', [
                        'filters' => ['customer_profile_id.eq('.implode(', ', $chunk).')', "reporting_period.in({$a}...{$b})"],
                        'metrics' => array_keys(self::PROFILE_METRICS),
                        'page' => $page,
                    ])->throw()->json();
                    foreach ($res['data'] ?? [] as $row) {
                        $this->storeDay($row);
                        $stored++;
                    }
                    $pages = (int) ($res['paging']['total_pages'] ?? 1);
                } while ($page++ < $pages);
            }
        }
        SproutProfile::whereIn('customer_profile_id', $ids)->update(['synced_at' => now()]);

        return $stored;
    }

    private function storeDay(array $row): void
    {
        $d = $row['dimensions'] ?? [];
        $date = $d['reporting_period.by(day)'] ?? null;
        if (! $date || empty($d['customer_profile_id'])) {
            return;
        }
        $m = $row['metrics'] ?? [];
        $values = [];
        foreach (self::PROFILE_METRICS as $key => $col) {
            $values[$col] = isset($m[$key]) && is_numeric($m[$key]) ? (int) $m[$key] : null;
        }
        SproutProfileDay::updateOrCreate(['customer_profile_id' => (int) $d['customer_profile_id'], 'date' => substr($date, 0, 10)], $values);
    }

    /**
     * Posts published from $from to $to by the given profiles (all stored profiles when empty), with their
     * lifetime numbers as of now; posts already stored get their numbers updated.
     *
     * @return int posts stored
     */
    public function syncPosts(string $from, string $to, array $profileIds = []): int
    {
        $ids = $profileIds ?: SproutProfile::pluck('customer_profile_id')->all();
        $stored = 0;
        foreach (array_chunk($ids, 25) as $chunk) {
            foreach (self::slices($from, $to, 90) as [$a, $b]) {
                $page = 1;
                do {
                    $res = $this->http()->post('/'.$this->customerId().'/analytics/posts', [
                        'filters' => ['customer_profile_id.eq('.implode(', ', $chunk).')', "created_time.in({$a}T00:00:00..{$b}T23:59:59)"],
                        'fields' => ['guid', 'created_time', 'perma_link', 'text', 'post_type', 'customer_profile_id'],
                        'metrics' => array_keys(self::POST_METRICS),
                        'limit' => 100,
                        'page' => $page,
                    ])->throw()->json();
                    foreach ($res['data'] ?? [] as $row) {
                        $stored += $this->storePost($row) ? 1 : 0;
                    }
                    $pages = (int) ($res['paging']['total_pages'] ?? 1);
                } while ($page++ < $pages);
            }
        }

        return $stored;
    }

    private function storePost(array $row): bool
    {
        if (empty($row['guid']) || empty($row['customer_profile_id']) || empty($row['created_time'])) {
            return false;
        }
        $m = $row['metrics'] ?? [];
        $values = [
            'customer_profile_id' => (int) $row['customer_profile_id'],
            'created_time' => Carbon::parse($row['created_time'])->utc(),
            'post_type' => $row['post_type'] ?? null,
            'text' => isset($row['text']) ? mb_substr((string) $row['text'], 0, 5000) : null,
            'perma_link' => isset($row['perma_link']) ? mb_substr((string) $row['perma_link'], 0, 1000) : null,
        ];
        foreach (self::POST_METRICS as $key => $col) {
            $values[$col] = isset($m[$key]) && is_numeric($m[$key]) ? (int) $m[$key] : null;
        }
        SproutPost::updateOrCreate(['guid' => mb_substr((string) $row['guid'], 0, 191)], $values);

        return true;
    }

    /** Splits from..to into consecutive slices of at most $days days. @return array<int, array{0: string, 1: string}> */
    public static function slices(string $from, string $to, int $days): array
    {
        $a = Carbon::parse(min($from, $to));
        $end = Carbon::parse(max($from, $to));
        $out = [];
        while ($a->lte($end)) {
            $b = $a->copy()->addDays($days - 1)->min($end);
            $out[] = [$a->toDateString(), $b->toDateString()];
            $a = $b->copy()->addDay();
        }

        return $out;
    }
}
