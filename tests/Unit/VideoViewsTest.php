<?php

namespace Tests\Unit;

use App\Support\VideoViews;
use PHPUnit\Framework\TestCase;

class VideoViewsTest extends TestCase
{
    public function test_meta_counts_only_three_second_views(): void
    {
        $actions = [
            ['action_type' => 'video_view', 'value' => '1200'],
            ['action_type' => 'link_click', 'value' => '80'],
            ['action_type' => 'lead', 'value' => '5'],
        ];

        $this->assertSame(1200, VideoViews::meta($actions));
        $this->assertSame(0, VideoViews::meta([]));
    }

    public function test_tiktok_uses_two_second_views_not_plays(): void
    {
        $this->assertSame(469, VideoViews::tiktok(['video_play_actions' => '5073', 'video_watched_2s' => '469']));
        $this->assertSame(0, VideoViews::tiktok(['video_play_actions' => '5073']));
    }
}
