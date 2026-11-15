<?php

namespace Tests\Unit;

use App\Services\GoogleAdsInsightsService as S;
use PHPUnit\Framework\TestCase;

class GoogleAdsInsightsServiceTest extends TestCase
{
    public function test_perf_converts_micros_and_derives_agency_ratios(): void
    {
        $p = S::perf(['impressions' => '1000', 'clicks' => '50', 'costMicros' => '25000000', 'conversions' => 5.5, 'conversionsValue' => 110]);
        $this->assertSame(25.0, $p['cost']);              // cost is in micros
        $this->assertSame(110.0, $p['value']);            // conversion value is already currency
        $this->assertEqualsWithDelta(5.0, $p['ctr'], 1e-9);
        $this->assertEqualsWithDelta(0.5, $p['cpc'], 1e-9);
        $this->assertEqualsWithDelta(11.0, $p['cvr'], 1e-9);
        $this->assertEqualsWithDelta(25 / 5.5, $p['cpa'], 1e-9);
        $this->assertEqualsWithDelta(4.4, $p['roas'], 1e-9);
    }

    public function test_perf_handles_zero_activity(): void
    {
        $p = S::perf([]);
        $this->assertSame(0, $p['impressions']);
        $this->assertNull($p['ctr']);
        $this->assertNull($p['cpa']);
        $this->assertNull($p['roas']);
    }

    public function test_enum_labels_are_readable(): void
    {
        $this->assertSame('Responsive search ad', S::label('RESPONSIVE_SEARCH_AD'));
        $this->assertSame('Below average', S::label('BELOW_AVERAGE'));
        $this->assertSame('—', S::label('UNSPECIFIED'));
    }
}
