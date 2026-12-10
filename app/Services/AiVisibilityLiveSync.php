<?php

namespace App\Services;

use App\Models\AiVisibilityMonth;
use App\Models\AiVisibilitySnapshot;
use App\Models\Integration;
use App\Models\Tenant;

/**
 * Pulls a client's GA4 and Search Console numbers into the AI Visibility report: monthly rows
 * (ai_visibility_months) and the daily and monthly tables (the latest snapshot's report_tables).
 * Used by the "Sync live data" button and by the daily ai:sync-ga4 job.
 */
class AiVisibilityLiveSync
{
    public function __construct(private GA4AnalyticsService $ga4, private SearchConsoleService $gsc) {}

    /**
     * The Google connection for a client in a job, where nobody is logged in: the client's own,
     * else the one its last sync from the dashboard used (settings.seo.google_integration_id).
     */
    public static function integrationFor(Tenant $tenant): ?Integration
    {
        $active = Integration::query()->where('platform', 'google')->where('status', 'active');

        return (clone $active)->where('tenant_id', $tenant->id)->first()
            ?? (($id = data_get($tenant->settings, 'seo.google_integration_id')) ? (clone $active)->whereKey($id)->first() : null);
    }

    /** No GA4 or Search Console numbers came back: nothing is configured, or the API returned nothing. */
    public const NO_DATA = 'No data returned. Configure GA4 Property ID and Search Console site in the SEO tab.';

    /** Syncs the last 24 months up to today. Returns how many rows or tables changed, or null when Google returned nothing. */
    public function sync(Tenant $tenant, Integration $integration): ?int
    {
        $seo = $tenant->settings['seo'] ?? [];
        $property = $seo['ga4_property_id'] ?? null;
        $site = $seo['search_console_site'] ?? null;
        $startDate = now()->subMonths(24)->startOfMonth()->format('Y-m-d');
        $endDate = now()->format('Y-m-d');
        // GA4 events counted as conversions when the property has none marked as key events (settings.seo.ga4_conversion_events).
        $conversionEvents = array_values((array) ($seo['ga4_conversion_events'] ?? []));
        $this->ga4->useConversionEvents($conversionEvents);

        $ga4MonthData = $property ? $this->ga4->getAiTrafficByMonth($integration, $property, $startDate, $endDate) : [];
        $gscMonthData = $site ? $this->gsc->getAiImpressionsByMonth($integration, $site, $startDate, $endDate) : [];
        if (empty($ga4MonthData) && empty($gscMonthData)) {
            return null;
        }

        $imported = 0;
        foreach (array_unique(array_merge(array_keys($ga4MonthData), array_keys($gscMonthData))) as $month) {
            $ga4 = $ga4MonthData[$month] ?? [];
            $gsc = $gscMonthData[$month] ?? [];
            $row = AiVisibilityMonth::firstOrNew(['tenant_id' => $tenant->id, 'month' => $month]);

            // Write a field only when the API actually returned it. GA4 has no
            // AI Assistant row for months without AI traffic, and Search Console
            // never returns AI impressions, so imported values stay untouched.
            if (! empty($ga4['total_sessions'])) {
                $row->total_sessions = $ga4['total_sessions'];
                // Site key events and revenue for the same days, so "conversion vs site" compares like with like.
                $row->total_key_events = $ga4['total_key_events'] ?? $row->total_key_events;
                $row->total_revenue = $ga4['total_revenue'] ?? $row->total_revenue;
            }
            if (array_key_exists('ai_sessions', $ga4)) {
                $row->ai_sessions = $ga4['ai_sessions'];
                $row->ai_key_events = $ga4['ai_key_events'];
                $row->ai_revenue = round((float) $ga4['ai_revenue'], 2);
            }
            if (! empty($gsc['total_impressions'])) {
                $row->total_impressions = $gsc['total_impressions'];
                $row->gsc_clicks = $gsc['gsc_clicks'];
                $row->gsc_ctr = $gsc['gsc_clicks'] / $gsc['total_impressions'];
            }
            // Derived shares are fractions (0–1), the same as the workbook import.
            if ($row->ai_sessions && $row->total_sessions) {
                $row->ai_session_share = $row->ai_sessions / $row->total_sessions;
                $row->ai_key_event_rate = $row->ai_key_events / $row->ai_sessions;
                $row->ai_revenue_per_session = $row->ai_revenue / $row->ai_sessions;
            }
            if ($row->ai_impressions && $row->total_impressions) {
                $row->ai_impression_share = $row->ai_impressions / $row->total_impressions;
            }
            if ($row->isDirty()) {
                $row->save();
                $imported++;
            }
        }

        // Diagnostics tables (channel split, AI platforms, AI funnel, AI landing
        // pages by month) go into the report's own table store, merged by month,
        // so the imported Search Console / Clarity data is never replaced.
        if ($property && ($tables = $this->ga4->getAiReportTables($integration, $property, $startDate, $endDate))) {
            $snapshot = AiVisibilitySnapshot::where('tenant_id', $tenant->id)
                ->whereNotNull('report_tables')->latest('report_month')->first()
                ?? AiVisibilitySnapshot::firstOrNew(
                    ['tenant_id' => $tenant->id, 'report_month' => now()->subMonth()->format('Y-m')],
                    ['snapshot_date' => now()->toDateString(), 'filename' => 'live-sync-'.now()->format('Y-m-d')]
                );
            $merged = $snapshot->report_tables ?? [];
            foreach ($tables as $key => $byMonth) {
                $merged[$key] = array_replace($merged[$key] ?? [], $byMonth);
                ksort($merged[$key]);
            }
            $merged['live_sync'] = ['ga4_at' => now()->toIso8601String(), 'from' => $startDate, 'to' => $endDate, 'conversion_events' => $conversionEvents];
            $snapshot->report_tables = $merged;
            $snapshot->save();
            $imported++;
        }

        // Remember the connection that worked, so the daily job can sync this client without a logged-in user.
        if ($imported && data_get($tenant->settings, 'seo.google_integration_id') !== $integration->id) {
            $settings = $tenant->settings ?? [];
            $settings['seo']['google_integration_id'] = $integration->id;
            $tenant->update(['settings' => $settings]);
        }

        return $imported;
    }
}
