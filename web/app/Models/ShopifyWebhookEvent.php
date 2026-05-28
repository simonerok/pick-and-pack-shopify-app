<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShopifyWebhookEvent extends Model
{
    protected $fillable = [
        'shop_domain',
        'topic',
        'shopify_webhook_id',
        'api_version',
        'payload',
        'received_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
    ];
}
