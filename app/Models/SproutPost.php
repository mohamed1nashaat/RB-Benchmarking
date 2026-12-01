<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SproutPost extends Model
{
    protected $fillable = ['guid', 'customer_profile_id', 'created_time', 'post_type', 'text', 'perma_link', 'impressions', 'engagements', 'reactions', 'comments', 'shares', 'link_clicks', 'video_views'];

    protected $casts = ['created_time' => 'datetime'];
}
