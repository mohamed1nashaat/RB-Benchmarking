<?php

namespace Tests\Unit;

use App\Services\CampaignClassifier as C;
use PHPUnit\Framework\TestCase;

class CampaignClassifierTest extends TestCase
{
    public function test_channel_codes_names_and_placeholders(): void
    {
        $this->assertSame('SEARCH', C::googleChannel('2'));
        $this->assertSame('PERFORMANCE_MAX', C::googleChannel(10));
        $this->assertSame('VIDEO', C::googleChannel('VIDEO'));
        $this->assertSame('SEARCH', C::googleChannel('Google', 'RB_DMS_Brand_Traffic_Search_15th May'));
        $this->assertSame('PERFORMANCE_MAX', C::googleChannel('Google', 'Sales-Pmax | Top Sellers'));
        $this->assertNull(C::googleChannel('Google', 'Location Alameda'));
    }

    public function test_agency_funnel_rules_for_search(): void
    {
        $this->assertSame('BOF', C::google('2', 'RB_Sleepworld_Search_Brand_Mancini')['funnel_stage']);
        $this->assertSame('MOF', C::google('2', 'VM_Sleepworld_Search_Non-Brand_Generic_Main')['funnel_stage']);
        $this->assertSame('MOF', C::google('2', 'Search - Competitors - Los Gatos')['funnel_stage']);
        $this->assertSame('MOF', C::google('2', 'RB_Sleepworld_Search_Product-Brand Serta')['funnel_stage']);
        $this->assertSame('BOF', C::google('3', 'RB_Display_Mancini_Dynamic-Remarketing')['funnel_stage']);
        $this->assertSame('TOF', C::google('6', 'RB_Sleepworld_Youtube_Brand_YT-TV')['funnel_stage']);
    }

    public function test_objectives_stay_in_the_stored_set(): void
    {
        $this->assertSame('sales', C::google('10', 'Sales-Pmax | Top Sellers', [], 'e_commerce_retail')['objective']);
        $this->assertSame('leads', C::google('2', 'RB_Search_Generic', [], 'real_estate')['objective']);
        $this->assertSame('awareness', C::google('2', 'RB_DMS_Website Traffic_Search')['objective']);
        $this->assertSame('landing_page', C::google('2', 'x')['user_journey']);
        foreach (['2', '3', '4', '6', '10', '14', 'Google'] as $code) {
            $o = C::google($code, 'Campaign '.$code, [], 'real_estate')['objective'];
            $this->assertTrue($o === null || in_array($o, C::STORED_OBJECTIVES, true), "$code → $o");
        }
    }

    public function test_meta_and_snapchat_objectives_map_to_the_right_funnel(): void
    {
        $this->assertSame(['objective' => 'leads', 'funnel' => 'BOF'], C::platformObjective('facebook', 'OUTCOME_LEADS'));
        $this->assertSame(['objective' => 'sales', 'funnel' => 'BOF'], C::platformObjective('facebook', 'OUTCOME_SALES'));
        $this->assertSame(['objective' => 'awareness', 'funnel' => 'MOF'], C::platformObjective('facebook', 'OUTCOME_TRAFFIC'));
        $this->assertSame(['objective' => 'engagement', 'funnel' => 'TOF'], C::platformObjective('facebook', 'POST_ENGAGEMENT'));
        $this->assertSame(['objective' => 'leads', 'funnel' => 'BOF'], C::platformObjective('snapchat', 'LEADS'));
        $this->assertSame(['objective' => 'sales', 'funnel' => 'BOF'], C::platformObjective('snapchat', 'WEB_CONVERSION'));
        $this->assertSame(['objective' => 'awareness', 'funnel' => 'TOF'], C::platformObjective('snapchat', 'AWARENESS_AND_ENGAGEMENT'));
        $this->assertNull(C::platformObjective('facebook', 'SOMETHING_NEW'));
    }
}
