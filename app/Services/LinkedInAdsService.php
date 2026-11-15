<?php

namespace App\Services;
use App\Models\Scopes\TenantScope;

use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\AdMetric;
use App\Models\Integration;
use App\Services\CurrencyConversionService;
use App\Services\IndustryDetector;
use App\Traits\RefreshesOAuthToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class LinkedInAdsService
{
    use RefreshesOAuthToken;

    protected CurrencyConversionService $currencyService;
    protected IndustryDetector $industryDetector;

    private const API_BASE_URL = 'https://api.linkedin.com/v2';
    private const API_ANALYTICS_URL = 'https://api.linkedin.com/rest';
    private const OAUTH_URL = 'https://www.linkedin.com/oauth/v2/authorization';
    private const TOKEN_URL = 'https://www.linkedin.com/oauth/v2/accessToken';
    private const REDIRECT_URI = 'https://rb-benchmarks.redbananas.com/api/linkedin/oauth/callback';

    protected function getPlatformName(): string
    {
        return 'LinkedIn';
    }

    public function refreshAccessToken(string $refreshToken): ?array
    {
        try {
            $response = Http::asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => config('services.linkedin.client_id'),
                'client_secret' => config('services.linkedin.client_secret'),
            ]);

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'access_token' => $data['access_token'],
                    'refresh_token' => $data['refresh_token'] ?? $refreshToken,
                    'expires_in' => $data['expires_in'] ?? 5184000, // 60 days default
                ];
            }

            Log::error('LinkedIn token refresh HTTP failed', [
                'status' => $response->status(),
            ]);
            return null;
        } catch (\Exception $e) {
            Log::error('LinkedIn token refresh error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    public function __construct(CurrencyConversionService $currencyService, IndustryDetector $industryDetector)
    {
        $this->currencyService = $currencyService;
        $this->industryDetector = $industryDetector;
    }

    /**
     * Generate LinkedIn OAuth authorization URL
     */
    public function getAuthorizationUrl(string $state): string
    {
        $clientId = config('services.linkedin.client_id');
        if (empty($clientId)) {
            throw new \Exception('LinkedIn Client ID not configured. Please set LINKEDIN_CLIENT_ID in your environment.');
        }

        $params = http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'state' => $state,
            'scope' => 'r_ads,r_ads_reporting,r_organization_social'
        ]);

        return self::OAUTH_URL . '?' . $params;
    }

    /**
     * Exchange authorization code for access token
     */
    public function exchangeCodeForToken(string $code): array
    {
        $clientId = config('services.linkedin.client_id');
        $clientSecret = config('services.linkedin.client_secret');

        if (empty($clientId) || empty($clientSecret)) {
            throw new \Exception('LinkedIn credentials not configured.');
        }

        $response = Http::asForm()->post(self::TOKEN_URL, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::REDIRECT_URI,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ]);

        if (!$response->successful()) {
            Log::error('LinkedIn token exchange failed', [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
            throw new \Exception('Failed to exchange code for token: ' . $response->body());
        }

        return $response->json();
    }

    /**
     * Verify that the Marketing Developer Platform has been approved
     * and that required ad scopes are accessible
     */
    public function verifyMarketingAccess(string $accessToken): array
    {
        try {
            // Make a lightweight API call to check if Marketing Developer Platform is approved
            // This endpoint requires Marketing Platform approval
            // Note: Using simple search without status filter to avoid parameter errors
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $accessToken,
                'Content-Type' => 'application/json',
                'X-Restli-Protocol-Version' => '2.0.0'
            ])->get(self::API_BASE_URL . '/adAccountsV2', [
                'q' => 'search'
            ]);

            $status = $response->status();
            $body = $response->body();

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message' => 'Marketing Developer Platform access verified successfully.',
                    'accounts_accessible' => true
                ];
            }

            // Handle specific error cases
            if ($status === 403) {
                Log::warning('LinkedIn Marketing Developer Platform not approved', [
                    'status' => $status,
                    'body' => $body
                ]);

                return [
                    'success' => false,
                    'error' => 'marketing_platform_not_approved',
                    'message' => 'LinkedIn Marketing Developer Platform approval required. Please apply for Marketing Developer Platform access at https://www.linkedin.com/developers/apps and ensure the r_ads, r_ads_reporting, and r_organization_social scopes are approved.',
                    'accounts_accessible' => false
                ];
            }

            if ($status === 401) {
                Log::warning('LinkedIn access token expired or invalid', [
                    'status' => $status,
                    'body' => $body
                ]);

                return [
                    'success' => false,
                    'error' => 'token_expired',
                    'message' => 'LinkedIn access token has expired or is invalid. Please reconnect your LinkedIn integration.',
                    'accounts_accessible' => false
                ];
            }

            // Generic error
            Log::error('LinkedIn verification failed with unexpected status', [
                'status' => $status,
                'body' => $body
            ]);

            return [
                'success' => false,
                'error' => 'verification_failed',
                'message' => "LinkedIn API returned status {$status}. Please check your integration settings.",
                'accounts_accessible' => false
            ];

        } catch (\Exception $e) {
            Log::error('LinkedIn Marketing Platform verification error', [
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'error' => 'exception',
                'message' => 'Failed to verify Marketing Developer Platform access: ' . $e->getMessage(),
                'accounts_accessible' => false
            ];
        }
    }

    /**
     * Get ad accounts from LinkedIn Ads API
     */
    public function getAdAccounts(Integration $integration): array
    {
        $credentials = $integration->getCredentials();
        $accessToken = $credentials['access_token'] ?? null;

        if (!$accessToken) {
            throw new \Exception('No access token available for LinkedIn integration');
        }

        try {
            $allAccounts = [];
            $start = 0;
            $count = 100;

            do {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $accessToken,
                    'Content-Type' => 'application/json',
                    'X-Restli-Protocol-Version' => '2.0.0'
                ])->get(self::API_BASE_URL . '/adAccountsV2', [
                    'q' => 'search',
                    'start' => $start,
                    'count' => $count
                ]);

                if (!$response->successful()) {
                    $status = $response->status();
                    $body = $response->body();

                    Log::error('LinkedIn ad accounts fetch failed', [
                        'status' => $status,
                        'body' => $body
                    ]);

                    if ($status === 403) {
                        throw new \Exception('LinkedIn Marketing Developer Platform approval required. Please ensure your LinkedIn app has Marketing Platform access and the required scopes (r_ads, r_ads_reporting, r_organization_social) are approved. Apply at: https://www.linkedin.com/developers/apps');
                    }

                    if ($status === 401) {
                        throw new \Exception('LinkedIn access token has expired or is invalid. Please reconnect your LinkedIn integration.');
                    }

                    throw new \Exception("Failed to fetch LinkedIn ad accounts: HTTP {$status}");
                }

                $data = $response->json();
                $elements = $data['elements'] ?? [];
                $allAccounts = array_merge($allAccounts, $elements);
                $start += $count;
                $total = $data['paging']['total'] ?? count($elements);
            } while ($start < $total);

            return $allAccounts;

        } catch (\Exception $e) {
            Log::error('LinkedIn ad accounts error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Sync LinkedIn ad accounts to database
     */
    public function syncAdAccounts(Integration $integration): array
    {
        $linkedinAccounts = $this->getAdAccounts($integration);
        $syncedAccounts = [];

        foreach ($linkedinAccounts as $account) {
            // Check if account already exists to preserve manually set industry
            $existingAccount = AdAccount::withoutGlobalScope(TenantScope::class)->where([
                'integration_id' => $integration->id,
                'external_account_id' => (string) $account['id']
            ])->first();

            $accountData = [
                'tenant_id' => AdAccount::syncTenantId($integration->id, (string) $account['id'], $integration->tenant_id),
                'account_name' => $account['name'] ?? 'LinkedIn Account',
                'currency' => $account['currency'] ?? 'USD',
                'status' => 'active',
                'account_config' => [
                    'platform' => 'linkedin',
                    'account_type' => $account['type'] ?? 'BUSINESS',
                    'currency' => $account['currency'] ?? 'USD',
                ]
            ];

            // Only set industry on NEW accounts, don't overwrite existing values
            if (!$existingAccount) {
                $accountData['industry'] = $this->industryDetector->detectIndustry($account['name'] ?? '');
            }

            // Match on integration_id + external_account_id to align with the
            // database unique constraint (ad_accounts_integration_id_external_account_id_unique).
            $adAccount = AdAccount::withoutGlobalScope(TenantScope::class)->updateOrCreate(
                [
                    'integration_id' => $integration->id,
                    'external_account_id' => (string) $account['id']
                ],
                $accountData
            );

            $syncedAccounts[] = $adAccount;
        }

        return $syncedAccounts;
    }

    /**
     * Get Ad Sets (LinkedIn Campaigns) for a LinkedIn ad account
     * LinkedIn hierarchy: Campaign Groups > Campaigns (ad sets) > Creatives (ads)
     */
    public function getAdSets(Integration $integration, AdAccount $adAccount): array
    {
        $credentials = $integration->getCredentials();
        $accessToken = $credentials['access_token'] ?? null;

        if (!$accessToken) {
            throw new \Exception('No access token available for LinkedIn integration');
        }

        try {
            $url = self::API_BASE_URL . '/adCampaignsV2';
            $allCampaigns = [];
            $start = 0;
            $count = 500;

            do {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $accessToken,
                    'X-Restli-Protocol-Version' => '2.0.0'
                ])->get($url, [
                    'q' => 'search',
                    'start' => $start,
                    'count' => $count
                ]);

                if (!$response->successful()) {
                    throw new \Exception("Failed to fetch LinkedIn ad sets: HTTP {$response->status()}");
                }

                $data = $response->json();
                $elements = $data['elements'] ?? [];
                $allCampaigns = array_merge($allCampaigns, $elements);
                $start += $count;
                $total = $data['paging']['total'] ?? count($elements);
            } while ($start < $total);

            // Filter by account
            $accountUrn = 'urn:li:sponsoredAccount:' . $adAccount->external_account_id;
            $filtered = array_filter($allCampaigns, fn($c) => ($c['account'] ?? '') === $accountUrn);

            Log::info('LinkedIn ad sets fetched', [
                'account_id' => $adAccount->external_account_id,
                'count' => count($filtered)
            ]);

            return array_values($filtered);
        } catch (\Exception $e) {
            Log::error('LinkedIn ad sets error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Get Campaign Groups for a LinkedIn ad account
     */
    public function getCampaignGroupsData(Integration $integration, AdAccount $adAccount): array
    {
        $credentials = $integration->getCredentials();
        $accessToken = $credentials['access_token'] ?? null;

        if (!$accessToken) {
            throw new \Exception('No access token available for LinkedIn integration');
        }

        try {
            $url = self::API_ANALYTICS_URL . '/adAccounts/' . $adAccount->external_account_id . '/adCampaignGroups';
            $allGroups = [];
            $start = 0;
            $count = 500;

            do {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $accessToken,
                    'LinkedIn-Version' => '202607',
                    'X-Restli-Protocol-Version' => '2.0.0'
                ])->get($url, [
                    'q' => 'search',
                    'start' => $start,
                    'count' => $count
                ]);

                if (!$response->successful()) {
                    throw new \Exception("Failed to fetch LinkedIn campaign groups: HTTP {$response->status()}");
                }

                $data = $response->json();
                $elements = $data['elements'] ?? [];
                $allGroups = array_merge($allGroups, $elements);
                $start += $count;
                $total = $data['paging']['total'] ?? count($elements);
            } while ($start < $total);

            Log::info('LinkedIn campaign groups fetched', [
                'account_id' => $adAccount->external_account_id,
                'count' => count($allGroups)
            ]);

            return $allGroups;
        } catch (\Exception $e) {
            Log::error('LinkedIn campaign groups error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Get Creatives (ads) for a LinkedIn ad account
     */
    public function getCreativesData(Integration $integration, AdAccount $adAccount): array
    {
        $credentials = $integration->getCredentials();
        $accessToken = $credentials['access_token'] ?? null;

        if (!$accessToken) {
            throw new \Exception('No access token available for LinkedIn integration');
        }

        try {
            // First get ad sets for this account
            $adSets = $this->getAdSets($integration, $adAccount);
            $adSetUrns = array_map(fn($c) => 'urn:li:sponsoredCampaign:' . $c['id'], $adSets);

            // Fetch all creatives with pagination
            $url = self::API_BASE_URL . '/adCreativesV2';
            $allCreatives = [];
            $start = 0;
            $count = 500;

            do {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $accessToken,
                    'X-Restli-Protocol-Version' => '2.0.0'
                ])->get($url, [
                    'q' => 'search',
                    'start' => $start,
                    'count' => $count
                ]);

                if (!$response->successful()) {
                    throw new \Exception("Failed to fetch LinkedIn creatives: HTTP {$response->status()}");
                }

                $data = $response->json();
                $elements = $data['elements'] ?? [];
                $allCreatives = array_merge($allCreatives, $elements);
                $start += $count;
                $total = $data['paging']['total'] ?? count($elements);
            } while ($start < $total);

            // Filter by ad sets belonging to this account
            $filtered = array_filter($allCreatives, fn($c) => in_array($c['campaign'] ?? '', $adSetUrns));

            Log::info('LinkedIn creatives fetched', [
                'account_id' => $adAccount->external_account_id,
                'total' => count($allCreatives),
                'filtered' => count($filtered)
            ]);

            return array_values($filtered);
        } catch (\Exception $e) {
            Log::error('LinkedIn creatives error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Legacy method - now syncs Ad Sets (LinkedIn Campaigns)
     */
    public function getCampaigns(Integration $integration, AdAccount $adAccount): array
    {
        return $this->getAdSets($integration, $adAccount);
    }

    /**
     * Sync LinkedIn Ad Sets (Campaigns) to database - DEFAULT
     */
    public function syncCampaigns(Integration $integration, AdAccount $adAccount): array
    {
        $adSets = $this->getAdSets($integration, $adAccount);
        $synced = [];
        $categoryMapper = app(CategoryMapper::class);

        foreach ($adSets as $adSet) {
            $objective = $this->mapLinkedInObjective($adSet['objective'] ?? 'WEBSITE_VISITS');
            $status = $this->mapLinkedInStatus($adSet['status'] ?? 'ACTIVE');
            $name = $adSet['name'] ?? 'LinkedIn Ad Set';
            $detectedCategory = $categoryMapper->detectCategory($name, $adAccount->industry);

            $data = [
                'tenant_id' => $adAccount->tenant_id,
                'ad_account_id' => $adAccount->id,
                'external_campaign_id' => (string) $adSet['id'],
                'name' => $name,
                'objective' => $objective,
                'status' => $status,
                'channel_type' => 'LinkedIn',
                'sub_industry' => $detectedCategory,
                'category' => $detectedCategory,
                'inherit_category_from_account' => $detectedCategory ? false : true,
                'funnel_stage' => AdCampaign::funnelStageForObjective($objective),
                'user_journey' => 'landing_page',
                'has_pixel_data' => false,
                'linkedin_level' => 'ad_set',
            ];

            $synced[] = AdCampaign::updateOrCreate(
                [
                    'ad_account_id' => $adAccount->id,
                    'external_campaign_id' => (string) $adSet['id']
                ],
                $data
            );
        }

        return $synced;
    }

    /**
     * Sync LinkedIn Campaign Groups to database
     */
    public function syncCampaignGroups(Integration $integration, AdAccount $adAccount): array
    {
        $groups = $this->getCampaignGroupsData($integration, $adAccount);
        $synced = [];
        $categoryMapper = app(CategoryMapper::class);

        foreach ($groups as $group) {
            $status = $this->mapLinkedInStatus($group['status'] ?? 'ACTIVE');
            $name = $group['name'] ?? 'LinkedIn Campaign Group';
            $detectedCategory = $categoryMapper->detectCategory($name, $adAccount->industry);

            $data = [
                'tenant_id' => $adAccount->tenant_id,
                'ad_account_id' => $adAccount->id,
                'external_campaign_id' => (string) $group['id'],
                'name' => $name,
                'objective' => 'awareness',
                'status' => $status,
                'channel_type' => 'LinkedIn',
                'sub_industry' => $detectedCategory,
                'category' => $detectedCategory,
                'inherit_category_from_account' => $detectedCategory ? false : true,
                'funnel_stage' => 'TOF',
                'user_journey' => 'landing_page',
                'has_pixel_data' => false,
                'linkedin_level' => 'campaign_group',
            ];

            $synced[] = AdCampaign::updateOrCreate(
                [
                    'ad_account_id' => $adAccount->id,
                    'external_campaign_id' => (string) $group['id']
                ],
                $data
            );
        }

        return $synced;
    }

    /**
     * Sync LinkedIn Creatives (ads) to ad_creatives database table
     */
    public function syncCreatives(Integration $integration, AdAccount $adAccount): array
    {
        $creatives = $this->getCreativesData($integration, $adAccount);
        $synced = [];

        // Build campaign lookup map
        $campaignMap = AdCampaign::where('ad_account_id', $adAccount->id)
            ->where('linkedin_level', 'ad_set')
            ->pluck('id', 'external_campaign_id')
            ->toArray();

        // Build campaign name map for better creative naming
        $campaignNameMap = AdCampaign::where('ad_account_id', $adAccount->id)
            ->where('linkedin_level', 'ad_set')
            ->pluck('name', 'external_campaign_id')
            ->toArray();

        foreach ($creatives as $creative) {
            $status = $this->mapLinkedInStatus($creative['intendedStatus'] ?? $creative['status'] ?? 'ACTIVE');
            $creativeId = $creative['id'] ?? 'unknown';
            $rawName = $creative['name'] ?? null;

            // Extract campaign URN and map to internal campaign ID
            $campaignUrn = $creative['campaign'] ?? null;
            $externalCampaignId = null;
            $adCampaignId = null;
            $campaignName = null;
            if ($campaignUrn && str_starts_with($campaignUrn, 'urn:li:sponsoredCampaign:')) {
                $externalCampaignId = str_replace('urn:li:sponsoredCampaign:', '', $campaignUrn);
                $adCampaignId = $campaignMap[$externalCampaignId] ?? null;
                $campaignName = $campaignNameMap[$externalCampaignId] ?? null;
            }

            // Improve naming: use campaign name + creative ID when name is generic or missing
            if ($rawName && !str_starts_with($rawName, 'LinkedIn Ad #')) {
                $name = $rawName;
            } elseif ($campaignName) {
                $name = $campaignName . ' | Creative #' . $creativeId;
            } else {
                $name = 'LinkedIn Ad #' . $creativeId;
            }

            // Try to fetch thumbnail from content reference
            $thumbnailUrl = null;
            $imageUrl = null;
            $videoUrl = null;
            $contentReference = $creative['content'] ?? $creative['variables'] ?? null;
            if (!empty($contentReference)) {
                // LinkedIn creatives reference content via URN; store reference for potential future enrichment
                $thumbnailUrl = $this->resolveLinkedInThumbnail($integration, $contentReference);
            }

            $synced[] = \App\Models\AdCreative::updateOrCreate(
                [
                    'platform' => 'linkedin',
                    'external_creative_id' => (string) $creative['id'],
                ],
                [
                    'tenant_id' => $adAccount->tenant_id,
                    'ad_account_id' => $adAccount->id,
                    'ad_campaign_id' => $adCampaignId,
                    'name' => $name,
                    'thumbnail_url' => $thumbnailUrl,
                    'image_url' => $imageUrl,
                    'video_url' => $videoUrl,
                    'status' => $status,
                    'metadata' => [
                        'external_campaign_id' => $externalCampaignId,
                        'campaign_urn' => $campaignUrn,
                        'content_reference' => $contentReference,
                        'creative_type' => $creative['type'] ?? null,
                        'review_status' => $creative['review'] ?? null,
                    ],
                ]
            );
        }

        return $synced;
    }

    /**
     * Attempt to resolve a LinkedIn creative thumbnail from content reference.
     * Returns null if unable to resolve (requires additional API permissions).
     */
    private function resolveLinkedInThumbnail(Integration $integration, mixed $contentReference): ?string
    {
        $credentials = $integration->getCredentials();
        $accessToken = $credentials['access_token'] ?? null;
        if (!$accessToken) {
            return null;
        }

        try {
            // Content can be a URN string or an array with URN keys
            $urn = is_string($contentReference) ? $contentReference : ($contentReference['content'] ?? null);
            if (!$urn || !str_starts_with((string) $urn, 'urn:li:')) {
                return null;
            }

            // Try to fetch the content/dsc thumbnail via LinkedIn API
            // Note: This endpoint may require additional permissions
            $accountId = $integration->app_config['account_id'] ?? null;
            if (!$accountId) {
                return null;
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $accessToken,
                'LinkedIn-Version' => '202607',
                'X-Restli-Protocol-Version' => '2.0.0',
            ])->get(self::API_BASE_URL . '/adDirectSponsoredContents', [
                'q' => 'account',
                'account' => 'urn:li:sponsoredAccount:' . $accountId,
            ]);

            if ($response->successful()) {
                $elements = $response->json()['elements'] ?? [];
                foreach ($elements as $element) {
                    $elementUrn = $element['content'] ?? $element['id'] ?? null;
                    if ($elementUrn === $urn) {
                        return $element['thumbnail'] ?? $element['thumbnailUrl'] ?? null;
                    }
                }
            }
        } catch (\Exception $e) {
            Log::warning('LinkedIn thumbnail resolve failed', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Get campaign performance metrics
     * @param string $granularity 'DAILY' for daily breakdown, 'ALL' for total (faster)
     */
    public function getCampaignMetrics(Integration $integration, AdCampaign $campaign, string $startDate, string $endDate, string $granularity = 'DAILY'): array
    {
        $credentials = $integration->getCredentials();
        $accessToken = $credentials['access_token'] ?? null;

        if (!$accessToken) {
            throw new \Exception('No access token available for LinkedIn integration');
        }

        try {
            // Determine pivot based on linkedin_level
            $linkedinLevel = $campaign->linkedin_level ?? 'ad_set';
            switch ($linkedinLevel) {
                case 'campaign_group':
                    $pivot = 'CAMPAIGN_GROUP';
                    $filter = 'campaignGroups=List(urn%3Ali%3AsponsoredCampaignGroup%3A' . $campaign->external_campaign_id . ')';
                    break;
                case 'creative':
                    $pivot = 'CREATIVE';
                    $filter = 'creatives=List(urn%3Ali%3AsponsoredCreative%3A' . $campaign->external_campaign_id . ')';
                    break;
                case 'ad_set':
                default:
                    $pivot = 'CAMPAIGN';
                    $filter = 'campaigns=List(urn%3Ali%3AsponsoredCampaign%3A' . $campaign->external_campaign_id . ')';
                    break;
            }

            // Build URL with proper LinkedIn API v2025 format
            $url = self::API_ANALYTICS_URL . '/adAnalytics?q=analytics&pivot=' . $pivot . '&timeGranularity=' . $granularity;

            // Build date range parameter
            $startYear = (int) Carbon::parse($startDate)->format('Y');
            $startMonth = (int) Carbon::parse($startDate)->format('n');
            $startDay = (int) Carbon::parse($startDate)->format('j');
            // LinkedIn dateRange end is exclusive — add 1 day so a single-day query covers that day
            $endDateCarbon = Carbon::parse($endDate)->addDay();
            $endYear = (int) $endDateCarbon->format('Y');
            $endMonth = (int) $endDateCarbon->format('n');
            $endDay = (int) $endDateCarbon->format('j');

            $url .= '&dateRange=(start:(year:' . $startYear . ',month:' . $startMonth . ',day:' . $startDay . ')';
            $url .= ',end:(year:' . $endYear . ',month:' . $endMonth . ',day:' . $endDay . '))';

            // Add filter based on level
            $url .= '&' . $filter;

            // Add metrics fields (dateRange is required for daily granularity to get the date of each metric)
            $url .= '&fields=impressions,clicks,costInLocalCurrency,externalWebsiteConversions,oneClickLeads,videoViews,dateRange';

            Log::info('LinkedIn API Request', ['url' => $url, 'campaign_id' => $campaign->external_campaign_id]);

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $accessToken,
                'LinkedIn-Version' => '202607',
                'X-Restli-Protocol-Version' => '2.0.0'
            ])->get($url);

            if (!$response->successful()) {
                $status = $response->status();
                Log::error('LinkedIn metrics fetch failed', [
                    'campaign_id' => $campaign->external_campaign_id,
                    'status' => $status,
                    'body' => $response->body()
                ]);
                if ($status === 401 || $status === 403) {
                    throw new \Exception("LinkedIn auth error ({$status}) for campaign {$campaign->external_campaign_id} — token may be expired");
                }
                return [];
            }

            $data = $response->json();
            $elements = $data['elements'] ?? [];

            if (empty($elements)) {
                Log::info('LinkedIn API returned empty elements', ['campaign_id' => $campaign->external_campaign_id, 'date' => $startDate]);
            } else {
                Log::info('LinkedIn API returned metrics', ['campaign_id' => $campaign->external_campaign_id, 'count' => count($elements)]);
            }

            return $elements;

        } catch (\Exception $e) {
            Log::error('LinkedIn metrics error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Get campaign TOTAL metrics (ALL granularity) - much faster for verification
     * Returns a single aggregated metric for the entire date range
     */
    public function getCampaignTotalMetrics(Integration $integration, AdCampaign $campaign, string $startDate, string $endDate): array
    {
        return $this->getCampaignMetrics($integration, $campaign, $startDate, $endDate, 'ALL');
    }

    /**
     * Sync campaign metrics to database
     */
    public function syncCampaignMetrics(Integration $integration, AdCampaign $campaign, string $date): int
    {
        $startDate = $date;
        $endDate = $date;

        $metricsData = $this->getCampaignMetrics($integration, $campaign, $startDate, $endDate);

        if (empty($metricsData)) {
            return 0;
        }

        Log::info('Processing LinkedIn metrics', ['campaign_id' => $campaign->id, 'metrics_count' => count($metricsData)]);

        foreach ($metricsData as $metrics) {
            // LinkedIn returns cost in local currency (USD for most accounts)
            // Store in ORIGINAL currency - conversion to SAR happens at display layer
            $spendOriginal = $metrics['costInLocalCurrency'] ?? 0;

            // Generate checksum for deduplication
            $checksum = hash('sha256', "linkedin_{$campaign->ad_account_id}_{$campaign->id}_{$date}");

            $metricData = [
                'tenant_id' => $campaign->tenant_id,
                'date' => $date,
                'platform' => 'linkedin',
                'ad_account_id' => $campaign->ad_account_id,
                'ad_campaign_id' => $campaign->id,
                'objective' => $campaign->objective,
                'funnel_stage' => $campaign->funnel_stage,
                'user_journey' => $campaign->user_journey,
                'has_pixel_data' => $campaign->has_pixel_data,
                'spend' => $spendOriginal,
                'impressions' => $metrics['impressions'] ?? 0,
                'clicks' => $metrics['clicks'] ?? 0,
                'conversions' => $metrics['externalWebsiteConversions'] ?? 0,
                'leads' => $metrics['oneClickLeads'] ?? 0,
                'revenue' => 0, // LinkedIn doesn't provide revenue data directly
                'purchases' => 0,
                'calls' => 0,
                'sessions' => 0, // LinkedIn doesn't provide session data
                'atc' => 0,
                'reach' => 0, // LinkedIn doesn't provide reach in basic metrics
                'video_views' => (int) ($metrics['videoViews'] ?? 0), // 2-second views, 50% on screen
                'checksum' => $checksum,
            ];

            Log::info('Saving LinkedIn metric', ['campaign_id' => $campaign->id, 'spend' => $spendOriginal, 'impressions' => $metrics['impressions'] ?? 0]);

            $metric = AdMetric::updateOrCreate(
                [
                    'date' => $date,
                    'platform' => 'linkedin',
                    'ad_account_id' => $campaign->ad_account_id,
                    'ad_campaign_id' => $campaign->id,
                ],
                $metricData
            );

            Log::info('LinkedIn metric saved', ['metric_id' => $metric->id, 'campaign_id' => $campaign->id]);
        }

        Log::info('LinkedIn metrics sync completed for campaign', ['campaign_id' => $campaign->id, 'total_metrics' => count($metricsData)]);

        return count($metricsData);
    }

    /**
     * Save metrics directly from API response (used by backfill to avoid redundant API calls)
     */
    public function saveMetricsFromApiResponse(Integration $integration, AdCampaign $campaign, array $metricsData, string $date): void
    {
        if (empty($metricsData)) {
            return;
        }

        // LinkedIn returns cost in local currency (USD for most accounts)
        // Store in ORIGINAL currency - conversion to SAR happens at display layer
        $spendOriginal = $metricsData['costInLocalCurrency'] ?? 0;

        // Generate checksum for deduplication
        $checksum = hash('sha256', "linkedin_{$campaign->ad_account_id}_{$campaign->id}_{$date}");

        $metricData = [
            'tenant_id' => $campaign->tenant_id,
            'date' => $date,
            'platform' => 'linkedin',
            'ad_account_id' => $campaign->ad_account_id,
            'ad_campaign_id' => $campaign->id,
            'objective' => $campaign->objective,
            'funnel_stage' => $campaign->funnel_stage,
            'user_journey' => $campaign->user_journey,
            'has_pixel_data' => $campaign->has_pixel_data,
            'spend' => $spendOriginal,
            'impressions' => $metricsData['impressions'] ?? 0,
            'clicks' => $metricsData['clicks'] ?? 0,
            'conversions' => $metricsData['externalWebsiteConversions'] ?? 0,
            'leads' => $metricsData['oneClickLeads'] ?? 0,
            'revenue' => 0, // LinkedIn doesn't provide revenue data directly
            'purchases' => 0,
            'calls' => 0,
            'sessions' => 0, // LinkedIn doesn't provide session data
            'atc' => 0,
            'reach' => 0, // LinkedIn doesn't provide reach in basic metrics
            'video_views' => (int) ($metricsData['videoViews'] ?? 0), // 2-second views, 50% on screen
            'checksum' => $checksum,
        ];

        $metric = AdMetric::updateOrCreate(
            [
                'date' => $date,
                'platform' => 'linkedin',
                'ad_account_id' => $campaign->ad_account_id,
                'ad_campaign_id' => $campaign->id,
            ],
            $metricData
        );

        Log::info('LinkedIn metric saved from backfill', [
            'metric_id' => $metric->id,
            'campaign_id' => $campaign->id,
            'date' => $date,
            'spend' => $spendOriginal,
            'impressions' => $metricsData['impressions'] ?? 0
        ]);
    }

    /**
     * Map LinkedIn objective to our standard objectives
     * Valid values: 'awareness', 'leads', 'sales', 'calls', 'engagement'
     */
    private function mapLinkedInObjective(string $linkedinObjective): string
    {
        $objectiveMap = [
            'WEBSITE_VISITS' => 'leads',
            'ENGAGEMENT' => 'awareness', // Map engagement to awareness (valid enum value)
            'VIDEO_VIEWS' => 'awareness',
            'LEAD_GENERATION' => 'leads',
            'WEBSITE_CONVERSIONS' => 'sales',
            'JOB_APPLICANTS' => 'leads',
            'BRAND_AWARENESS' => 'awareness'
        ];

        return $objectiveMap[$linkedinObjective] ?? 'awareness';
    }

    /**
     * Map LinkedIn campaign status to our standard status values
     * Valid values: 'active', 'paused', 'archived'
     */
    private function mapLinkedInStatus(string $linkedinStatus): string
    {
        $statusMap = [
            'ACTIVE' => 'active',
            'PAUSED' => 'paused',
            'ARCHIVED' => 'archived',
            'COMPLETED' => 'archived',
            'CANCELED' => 'archived',
            'DRAFT' => 'paused',
            'REMOVED' => 'archived',
        ];

        $normalizedStatus = strtoupper($linkedinStatus);
        return $statusMap[$normalizedStatus] ?? 'active';
    }

    /**
     * Test LinkedIn API connection
     */
    public function testConnection(Integration $integration): bool
    {
        try {
            $this->getAdAccounts($integration);
            return true;
        } catch (\Exception $e) {
            Log::error('LinkedIn connection test failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Fetch total lifetime spend for an ad account directly from LinkedIn API.
     * Returns spend in the account's original currency.
     */
    public function fetchAccountTotalSpend(AdAccount $account): ?float
    {
        try {
            $integration = $account->integration;
            if (!$integration) {
                Log::warning('LinkedIn fetchAccountTotalSpend: no integration', ['account_id' => $account->id]);
                return null;
            }

            $accessToken = $this->ensureValidToken($integration);
            if (!$accessToken) {
                Log::warning('LinkedIn fetchAccountTotalSpend: no valid token', ['account_id' => $account->id]);
                return null;
            }

            $campaigns = $this->getCampaigns($integration, $account);
            if (empty($campaigns)) {
                return 0.0;
            }

            $startDate = '2000-01-01';
            $endDate = now()->format('Y-m-d');
            $totalSpend = 0.0;

            foreach ($campaigns as $campaignData) {
                $campaign = new AdCampaign([
                    'ad_account_id' => $account->id,
                    'external_campaign_id' => $campaignData['id'],
                    'name' => $campaignData['name'] ?? 'Unknown',
                    'status' => $campaignData['status'] ?? 'active',
                    'objective' => $campaignData['objective'] ?? 'awareness',
                ]);

                $metrics = $this->getCampaignTotalMetrics($integration, $campaign, $startDate, $endDate);
                foreach ($metrics as $metric) {
                    $totalSpend += (float) ($metric['costInLocalCurrency'] ?? 0);
                }
            }

            Log::info('LinkedIn fetchAccountTotalSpend success', [
                'account_id' => $account->id,
                'spend' => $totalSpend,
                'campaigns' => count($campaigns),
            ]);

            return $totalSpend;
        } catch (\Exception $e) {
            Log::error('LinkedIn fetchAccountTotalSpend error', [
                'account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
}