<?php

namespace App\Services;

use App\Models\AdAccount;

/**
 * Asks Google what state an ad account is really in, so "access denied" flags
 * resolve themselves instead of waiting for someone to click "Reset to Active":
 *   reachable and enabled         → active
 *   closed / cancelled in Google  → canceled (not an access problem)
 *   suspended                     → inactive
 *   permission still denied       → stays permission_denied (with the date it started)
 */
class GoogleAdsAccessChecker
{
    public function __construct(private GoogleAdsInsightsService $api) {}

    /** @return array{status: string, reason: string} */
    public function check(AdAccount $account): array
    {
        $integration = $account->integration;
        if (! $integration || $integration->platform !== 'google') {
            return ['status' => $account->status, 'reason' => 'not a Google account'];
        }
        $token = $this->api->accessToken($integration);
        $developerToken = config('services.google_ads.developer_token');
        if (! $token || ! $developerToken) {
            return ['status' => $account->status, 'reason' => 'no valid Google token'];
        }
        $cfg = (array) ($account->account_config ?? []);
        $customer = str_replace('-', '', (string) ($cfg['customer_id'] ?? $account->external_account_id));
        $login = isset($cfg['parent_manager_id']) ? str_replace('-', '', (string) $cfg['parent_manager_id']) : null;
        $headers = array_filter(['Authorization' => "Bearer {$token}", 'developer-token' => $developerToken, 'login-customer-id' => $login]);

        try {
            $rows = $this->api->search($customer, $headers, 'SELECT customer.id, customer.status FROM customer LIMIT 1');
            $status = strtoupper((string) ($rows[0]['customer']['status'] ?? 'ENABLED'));

            return match ($status) {
                'CANCELED', 'CLOSED' => ['status' => 'canceled', 'reason' => 'account is closed in Google Ads'],
                'SUSPENDED' => ['status' => 'inactive', 'reason' => 'account is suspended in Google Ads'],
                default => ['status' => 'active', 'reason' => 'access works'],
            };
        } catch (\Throwable $e) {
            $m = $e->getMessage();

            return match (true) {
                str_contains($m, 'CUSTOMER_NOT_ENABLED') || str_contains($m, 'not yet enabled or has been deactivated') => ['status' => 'canceled', 'reason' => 'account is cancelled or deactivated in Google Ads'],
                str_contains($m, 'PERMISSION_DENIED') || str_contains($m, "doesn't have permission") || str_contains($m, 'not have permission') => ['status' => 'permission_denied', 'reason' => 'the connected login no longer has access'],
                default => ['status' => $account->status, 'reason' => 'check failed: '.mb_substr($m, 0, 120)],
            };
        }
    }

    /** Check and save; returns the result with the previous status. */
    public function recheck(AdAccount $account): array
    {
        $result = $this->check($account);
        $cfg = (array) ($account->account_config ?? []);
        $cfg['access_checked_at'] = now()->toIso8601String();
        $cfg['access_check_reason'] = $result['reason'];
        if ($result['status'] === 'permission_denied') {
            $cfg['access_denied_since'] ??= now()->toIso8601String();
        } else {
            unset($cfg['access_denied_since']);
        }
        $previous = $account->status;
        $account->forceFill(['status' => $result['status'], 'account_config' => $cfg])->save();

        return $result + ['previous' => $previous];
    }

    public static function dueForCheck(AdAccount $account, int $hours = 24): bool
    {
        $at = data_get($account->account_config, 'access_checked_at');

        return ! $at || now()->diffInHours(\Carbon\Carbon::parse($at)) >= $hours;
    }
}
