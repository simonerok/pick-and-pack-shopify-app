<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShopifyWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ShopifyWebhooksController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        if (! $this->hasValidHmac($payload, (string) $request->header('X-Shopify-Hmac-Sha256', ''))) {
            Log::warning('Rejected Shopify webhook with invalid HMAC.', [
                'topic' => $request->header('X-Shopify-Topic'),
                'shop' => $request->header('X-Shopify-Shop-Domain'),
            ]);

            return response()->json(['ok' => false], 401);
        }

        $decodedPayload = json_decode($payload, true);
        if (! is_array($decodedPayload)) {
            $decodedPayload = ['raw' => $payload];
        }

        $event = ShopifyWebhookEvent::create([
            'shop_domain' => $request->header('X-Shopify-Shop-Domain'),
            'topic' => $request->header('X-Shopify-Topic', 'unknown'),
            'shopify_webhook_id' => $request->header('X-Shopify-Webhook-Id'),
            'api_version' => $request->header('X-Shopify-API-Version'),
            'payload' => $decodedPayload,
            'received_at' => now(),
        ]);

        Log::info('Received Shopify webhook.', [
            'event_id' => $event->id,
            'topic' => $event->topic,
            'shop' => $event->shop_domain,
        ]);

        return response()->json(['ok' => true]);
    }

    private function hasValidHmac(string $payload, string $headerHmac): bool
    {
        $secret = (string) (config('shopify.api_secret') ?: env('SHOPIFY_API_SECRET', ''));
        if ($secret === '' || $headerHmac === '') {
            return false;
        }

        $calculatedHmac = base64_encode(hash_hmac('sha256', $payload, $secret, true));

        return hash_equals($calculatedHmac, $headerHmac);
    }
}
