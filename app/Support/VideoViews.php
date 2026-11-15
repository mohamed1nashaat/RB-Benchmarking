<?php

namespace App\Support;

/**
 * One meaning of "video views" across platforms: each platform's own standard short view,
 * so cost per view can be compared and forecast.
 *
 *  - Meta:     3-second views (insights `actions`, action_type `video_view`)
 *  - Snapchat: `video_views` stat (2+ seconds watched, or a swipe-up)
 *  - TikTok:   `video_watched_2s` (2+ seconds watched)
 *  - Google:   `metrics.video_trueview_views` (YouTube views: 30 seconds, the whole ad, or an interaction)
 *  - LinkedIn: `videoViews` (2+ seconds with at least 50% of the video on screen)
 *
 * Before November 2026 the syncs stored different things here (Meta 100% watched, Snapchat the
 * 25% quartile, TikTok plays, Google and LinkedIn nothing).
 */
final class VideoViews
{
    /** Meta: sum of the `video_view` action (3-second views). */
    public static function meta(array $actions): int
    {
        $total = 0;
        foreach ($actions as $action) {
            if (($action['action_type'] ?? null) === 'video_view') {
                $total += (int) ($action['value'] ?? 0);
            }
        }

        return $total;
    }

    /** TikTok: 2-second views (not `video_play_actions`, which counts every autoplay start). */
    public static function tiktok(array $metrics): int
    {
        return (int) ($metrics['video_watched_2s'] ?? 0);
    }
}
