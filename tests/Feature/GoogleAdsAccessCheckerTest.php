<?php

namespace Tests\Feature;

use App\Models\AdAccount;
use App\Models\Integration;
use App\Models\Tenant;
use App\Services\GoogleAdsAccessChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleAdsAccessCheckerTest extends TestCase
{
    use RefreshDatabase;

    private function account(): AdAccount
    {
        config(['services.google_ads.developer_token' => 'dev']);
        $int = Integration::factory()->create(['platform' => 'google', 'app_config' => ['access_token' => 'tok', 'refresh_token' => 'r', 'expires_at' => time() + 3600]]);

        return AdAccount::withoutGlobalScopes()->create([
            'integration_id' => $int->id, 'tenant_id' => Tenant::factory()->create()->id, 'external_account_id' => '1234567890',
            'account_name' => 'Client', 'currency' => 'SAR', 'status' => 'permission_denied',
        ]);
    }

    public function test_closed_accounts_become_canceled_not_access_denied(): void
    {
        $a = $this->account();
        Http::fake(['googleads.googleapis.com/*' => Http::response(['error' => ['message' => 'x', 'details' => [['errors' => [['message' => 'The customer account can\'t be accessed because it is not yet enabled or has been deactivated. CUSTOMER_NOT_ENABLED']]]]]], 403)]);
        $r = app(GoogleAdsAccessChecker::class)->recheck($a);
        $this->assertSame('canceled', $r['status']);
        $this->assertSame('canceled', $a->fresh()->status);
        $this->assertNotNull(data_get($a->fresh()->account_config, 'access_checked_at'));
    }

    public function test_restored_access_reactivates_the_account(): void
    {
        $a = $this->account();
        Http::fake(['googleads.googleapis.com/*' => Http::response(['results' => [['customer' => ['id' => '1234567890', 'status' => 'ENABLED']]]])]);
        $this->assertSame('active', app(GoogleAdsAccessChecker::class)->recheck($a)['status']);
        $this->assertFalse(GoogleAdsAccessChecker::dueForCheck($a->fresh()));
    }

    public function test_real_permission_errors_stay_flagged_with_a_start_date(): void
    {
        $a = $this->account();
        Http::fake(['googleads.googleapis.com/*' => Http::response(['error' => ['message' => 'PERMISSION_DENIED', 'details' => [['errors' => [['message' => "User doesn't have permission to access customer. PERMISSION_DENIED"]]]]]], 403)]);
        app(GoogleAdsAccessChecker::class)->recheck($a);
        $this->assertSame('permission_denied', $a->fresh()->status);
        $this->assertNotNull(data_get($a->fresh()->account_config, 'access_denied_since'));
    }
}
