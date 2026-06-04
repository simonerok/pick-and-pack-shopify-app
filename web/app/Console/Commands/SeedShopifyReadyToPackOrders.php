<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SeedShopifyReadyToPackOrders extends Command
{
    protected $signature = 'shopify:seed-ready-to-pack-orders
                            {--dry-run : Print the GraphQL variables only, do not call Shopify}
                            {--count=15 : Number of ready-to-pack orders to create}
                            {--start=1 : 1-based demo order number to start from}
                            {--delay-ms=13000 : Delay between orderCreate calls}
                            {--continue-on-error : Keep creating orders after an error}';

    protected $description = 'Create real Shopify ready-to-pack demo orders with available seeded products';

    private const ORDER_CREATE_MUTATION = <<<'GQL'
mutation SeedReadyOrderCreate($order: OrderCreateOrderInput!, $options: OrderCreateOptionsInput) {
  orderCreate(order: $order, options: $options) {
    userErrors {
      field
      message
    }
    order {
      id
      name
      number
      displayFinancialStatus
      displayFulfillmentStatus
    }
  }
}
GQL;

    private const TAGS_ADD_MUTATION = <<<'GQL'
mutation SeedReadyTagsAdd($id: ID!, $tags: [String!]!) {
  tagsAdd(id: $id, tags: $tags) {
    userErrors {
      field
      message
    }
  }
}
GQL;

    private const SHOP_QUERY = <<<'GQL'
query SeedReadyShopInfo {
  shop {
    currencyCode
  }
}
GQL;

    private const SEEDED_VARIANTS_QUERY = <<<'GQL'
query SeedReadySeededProductVariants {
  products(first: 100, query: "status:active") {
    nodes {
      title
      tags
      variants(first: 10) {
        nodes {
          id
          title
          sku
          price
        }
      }
    }
  }
}
GQL;

    private string $host = '';

    private string $token = '';

    private string $apiVersion = '';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $this->apiVersion = trim((string) env('SHOPIFY_API_VERSION', '')) ?: '2025-10';
        $this->token = trim((string) env('SHOPIFY_ACCESS_TOKEN', ''));
        $this->host = $this->normalizeShopHost((string) env('SHOPIFY_STORE_DOMAIN', ''));

        if (($this->host === '' || $this->token === '') && ! $dryRun) {
            $this->error('Set SHOPIFY_STORE_DOMAIN and SHOPIFY_ACCESS_TOKEN in web/.env.');

            return self::FAILURE;
        }

        if ($dryRun && ($this->host === '' || $this->token === '')) {
            $this->warn('Dry run: Shopify env values are missing, so placeholder values are used.');
            $this->host = $this->host !== '' ? $this->host : 'your-dev-store.myshopify.com';
        }

        $count = $this->positiveIntOption('count', 15);
        $start = $this->positiveIntOption('start', 1);
        $delayMs = max(0, $this->positiveIntOption('delay-ms', 13000));
        $currency = $dryRun ? 'DKK' : $this->resolveShopCurrency();
        $variants = $dryRun ? $this->placeholderSeedVariants() : $this->resolveSeededVariants();

        if ($variants === []) {
            $this->error(
                'No high/medium stock seeded product variants found. '
                . 'Run shopify:seed-test-products first.'
            );

            return self::FAILURE;
        }

        if (! $dryRun && $count > 5 && $delayMs < 12000) {
            $this->warn(
                'Shopify development/trial stores allow about 5 orderCreate calls per minute. '
                . 'Use --delay-ms=13000 unless this is not a development/trial store.'
            );
        }

        $plan = $this->buildPlan($variants, $currency, $count, $start);
        $this->warn('This creates REAL Shopify orders. Use a development store only.');
        $this->line(sprintf(
            'Plan: %d ready-to-pack orders via Admin GraphQL %s.',
            count($plan),
            $dryRun ? '(dry run)' : 'against ' . $this->host
        ));
        $this->line(sprintf('Ready-to-pack demo order range: %d-%d.', $start, $start + count($plan) - 1));

        if (! $dryRun && ! $this->confirm('Continue?', false)) {
            return self::SUCCESS;
        }

        $failures = 0;
        foreach ($plan as $index => $row) {
            $this->line(sprintf('[%d/%d] #%d %s', $index + 1, count($plan), $row['seed_number'], $row['label']));

            if ($dryRun) {
                $this->line(json_encode($row['variables'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                continue;
            }

            try {
                $created = $this->createOrder($row['variables']);
                $this->info(sprintf(
                    '  -> created %s (%s)',
                    $created['name'] ?? $created['id'],
                    $created['id']
                ));

                $this->addTags((string) $created['id'], $row['tags']);
                $this->line('  -> tagged: ' . implode(', ', $row['tags']));
            } catch (\Throwable $e) {
                $failures++;
                $this->error('  -> ' . $e->getMessage());

                if (! (bool) $this->option('continue-on-error')) {
                    return self::FAILURE;
                }
            }

            if ($index < count($plan) - 1 && $delayMs > 0) {
                usleep($delayMs * 1000);
            }
        }

        if ($failures > 0) {
            $this->error(sprintf('Finished with %d failure(s).', $failures));

            return self::FAILURE;
        }

        $this->info('Done. Reload the Ready to pack tab after Shopify finishes indexing the new orders.');

        return self::SUCCESS;
    }

    private function normalizeShopHost(string $store): string
    {
        $host = preg_replace('#^https?://#', '', trim($store)) ?? '';

        return rtrim($host, '/');
    }

    private function positiveIntOption(string $name, int $default): int
    {
        $value = $this->option($name);
        if (! is_string($value) || ! ctype_digit($value)) {
            return $default;
        }

        return max(1, (int) $value);
    }

    private function resolveShopCurrency(): string
    {
        $json = $this->graphql(self::SHOP_QUERY);
        $currency = $json['data']['shop']['currencyCode'] ?? null;

        return is_string($currency) && $currency !== '' ? $currency : 'DKK';
    }

    /**
     * @return list<array{id: string, price: string, label: string, sku: string, stock_bucket: string}>
     */
    private function resolveSeededVariants(): array
    {
        $json = $this->graphql(self::SEEDED_VARIANTS_QUERY);
        $products = $json['data']['products']['nodes'] ?? [];
        if (! is_array($products)) {
            return [];
        }

        $seeded = [];
        $seenVariantKeys = [];
        foreach ($products as $product) {
            if (! is_array($product)) {
                continue;
            }

            $tags = $product['tags'] ?? [];
            $tags = is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [];
            $variants = $product['variants']['nodes'] ?? [];
            if (! is_array($variants)) {
                continue;
            }

            foreach ($variants as $variant) {
                if (! is_array($variant)) {
                    continue;
                }

                $id = (string) ($variant['id'] ?? '');
                $sku = trim((string) ($variant['sku'] ?? ''));
                $stockBucket = $this->stockBucketFromTags($tags);
                if (
                    $id === ''
                    || ! $this->isSeededProduct($tags, $sku)
                    || ! in_array($stockBucket, ['high', 'medium'], true)
                ) {
                    continue;
                }

                $variantKey = $sku !== '' ? $sku : $id;
                if (isset($seenVariantKeys[$variantKey])) {
                    continue;
                }
                $seenVariantKeys[$variantKey] = true;

                $productTitle = (string) ($product['title'] ?? 'Seed product');
                $variantTitle = (string) ($variant['title'] ?? '');
                $label = $productTitle
                    . ($variantTitle !== '' && $variantTitle !== 'Default Title' ? ' / ' . $variantTitle : '')
                    . ($sku !== '' ? ' / ' . $sku : '')
                    . ' / stock:' . $stockBucket;

                $seeded[] = [
                    'id' => $id,
                    'price' => $this->moneyString($variant['price'] ?? '599.00'),
                    'label' => $label,
                    'sku' => $sku,
                    'stock_bucket' => $stockBucket,
                ];
            }
        }

        usort(
            $seeded,
            static fn(array $a, array $b): int => $a['stock_bucket'] === $b['stock_bucket']
                ? strcmp($a['sku'], $b['sku'])
                : strcmp($a['stock_bucket'], $b['stock_bucket'])
        );

        return $seeded;
    }

    /**
     * @return list<array{id: string, price: string, label: string, sku: string, stock_bucket: string}>
     */
    private function placeholderSeedVariants(): array
    {
        return [
            [
                'id' => 'gid://shopify/ProductVariant/1002',
                'price' => '1599.00',
                'label' => 'Sapphire Solitaire Necklace / SEED-JWL-002 / stock:high',
                'sku' => 'SEED-JWL-002',
                'stock_bucket' => 'high',
            ],
            [
                'id' => 'gid://shopify/ProductVariant/1005',
                'price' => '1899.00',
                'label' => 'Aquamarine Cathedral Ring / SEED-JWL-005 / stock:high',
                'sku' => 'SEED-JWL-005',
                'stock_bucket' => 'high',
            ],
            [
                'id' => 'gid://shopify/ProductVariant/1008',
                'price' => '699.00',
                'label' => 'Morganite Chain Bracelet / SEED-JWL-008 / stock:high',
                'sku' => 'SEED-JWL-008',
                'stock_bucket' => 'high',
            ],
            [
                'id' => 'gid://shopify/ProductVariant/1003',
                'price' => '899.00',
                'label' => 'Diamond Pave Earrings / SEED-JWL-003 / stock:medium',
                'sku' => 'SEED-JWL-003',
                'stock_bucket' => 'medium',
            ],
        ];
    }

    /**
     * @param  list<array{id: string, price: string, label: string, sku: string, stock_bucket: string}>  $variants
     * @return list<array{seed_number: int, label: string, variables: array<string, mixed>, tags: list<string>}>
     */
    private function buildPlan(array $variants, string $currency, int $count, int $start): array
    {
        $plan = [];
        for ($i = 0; $i < $count; $i++) {
            $seedNumber = $start + $i;
            $variant = $variants[$i % count($variants)];
            $quantity = $i % 5 === 0 ? 2 : 1;
            $order = $this->variantOrder($variant, $currency, $quantity);

            $plan[] = [
                'seed_number' => $seedNumber,
                'label' => 'ready-to-pack demo order: ' . $variant['label'],
                'variables' => [
                    'order' => $order,
                    'options' => [
                        'sendReceipt' => false,
                        'sendFulfillmentReceipt' => false,
                    ],
                ],
                'tags' => [
                    'seed',
                    'seed:ready-to-pack',
                    'seed:ready-to-pack-demo',
                    ...($seedNumber % 4 === 0 ? ['Gift'] : []),
                ],
            ];
        }

        return $plan;
    }

    /**
     * @param  array{id: string, price: string, label: string, sku: string, stock_bucket: string}  $variant
     * @return array<string, mixed>
     */
    private function variantOrder(array $variant, string $currency, int $quantity): array
    {
        $price = $variant['price'];
        $total = $this->multiplyMoney($price, $quantity);
        $order = $this->baseOrder($currency);
        $order['lineItems'] = [[
            'variantId' => $variant['id'],
            'quantity' => $quantity,
            'priceSet' => $this->moneyBag($price, $currency),
            'properties' => $this->lineItemProperties($variant),
        ]];
        $order['transactions'] = [$this->saleTransaction($total, $currency)];

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseOrder(string $currency): array
    {
        $suffix = strtolower(bin2hex(random_bytes(4)));
        $address = $this->seedAddress();

        return [
            'email' => 'seed-ready-' . $suffix . '@example.com',
            'currency' => $currency,
            'financialStatus' => 'PAID',
            'billingAddress' => $address,
            'shippingAddress' => $address,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function seedAddress(): array
    {
        $people = [
            ['Alma', 'Nielsen', 'Frederiksborggade 12', 'Copenhagen', '1360'],
            ['Maja', 'Hansen', 'Aarhusgade 88', 'Copenhagen', '2100'],
            ['Sofia', 'Larsen', 'Gammel Kongevej 45', 'Frederiksberg', '1850'],
            ['Laura', 'Jensen', 'Jaegersborggade 31', 'Copenhagen', '2200'],
            ['Emma', 'Madsen', 'Strandvejen 104', 'Hellerup', '2900'],
            ['Nora', 'Andersen', 'Osterbrogade 67', 'Copenhagen', '2100'],
            ['Ida', 'Christensen', 'Vesterbrogade 119', 'Copenhagen', '1620'],
            ['Freja', 'Pedersen', 'Norre Farimagsgade 28', 'Copenhagen', '1364'],
            ['Clara', 'Poulsen', 'Sonder Boulevard 73', 'Copenhagen', '1720'],
            ['Ella', 'Johansen', 'Godthaabsvej 41', 'Frederiksberg', '2000'],
            ['Anna', 'Mortensen', 'Amagerbrogade 156', 'Copenhagen', '2300'],
            ['Josefine', 'Rasmussen', 'Elmegade 19', 'Copenhagen', '2200'],
            ['Liv', 'Thomsen', 'Classensgade 22', 'Copenhagen', '2100'],
            ['Asta', 'Knudsen', 'Smallegade 14', 'Frederiksberg', '2000'],
            ['Mathilde', 'Lund', 'Hellerupvej 53', 'Hellerup', '2900'],
            ['Victoria', 'Berg', 'Kongevejen 88', 'Virum', '2830'],
            ['Karoline', 'Holm', 'Lyngby Hovedgade 37', 'Kongens Lyngby', '2800'],
            ['Julie', 'Dahl', 'Roskildevej 242', 'Valby', '2500'],
            ['Isabella', 'Moller', 'Nordre Frihavnsgade 31', 'Copenhagen', '2100'],
            ['Amalie', 'Sondergaard', 'Strandlodsvej 87', 'Copenhagen', '2300'],
            ['Karla', 'Eriksen', 'Jagtvej 101', 'Copenhagen', '2200'],
            ['Liva', 'Olsen', 'Borups Alle 132', 'Frederiksberg', '2000'],
            ['Ellen', 'Toft', 'Bernstorffsvej 66', 'Charlottenlund', '2920'],
            ['Frida', 'Bach', 'Islands Brygge 45', 'Copenhagen', '2300'],
            ['Marie', 'Skov', 'Tuborgvej 181', 'Hellerup', '2900'],
        ];
        $person = $people[array_rand($people)];

        return [
            'firstName' => $person[0],
            'lastName' => $person[1],
            'address1' => $person[2],
            'city' => $person[3],
            'countryCode' => 'DK',
            'zip' => $person[4],
        ];
    }

    /**
     * @param  array{id: string, price: string, label: string, sku: string, stock_bucket: string}  $variant
     * @return list<array{name: string, value: string}>
     */
    private function lineItemProperties(array $variant): array
    {
        $seed = $this->variantSeedNumber($variant);
        $properties = [[
            'name' => 'Gift note',
            'value' => $this->pickFakeValue([
                'Happy birthday - enjoy your special day',
                'A little sparkle for you',
                'Congratulations on the big moment',
                'With love from your family',
            ], $seed),
        ]];

        if ($this->productTypeFromVariantLabel($variant['label']) === 'ring') {
            $properties[] = [
                'name' => 'Ring size',
                'value' => $this->pickFakeValue(['50', '52', '54', '56', '58'], $seed),
            ];
        }

        return $properties;
    }

    private function variantSeedNumber(array $variant): int
    {
        $sku = (string) ($variant['sku'] ?? '');
        if (preg_match('/(\d+)$/', $sku, $matches)) {
            return max(1, (int) $matches[1]);
        }

        if (preg_match('#/(\d+)$#', (string) ($variant['id'] ?? ''), $matches)) {
            return max(1, (int) $matches[1]);
        }

        return 1;
    }

    private function productTypeFromVariantLabel(string $label): string
    {
        $prefix = strtolower(trim(explode('/', $label)[0] ?? $label));

        if (preg_match('/\brings?\b/', $prefix)) {
            return 'ring';
        }

        return 'other';
    }

    /**
     * @param  list<string>  $values
     */
    private function pickFakeValue(array $values, int $seed): string
    {
        return $values[$seed % count($values)];
    }

    /**
     * @param  list<string>  $tags
     */
    private function isSeededProduct(array $tags, string $sku): bool
    {
        if (in_array('seed:product', $tags, true)) {
            return true;
        }

        return str_starts_with($sku, 'SEED-JWL-');
    }

    /**
     * @param  list<string>  $tags
     */
    private function stockBucketFromTags(array $tags): string
    {
        foreach ($tags as $tag) {
            if (str_starts_with($tag, 'stock:')) {
                return substr($tag, 6) ?: 'unknown';
            }
        }

        return 'unknown';
    }

    /**
     * @return array<string, mixed>
     */
    private function saleTransaction(string $amount, string $currency): array
    {
        return [
            'kind' => 'SALE',
            'status' => 'SUCCESS',
            'amountSet' => $this->moneyBag($amount, $currency),
        ];
    }

    /**
     * @return array<string, array<string, float|string>>
     */
    private function moneyBag(string $amount, string $currency): array
    {
        $amount = $this->moneyString($amount);

        return [
            'shopMoney' => [
                'amount' => (float) $amount,
                'currencyCode' => $currency,
            ],
        ];
    }

    private function multiplyMoney(string $amount, int $quantity): string
    {
        return number_format(((float) $amount) * $quantity, 2, '.', '');
    }

    private function moneyString(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return number_format((float) $value, 2, '.', '');
        }

        if (is_string($value) && is_numeric($value)) {
            return number_format((float) $value, 2, '.', '');
        }

        return '599.00';
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function createOrder(array $variables): array
    {
        $json = $this->graphql(self::ORDER_CREATE_MUTATION, $variables);
        $block = $json['data']['orderCreate'] ?? null;
        $this->throwUserErrors($block, 'orderCreate');

        $order = is_array($block) ? ($block['order'] ?? null) : null;
        if (! is_array($order) || empty($order['id'])) {
            throw new \RuntimeException('orderCreate returned no order.');
        }

        return $order;
    }

    /**
     * @param  list<string>  $tags
     */
    private function addTags(string $orderGid, array $tags): void
    {
        $json = $this->graphql(self::TAGS_ADD_MUTATION, [
            'id' => $orderGid,
            'tags' => $tags,
        ]);
        $this->throwUserErrors($json['data']['tagsAdd'] ?? null, 'tagsAdd');
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function graphql(string $query, array $variables = []): array
    {
        $payload = ['query' => $query];
        if ($variables !== []) {
            $payload['variables'] = $variables;
        }

        $response = Http::timeout(90)->withHeaders([
            'X-Shopify-Access-Token' => $this->token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])->post($this->graphqlUrl(), $payload);

        if (! $response->successful()) {
            throw new \RuntimeException('Shopify HTTP ' . $response->status() . ': ' . $response->body());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new \RuntimeException('Shopify returned an invalid JSON response.');
        }

        if (! empty($json['errors']) && is_array($json['errors'])) {
            $messages = array_map(
                static fn(array $error): string => (string) ($error['message'] ?? 'Unknown GraphQL error'),
                $json['errors']
            );

            throw new \RuntimeException('Shopify GraphQL error: ' . implode('; ', $messages));
        }

        return $json;
    }

    private function graphqlUrl(): string
    {
        return 'https://' . $this->host . '/admin/api/' . $this->apiVersion . '/graphql.json';
    }

    private function throwUserErrors(mixed $block, string $operation): void
    {
        if (! is_array($block)) {
            throw new \RuntimeException($operation . ' returned an unexpected response.');
        }

        $errors = $block['userErrors'] ?? [];
        if (! is_array($errors) || $errors === []) {
            return;
        }

        $messages = [];
        foreach ($errors as $error) {
            if (! is_array($error)) {
                continue;
            }
            $field = $error['field'] ?? null;
            $prefix = is_array($field) && $field !== [] ? implode('.', $field) . ': ' : '';
            $messages[] = $prefix . (string) ($error['message'] ?? 'Unknown user error');
        }

        throw new \RuntimeException($operation . ' user error: ' . implode('; ', $messages));
    }
}
