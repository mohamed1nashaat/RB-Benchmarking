<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One AI's answer to "what do you know about this brand?", in one mode (memory or web) and language. */
class AiBrandCheck extends Model
{
    protected $fillable = ['tenant_id', 'brand', 'is_client', 'engine', 'mode', 'language', 'location', 'model', 'run_on', 'status', 'prompt', 'answer', 'facts', 'sources', 'error'];

    protected $casts = ['is_client' => 'boolean', 'facts' => 'array', 'sources' => 'array', 'run_on' => 'date'];
}
