<?php

namespace Tests\Feature;

use App\Models\AccountCategory;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\Integration;
use App\Models\Tenant;
use App\Services\CampaignClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CampaignClassificationTest extends TestCase
{
    use RefreshDatabase;

    private function account(): AdAccount
    {
        CampaignClassifier::flushCache();
        $cat = AccountCategory::create(['name' => 'home_furniture', 'display_name' => 'Home & Furniture']);
        foreach ([['bedroom', 'Bedroom'], ['bathroom_sanitary', 'Bathroom sanitary']] as [$n, $d]) {
            DB::table('account_sub_categories')->insert(['account_category_id' => $cat->id, 'name' => $n, 'display_name' => $d, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $int = Integration::factory()->create(['platform' => 'facebook']);

        return AdAccount::withoutGlobalScopes()->create([
            'integration_id' => $int->id, 'tenant_id' => Tenant::factory()->create()->id, 'external_account_id' => 'act_1',
            'account_name' => 'Kohler', 'currency' => 'SAR', 'status' => 'active', 'category' => 'Home & Furniture', 'sub_industry' => 'bathroom_sanitary',
        ]);
    }

    public function test_sync_values_outside_the_category_are_resolved(): void
    {
        $account = $this->account();
        $c = AdCampaign::withoutGlobalScopes()->create(['ad_account_id' => $account->id, 'tenant_id' => $account->tenant_id, 'external_campaign_id' => '1', 'name' => 'Bedroom sale', 'status' => 'active', 'sub_industry' => 'Fashion & Apparel']);
        $this->assertSame('Bedroom', $c->fresh()->sub_industry); // matched from the name

        $c2 = AdCampaign::withoutGlobalScopes()->create(['ad_account_id' => $account->id, 'tenant_id' => $account->tenant_id, 'external_campaign_id' => '2', 'name' => 'Post: hands-free', 'status' => 'active', 'sub_industry' => 'Fashion & Apparel']);
        $this->assertSame('Bathroom sanitary', $c2->fresh()->sub_industry); // the account's own sub-category
    }

    public function test_manual_edits_survive_a_sync(): void
    {
        $account = $this->account();
        $c = AdCampaign::withoutGlobalScopes()->create(['ad_account_id' => $account->id, 'tenant_id' => $account->tenant_id, 'external_campaign_id' => '1', 'name' => 'Awareness push', 'status' => 'active', 'objective' => 'awareness']);
        $c->setManually('funnel_stage', 'MOF');
        $c->setManually('user_journey', 'instant_form');
        $this->assertSame(['funnel_stage', 'user_journey'], $c->fresh()->manual_fields);

        // A sync writes its own guesses…
        $synced = AdCampaign::withoutGlobalScopes()->find($c->id);
        $synced->update(['funnel_stage' => 'TOF', 'user_journey' => 'landing_page', 'objective' => 'leads', 'status' => 'paused']);
        $fresh = $synced->fresh();
        // …but the person's choices stay, while other fields still update.
        $this->assertSame('MOF', $fresh->funnel_stage);
        $this->assertSame('instant_form', $fresh->user_journey);
        $this->assertSame('leads', $fresh->objective);
        $this->assertSame('paused', $fresh->status);

        // Clearing a field by hand unlocks it again.
        $fresh->setManually('user_journey', '');
        $this->assertSame(['funnel_stage'], $fresh->fresh()->manual_fields);
    }
}
