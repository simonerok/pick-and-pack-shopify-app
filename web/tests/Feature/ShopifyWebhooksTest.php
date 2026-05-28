<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ShopifyWebhooksTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_shopify_webhook_is_stored(): void
    {
        config(['shopify.api_secret' => 'test-secret']);
        Log::spy();

        $payload = json_encode([
            'id' => 123456,
            'name' => '#1001',
        ]);

        $response = $this->call(
            'POST',
            '/api/webhooks',
            [],
            [],
            [],
            $this->shopifyWebhookHeaders($payload, 'test-secret'),
            $payload
        );

        $response
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('shopify_webhook_events', [
            'shop_domain' => 'test-shop.myshopify.com',
            'topic' => 'orders/create',
            'shopify_webhook_id' => 'webhook-test-id',
            'api_version' => '2026-07',
        ]);

        Log::shouldHaveReceived('info')
            ->with('Received Shopify webhook.', \Mockery::type('array'))
            ->once();
    }

    public function test_invalid_shopify_webhook_hmac_is_rejected(): void
    {
        config(['shopify.api_secret' => 'test-secret']);
        Log::spy();

        $payload = json_encode([
            'id' => 123456,
            'name' => '#1001',
        ]);

        $headers = $this->shopifyWebhookHeaders($payload, 'wrong-secret');

        $response = $this->call('POST', '/api/webhooks', [], [], [], $headers, $payload);

        $response
            ->assertUnauthorized()
            ->assertJsonPath('ok', false);

        $this->assertDatabaseCount('shopify_webhook_events', 0);

        Log::shouldHaveReceived('warning')
            ->with('Rejected Shopify webhook with invalid HMAC.', \Mockery::type('array'))
            ->once();
    }

    /**
     * @return array<string, string>
     */
    private function shopifyWebhookHeaders(string $payload, string $secret): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SHOPIFY_TOPIC' => 'orders/create',
            'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'test-shop.myshopify.com',
            'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'webhook-test-id',
            'HTTP_X_SHOPIFY_API_VERSION' => '2026-07',
            'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $payload, $secret, true)),
        ];
    }
}
