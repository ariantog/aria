<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OmnichannelCourierMappingEntry extends Model
{
    protected $table = 'omnichannel_courier_mappings';

    protected $fillable = [
        'slug',
        'label',
        'aliases',
        'in_filter',
        'sort_order',
    ];

    protected $casts = [
        'aliases' => 'array',
        'in_filter' => 'boolean',
        'sort_order' => 'integer',
    ];
}