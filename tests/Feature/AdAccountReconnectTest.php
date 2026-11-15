<?php

namespace Tests\Feature;

use App\Models\AdAccount;
use App\Models\Integration;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdAccountReconnectTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconnecting_a_platform_reuses_the_existing_account(): void
    {
        $tenant = Tenant::factory()->create();
        $old = Integration::factory()->create(['platform' => 'google', 'status' => 'inactive']);
        $new = Integration::factory()->create(['platform' => 'google', 'status' => 'active']);
        $facebook = Integration::factory()->create(['platform' => 'facebook']);
        $account = AdAccount::withoutGlobalScopes()->create([
            'integration_id' => $old->id, 'tenant_id' => $tenant->id, 'external_account_id' => '5353351895',
            'account_name' => 'Client', 'currency' => 'SAR', 'status' => 'active',
        ]);

        $found = AdAccount::findForSync($new, '5353351895');

        $this->assertSame($account->id, $found->id);
        $this->assertSame($new->id, $found->fresh()->integration_id);
        $this->assertSame($tenant->id, $found->fresh()->tenant_id);
        $this->assertSame(1, AdAccount::withoutGlobalScopes()->where('external_account_id', '5353351895')->count());
        // A different platform with the same id is never matched.
        $this->assertNull(AdAccount::findForSync($facebook, '5353351895'));
        // Unknown accounts are left for the sync to create.
        $this->assertNull(AdAccount::findForSync($new, '999'));
    }
}
