<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Competitor extends Model
{
    protected $fillable = ['tenant_id', 'name', 'website', 'aliases', 'industry', 'notes', 'sort_order', 'brand_group'];

    /** brand_group values: null = main competitor (report cards), then the groups shown in their own report section. */
    public const GROUPS = ['own' => 'Own brands', 'peer' => 'Global peers', 'destination' => 'Destinations'];

    protected $casts = ['aliases' => 'array'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function visibility(): HasMany
    {
        return $this->hasMany(CompetitorVisibility::class)->orderBy('report_month');
    }

    public function latestVisibility(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(CompetitorVisibility::class)->latestOfMany('report_month');
    }
}
