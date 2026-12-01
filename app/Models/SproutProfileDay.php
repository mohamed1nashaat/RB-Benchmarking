<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SproutProfileDay extends Model
{
    protected $fillable = ['customer_profile_id', 'date', 'followers', 'net_follower_growth', 'impressions', 'impressions_organic', 'impressions_paid', 'engagements', 'reactions', 'comments', 'shares', 'link_clicks', 'video_views', 'posts_sent'];

    protected $casts = ['date' => 'date:Y-m-d'];
}
