<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SproutProfile extends Model
{
    protected $fillable = ['customer_profile_id', 'network_type', 'name', 'native_name', 'link', 'group_ids', 'tenant_id', 'synced_at'];

    protected $casts = ['group_ids' => 'array', 'synced_at' => 'datetime'];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }
}
