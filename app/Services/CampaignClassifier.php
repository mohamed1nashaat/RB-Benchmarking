<?php

namespace App\Services;

use App\Models\AccountCategory;
use App\Models\AdAccount;
use App\Models\AdCampaign;

/**
 * Classifies campaigns the way an agency would read them.
 *
 * Google: normalises the channel type (API enum codes, names, or the "Google"
 * placeholder written by the metrics sync), then derives objective, funnel stage
 * and journey from the channel and the campaign name. A brand Search campaign is
 * bottom of funnel (people already looking for the brand), not awareness.
 *
 * All platforms: resolves the campaign Sub-Category to one of the account
 * category's own sub-categories (the options the dropdown offers).
 */
class CampaignClassifier
{
    /** Google Ads AdvertisingChannelType enum codes. */
    private const GOOGLE_CHANNEL_CODES = [
        2 => 'SEARCH', 3 => 'DISPLAY', 4 => 'SHOPPING', 5 => 'HOTEL', 6 => 'VIDEO',
        7 => 'MULTI_CHANNEL', 8 => 'LOCAL', 9 => 'SMART', 10 => 'PERFORMANCE_MAX',
        11 => 'LOCAL_SERVICES', 13 => 'TRAVEL', 14 => 'DEMAND_GEN',
    ];

    private static array $subCategoryCache = [];

    public static function googleChannel(mixed $raw, ?string $name = null): ?string
    {
        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            return self::GOOGLE_CHANNEL_CODES[(int) $raw] ?? null;
        }
        $raw = strtoupper(trim((string) $raw));
        if ($raw !== '' && $raw !== 'GOOGLE' && $raw !== 'UNKNOWN' && $raw !== 'UNSPECIFIED') {
            return $raw;
        }
        // Placeholder or missing: read it from the naming convention.
        $n = ' '.strtolower((string) $name).' ';

