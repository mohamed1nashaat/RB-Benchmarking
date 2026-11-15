<?php

namespace App\Models;

use App\Services\CampaignClassifier;

use App\Events\CampaignCreated;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;
use App\Models\SubIndustry;

class AdCampaign extends Model
{
    use HasFactory, BelongsToTenant;
    public const OBJECTIVE_FUNNEL_MAP = [
        'awareness'     => 'TOF',
        'reach'         => 'TOF',
        'video_views'   => 'TOF',
        'engagement'    => 'TOF',
        'page_likes'    => 'TOF',
        'traffic'       => 'MOF',
        'link_clicks'   => 'MOF',
        'store_visits'  => 'MOF',
        'leads'         => 'BOF',
        'sales'         => 'BOF',
        'calls'         => 'BOF',
        'conversions'   => 'BOF',
        'catalog_sales' => 'BOF',
        'app_installs'  => 'BOF',
        'app_events'    => 'BOF',
    ];

    public const NAME_FUNNEL_KEYWORDS = [
        'BOF' => [
            'leads', 'lead gen', 'lead generation', 'leadgen', 'signups', 'signup',
            'sales', 'conversions', 'conversion', 'install', 'download',
            'action', 'cpa', 'bof', 'purchase', 'checkout', 'calls',
        ],
        'MOF' => [
            'traffic', 'visits', 'content views', 'product views',
            'landing page views', 'clicks', 'cpc', 'mof',
        ],
        'TOF' => [
            'awareness', 'reach', 'impressions', 'brand', 'branding',
            'tof', 'video views',
        ],
    ];

    public static function funnelStageForObjective(?string $objective): ?string
    {
        if ($objective === null) {
            return null;
        }
        return self::OBJECTIVE_FUNNEL_MAP[$objective] ?? null;
    }

    public static function funnelStageFromName(?string $name): ?string
    {
        if (!$name) {
            return null;
        }

        $nameLower = strtolower($name);
        $scores = [];

        foreach (self::NAME_FUNNEL_KEYWORDS as $stage => $keywords) {
            $score = 0;
            foreach ($keywords as $keyword) {
                if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/', $nameLower)) {
                    $score += 10;
                }
            }
            if ($score > 0) {
                $scores[$stage] = $score;
            }
        }

        if (empty($scores)) {
            return null;
        }