        return match (true) {
            (bool) preg_match('/p[\s_-]?max|performance[\s_-]?max/', $n) => 'PERFORMANCE_MAX',
            (bool) preg_match('/[\s_\-\[(](search|srch|sem)[\s_\-\])]/', $n) => 'SEARCH',
            (bool) preg_match('/demand[\s_-]?gen|discovery/', $n) => 'DEMAND_GEN',
            (bool) preg_match('/shopping/', $n) => 'SHOPPING',
            (bool) preg_match('/youtube|[\s_\-](video|yt)[\s_\-]/', $n) => 'VIDEO',
            (bool) preg_match('/[\s_\-](display|gdn)[\s_\-]/', $n) => 'DISPLAY',
            default => null,
        };
    }

    /** @return array{channel: ?string, objective: ?string, funnel_stage: ?string, user_journey: string} */
    public static function google(mixed $channelRaw, ?string $name, array $optimizationGoals = [], ?string $industry = null): array
    {
        $channel = self::googleChannel($channelRaw, $name);
        $objective = self::googleObjective($channel, (string) $name, $optimizationGoals, $industry);

        return [
            'channel' => $channel,
            'objective' => $objective,
            'funnel_stage' => self::googleFunnel($channel, (string) $name, $objective),
            'user_journey' => 'landing_page', // Google ads always send people to a site or app
        ];
    }

    /** Objectives the database (and benchmarks) use: awareness, leads, sales, calls, engagement. */
    public const STORED_OBJECTIVES = ['awareness', 'leads', 'sales', 'calls', 'engagement'];

    /**
     * Map a detailed objective onto the stored set, following the other platform syncs
     * (Facebook/TikTok store traffic and video views as awareness). Funnel stage keeps
     * the finer intent (traffic = MOF, brand Search = BOF).
     */
    public static function storedObjective(?string $objective, ?string $industry = null): ?string
    {
        $ecommerce = $industry && preg_match('/e_?commerce|retail|shop/i', $industry);

        return match ($objective) {
            null => null,
            'traffic', 'video_views', 'reach', 'link_clicks' => 'awareness',
            'conversions' => $ecommerce ? 'sales' : 'leads',
            'app_installs', 'app_events' => 'leads',
            'store_visits', 'catalog_sales' => 'sales',
            default => in_array($objective, self::STORED_OBJECTIVES, true) ? $objective : 'awareness',
        };
    }

    public static function googleObjective(?string $channel, string $name, array $goals = [], ?string $industry = null): ?string
    {
        return self::storedObjective(self::detailedGoogleObjective($channel, $name, $goals, $industry), $industry);
    }

    private static function detailedGoogleObjective(?string $channel, string $name, array $goals = [], ?string $industry = null): ?string
    {
        foreach ($goals as $goal) {
            $g = strtolower((string) $goal);
            if (str_contains($g, 'lead')) {
                return 'leads';
            }
            if (str_contains($g, 'purchase') || str_contains($g, 'sale')) {
                return 'sales';
            }
            if (str_contains($g, 'call')) {
                return 'calls';
            }
            if (str_contains($g, 'awareness') || str_contains($g, 'reach')) {
                return 'awareness';
            }
        }

        $n = ' '.preg_replace('/[_\-\[\]()|]+/', ' ', strtolower($name)).' ';
        $has = fn (string $re) => (bool) preg_match('/\b(?:'.$re.')\b/', $n);
        if ($has('leads?|lead gen|leadgen|form|signups?|registrations?')) {
            return 'leads';
        }
        if ($has('calls?|call ads')) {
            return 'calls';
        }
        if ($has('sales|purchases?|roas|orders?|checkout')) {
            return 'sales';
        }
        if ($has('conversions?|cpa')) {
            return 'conversions';
        }
        if ($has('app installs?|installs?|downloads?')) {
            return 'app_installs';
        }
        if ($has('traffic|visits?|clicks?|website traffic')) {
            return 'traffic';
        }
        if ($has('awareness|reach|impressions?')) {
            return 'awareness';
        }
        if ($has('views|video views')) {
            return 'video_views';
        }

        $ecommerce = $industry && preg_match('/e_?commerce|retail|shop/i', $industry);

        return match ($channel) {
            'SEARCH', 'SMART', 'LOCAL_SERVICES' => $ecommerce ? 'sales' : 'leads',
            'SHOPPING' => 'sales',
            'PERFORMANCE_MAX' => $ecommerce ? 'sales' : 'leads',
            'DISPLAY' => 'awareness',
            'VIDEO' => 'video_views',
            'DEMAND_GEN' => 'traffic',
            'LOCAL' => 'store_visits',
            'MULTI_CHANNEL' => 'app_installs',
            'HOTEL', 'TRAVEL' => 'sales',
            default => null,
        };
    }

    public static function googleFunnel(?string $channel, string $name, ?string $objective): ?string
    {
        $n = ' '.preg_replace('/[_\-\[\]()|]+/', ' ', strtolower($name)).' ';
        if (preg_match('/\b(remarketing|retargeting|rmkt|rlsa|cart abandon\w*)\b/', $n)) {
            return 'BOF';
        }
        if (in_array($channel, ['SEARCH', 'SHOPPING'], true)) {
            // Non-brand, competitor and product-brand searches are people still comparing (MOF);
            // check them before "brand", which on Search means our own branded keywords (BOF).
            if (preg_match('/\b(non ?brand(ed)?|generic|category|competitors?|competition|product ?brands?|other ?brands?)\b/', $n)) {
                return 'MOF';
            }
            if (preg_match('/\b(brand|branded|brand terms?)\b/', $n)) {
                return 'BOF';
            }
        }

        return AdCampaign::funnelStageFromName($name) ?? AdCampaign::funnelStageForObjective($objective);
    }

    /**
     * The advertiser's own campaign objective on Meta, Snapchat or TikTok, mapped to the
     * stored objective set and the funnel stage it implies. Covers current names
     * (OUTCOME_LEADS, OUTCOME_SALES, …) and legacy ones; unknown → null.
     *
     * @return array{objective: string, funnel: string}|null
     */
    public static function platformObjective(?string $platform, ?string $raw): ?array
    {
        $raw = strtoupper(trim((string) $raw));
        if ($raw === '') {
            return null;
        }
        $map = [
            // awareness / reach → TOF
            'OUTCOME_AWARENESS' => ['awareness', 'TOF'], 'REACH' => ['awareness', 'TOF'], 'BRAND_AWARENESS' => ['awareness', 'TOF'],
            'IMPRESSIONS' => ['awareness', 'TOF'], 'AWARENESS' => ['awareness', 'TOF'], 'PIXEL_REACH' => ['awareness', 'TOF'],
            'RF_REACH' => ['awareness', 'TOF'], 'STORY_OPENS' => ['awareness', 'TOF'],
            // engagement / video → TOF
            'OUTCOME_ENGAGEMENT' => ['engagement', 'TOF'], 'POST_ENGAGEMENT' => ['engagement', 'TOF'], 'PAGE_LIKES' => ['engagement', 'TOF'],
            'EVENT_RESPONSES' => ['engagement', 'TOF'], 'VIDEO_VIEWS' => ['engagement', 'TOF'], 'ENGAGEMENT' => ['engagement', 'TOF'],
            // Snapchat's "Awareness & Engagement" is bought for reach (R&F / CPM campaigns), not interactions.
            'AWARENESS_AND_ENGAGEMENT' => ['awareness', 'TOF'],
            // traffic → stored as awareness (as the other syncs do), but middle of funnel
            'OUTCOME_TRAFFIC' => ['awareness', 'MOF'], 'LINK_CLICKS' => ['awareness', 'MOF'], 'TRAFFIC' => ['awareness', 'MOF'],
            'DRIVE_TRAFFIC' => ['awareness', 'MOF'], 'WEB_VIEW' => ['awareness', 'MOF'],
            // leads → BOF
            'OUTCOME_LEADS' => ['leads', 'BOF'], 'LEAD_GENERATION' => ['leads', 'BOF'], 'LEADS' => ['leads', 'BOF'],
            'MESSAGES' => ['leads', 'BOF'], 'CONVERSIONS' => ['leads', 'BOF'],
            // sales → BOF
            'OUTCOME_SALES' => ['sales', 'BOF'], 'PURCHASES' => ['sales', 'BOF'], 'CATALOG_SALES' => ['sales', 'BOF'],
            'PRODUCT_CATALOG_SALES' => ['sales', 'BOF'], 'SALES' => ['sales', 'BOF'], 'WEB_CONVERSION' => ['sales', 'BOF'],
            'WEB_CONVERSIONS' => ['sales', 'BOF'], 'PIXEL_PURCHASE' => ['sales', 'BOF'], 'PRODUCT_SALES' => ['sales', 'BOF'],
            // apps → stored as leads (no app objective in the stored set)
            'OUTCOME_APP_PROMOTION' => ['leads', 'BOF'], 'APP_INSTALLS' => ['leads', 'BOF'], 'APP_INSTALL' => ['leads', 'BOF'],
            'APP_PROMOTION' => ['leads', 'BOF'],
            // calls
            'CALLS' => ['calls', 'BOF'], 'PHONE_CALLS' => ['calls', 'BOF'],
        ];
        if (! isset($map[$raw])) {
            return null;
        }

        return ['objective' => $map[$raw][0], 'funnel' => $map[$raw][1]];
    }

    /** The platform's raw objective as the syncs store it in campaign_config. */
    public static function rawPlatformObjective(?array $config): ?string
    {
        foreach (['facebook_objective', 'objective_type', 'tiktok_objective'] as $key) {
            if (! empty($config[$key])) {
                return (string) $config[$key];
            }
        }

        return null;
    }

    /** Sub-category options (display names) for an account category. */
    public static function subCategoriesFor(?string $category): array
    {
        if (! $category) {
            return [];
        }
        if (! array_key_exists($category, self::$subCategoryCache)) {
            $cat = AccountCategory::with('subCategories')->where('display_name', $category)->first();
            self::$subCategoryCache[$category] = $cat
                ? $cat->subCategories->where('is_active', '!=', false)->mapWithKeys(fn ($s) => [$s->display_name => (string) $s->name])->all()
                : [];
        }

        return self::$subCategoryCache[$category];
    }

    public static function flushCache(): void
    {
        self::$subCategoryCache = [];
    }

    /**
     * A valid Sub-Category for this campaign: keep a valid one, else match the
     * campaign name, else the account's own sub-category, else null (inherits
     * from the account in benchmarks).
     *
     * Returns false when the account has no category list, meaning "leave as is".
     */
    public static function resolveSubCategory(?string $current, ?string $campaignName, ?AdAccount $account): string|false|null
    {
        $options = self::subCategoriesFor($account?->category);
        if (! $options) {
            return false;
        }
        if ($current !== null && $current !== '' && array_key_exists($current, $options)) {
            return $current;
        }

        $name = ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $campaignName)).' ';
        foreach ($options as $display => $slug) {
            $phrase = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($display)));
            $slugPhrase = trim(str_replace('_', ' ', mb_strtolower($slug)));
            foreach (array_filter([$phrase, $slugPhrase]) as $p) {
                if (mb_strlen($p) > 3 && str_contains($name, ' '.$p.' ')) {
                    return $display;
                }
            }
        }

        $accountSub = (string) ($account->sub_industry ?? '');
        foreach ($options as $display => $slug) {
            if ($accountSub !== '' && (strcasecmp($slug, $accountSub) === 0 || strcasecmp($display, $accountSub) === 0)) {
                return $display;
            }
        }

        return null;
    }
}