        arsort($scores);
        return array_key_first($scores);
    }

    protected $fillable = [
        'tenant_id',
        'ad_account_id',
        'external_campaign_id',
        'name',
        'objective',
        'sub_industry',
        'sub_industry_id',
        'category',
        'sub_category',
        'inherit_category_from_account',
        'channel_type',
        'linkedin_level',
        'google_level',
        'funnel_stage',
        'user_journey',
        'has_pixel_data',
        'target_segment',
        'age_group',
        'geo_targeting',
        'messaging_tone',
        'status',
        'google_sheet_id',
        'google_sheet_url',
        'sheet_mapping',
        'sheets_integration_enabled',
        'last_sheet_sync',
        'pixel_config',
        'conversion_tracking_enabled',
        'conversion_pixel_id',
        'campaign_config',
        'manual_fields',
    ];

    protected $casts = [
        'has_pixel_data' => 'boolean',
        'inherit_category_from_account' => 'boolean',
        'sheets_integration_enabled' => 'boolean',
        'conversion_tracking_enabled' => 'boolean',
        'sheet_mapping' => 'array',
        'pixel_config' => 'array',
        'campaign_config' => 'array',
        'manual_fields' => 'array',
        'last_sheet_sync' => 'datetime',
    ];

    protected static function booted()
    {
        // Fire event when a new campaign is created (skip for auto-created placeholders)
        static::created(function (AdCampaign $campaign) {
            if ($campaign->status === 'archived' && !$campaign->channel_type) {
                return;
            }
            // Load relationships needed for sheet creation
            $campaign->load('adAccount.integration');
            event(new CampaignCreated($campaign));
        });

        static::saving(function (AdCampaign $campaign) {
            $locked = (array) ($campaign->manual_fields ?? []);

            // Fields a person set by hand are never overwritten by a platform sync.
            if (!$campaign->allowManualEdit && $campaign->exists) {
                foreach ($locked as $field) {
                    if (in_array($field, self::CLASSIFICATION_FIELDS, true) && $campaign->isDirty($field)) {
                        $campaign->{$field} = $campaign->getOriginal($field);
                    }
                }
            }

            $isGoogle = $campaign->platformName() === 'google';

            // Funnel: Google uses channel-aware rules (brand Search = BOF); other platforms
            // use name keywords first, then the objective, then keep what is there.
            if (!in_array('funnel_stage', $locked, true)
                && ($campaign->isDirty('objective') || $campaign->isDirty('name') || $campaign->isDirty('channel_type') || $campaign->isDirty('campaign_config') || !$campaign->funnel_stage)) {
                $platformObjective = $isGoogle ? null : CampaignClassifier::platformObjective($campaign->platformName(), CampaignClassifier::rawPlatformObjective((array) $campaign->campaign_config));
                $campaign->funnel_stage = $isGoogle
                    ? (CampaignClassifier::googleFunnel(CampaignClassifier::googleChannel($campaign->channel_type, $campaign->name), (string) $campaign->name, $campaign->objective) ?? $campaign->funnel_stage)
                    // The advertiser's own objective on the platform is the clearest signal; then the name, then our objective.
                    : ($platformObjective['funnel'] ?? self::funnelStageFromName($campaign->name) ?? self::funnelStageForObjective($campaign->objective) ?? $campaign->funnel_stage);
            }

            // Sub-Category must be one of the account category's own sub-categories.
            if (!in_array('sub_industry', $locked, true)
                && (!$campaign->exists || $campaign->isDirty('sub_industry') || $campaign->isDirty('name'))) {
                $resolved = CampaignClassifier::resolveSubCategory($campaign->sub_industry, $campaign->name, $campaign->adAccount);
                if ($resolved !== false) {
                    $campaign->sub_industry = $resolved;
                }
            }
        });
    }

    /** Fields that hold a person's classification of a campaign. */
    public const CLASSIFICATION_FIELDS = ['objective', 'funnel_stage', 'sub_industry', 'user_journey', 'target_segment', 'age_group', 'geo_targeting', 'messaging_tone', 'has_pixel_data'];

    /** Set to true for an edit made by a person (lets it change locked fields). */
    public bool $allowManualEdit = false;

    /** Save a person's edit of one classification field and lock it against syncs. */
    public function setManually(string $field, mixed $value): void
    {
        $locked = (array) ($this->manual_fields ?? []);
        $empty = $value === null || $value === '';
        $locked = $empty ? array_values(array_diff($locked, [$field])) : array_values(array_unique([...$locked, $field]));
        $this->allowManualEdit = true;
        $this->forceFill([$field => $empty ? null : $value, 'manual_fields' => $locked ?: null])->save();
        $this->allowManualEdit = false;
    }

    public function platformName(): ?string
    {
        return $this->adAccount?->integration?->platform;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class);
    }

    public function adMetrics(): HasMany
    {
        return $this->hasMany(AdMetric::class);
    }

    public function subIndustry(): BelongsTo
    {
        return $this->belongsTo(SubIndustry::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function scopeForObjective(Builder $query, string $objective): Builder
    {
        return $query->where('objective', $objective);
    }

    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('ad_account_id', $accountId);
    }
    
    public function scopeForFunnelStage(Builder $query, string $funnelStage): Builder
    {
        return $query->where('funnel_stage', $funnelStage);
    }
    
    public function scopeForUserJourney(Builder $query, string $userJourney): Builder
    {
        return $query->where('user_journey', $userJourney);
    }
    
    public function scopeForSubIndustry(Builder $query, string $subIndustry): Builder
    {
        return $query->where('sub_industry', $subIndustry);
    }
    
    public function scopeWithPixelData(Builder $query): Builder
    {
        return $query->where('has_pixel_data', true);
    }
    
    public function scopeWithoutPixelData(Builder $query): Builder
    {
        return $query->where('has_pixel_data', false);
    }

    public function scopeForCategory(Builder $query, string $category): Builder
    {
        return $query->where('category', $category);
    }

    public function scopeForChannelType(Builder $query, string $channelType): Builder
    {
        return $query->where('channel_type', $channelType);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Get the effective category for this campaign.
     * Returns the campaign's category if set and not inheriting from account,
     * otherwise returns the account's category.
     *
     * @return string|null
     */
    public function getEffectiveCategory(): ?string
    {
        if (!$this->inherit_category_from_account && $this->category) {
            return $this->category;
        }

        return $this->adAccount?->category;
    }

    /**
     * Get the effective industry for this campaign from the ad account.
     *
     * @return string|null
     */
    public function getEffectiveIndustry(): ?string
    {
        return $this->adAccount?->industry;
    }

    public function getPlatform(): string
    {
        return $this->adAccount->integration->platform;
    }

    public function getMetricsForDateRange(string $startDate, string $endDate)
    {
        return $this->adMetrics()
            ->whereBetween('date', [$startDate, $endDate])
            ->get();
    }

    /**
     * Get aggregated metrics for a date range
     * Note: Values are in the account's currency (not converted)
     *
     * @param string $startDate
     * @param string $endDate
     * @param bool $convertToSAR Whether to convert spend/revenue to SAR
     * @return array
     */
    public function getAggregatedMetrics(string $startDate, string $endDate, bool $convertToSAR = false): array
    {
        $metrics = $this->adMetrics()
            ->whereBetween('date', [$startDate, $endDate])
            ->selectRaw('
                SUM(spend) as total_spend,
                SUM(impressions) as total_impressions,
                SUM(reach) as total_reach,
                SUM(clicks) as total_clicks,
                SUM(video_views) as total_video_views,
                SUM(conversions) as total_conversions,
                SUM(revenue) as total_revenue,
                SUM(purchases) as total_purchases,
                SUM(leads) as total_leads,
                SUM(calls) as total_calls,
                SUM(sessions) as total_sessions,
                SUM(atc) as total_atc
            ')
            ->first();

        if (!$metrics) {
            return [];
        }

        $result = $metrics->toArray();

        // Optionally convert to SAR
        if ($convertToSAR && $this->adAccount) {
            $currencyService = app(\App\Services\CurrencyConversionService::class);
            $currency = $this->adAccount->currency ?? 'USD';

            $result['total_spend'] = $currencyService->convertToSAR((float) $result['total_spend'], $currency);
            $result['total_revenue'] = $currencyService->convertToSAR((float) $result['total_revenue'], $currency);
            $result['currency'] = 'SAR';
        } else {
            $result['currency'] = $this->adAccount->currency ?? 'USD';
        }

        return $result;
    }
}
