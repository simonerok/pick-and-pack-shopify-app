# Pick & Pack Shopify App

Bachelor project made in collaboration with Wecode.

This is a Laravel-based embedded Shopify web application for a pick and pack workflow. It runs inside Shopify Admin and gives staff a focused order overview with the most important order details in one place.

The current MVP uses **Shopify as the active data source**. **Webshipper (WS)** and **Business Central (BC)** are not live integrations in the bachelor demo. They are represented with placeholders, disabled actions and fallback states.

## Project Scope

- Shopify development-store data is used for products and orders.
- The final order tabs are **Ready to pack**, **Ready for pickup**, **On hold**, **Upcoming** and **Archived**.
- Shopify orders show customer data, products, addresses, tags, notes, payment status, fulfillment status, quantities and availability.
- WS/BC data is shown only as placeholder, mock or unavailable data.
- Missing WS/BC data must not break the Shopify order overview.
- No production customer data from the client is included.

## Data Sources

| Source         | Status   | Use                                                                                                                               |
| -------------- | -------- | --------------------------------------------------------------------------------------------------------------------------------- |
| Shopify        | Active   | Products, orders, order lines, customers, addresses, tags, notes, payment status, fulfillment status, inventory and availability. |
| WS             | Not live | Placeholder/fallback for shipping, tracking, labels and return labels.                                                            |
| BC             | Not live | Placeholder/fallback for internal order references, GIA/BC fields, dates and BC actions.                                          |
| Local database | Active   | Users, sessions, logs, jobs, activity logs and webhook foundation events.                                                         |

## Test Data

- **Shopify test data**: Real records in the Shopify development store, created manually or with Artisan commands.
- **Placeholder/mock data**: UI text showing where WS/BC values would appear, for example `BC nr: (placeholder)` and `WS nr: (placeholder)`.
- **Unavailable data**: Missing external data shown with fallback text instead of raw technical errors.

## Order Flows

- **Ready to pack**: Paid, open Shopify orders that can be packed based on available product data.
- **Ready for pickup**: Prepared UI tab for pickup workflows. True Shopify pickup orders are not seeded in this demo.
- **On hold**: Orders with the Shopify tag `On hold`. Adding/removing this status updates Shopify directly.
- **Upcoming**: Orders that are not ready yet, for example unpaid orders, custom line orders or unavailable products.
- **Archived**: Closed/archived Shopify orders.

Users can search by order number, customer, email or tags. Search only affects the order overview.

## Shopify Mapping

The app maps Shopify orders into a UI-friendly structure:

- Order number, date, financial status and fulfillment status.
- Customer, email, billing address and shipping address.
- Line items, SKU, product type, variant, quantity, price, GIA/metafield values and availability.
- Tags such as `On hold`, `seed` and demo-specific tags.
- Line item properties such as gift note and ring size.

WS/BC enrichment points are present in the UI, but are placeholders or disabled actions in the current demo.

## Tech Stack

- Laravel 12
- PHP 8.4+
- Laravel Breeze
- Blade, Livewire, Volt and Alpine.js
- Tailwind CSS and Vite
- Shopify API PHP library and Shopify CLI
- SQLite
- Redis queues
- Laravel Horizon / Laravel queue worker
- Laravel Telescope
- Spatie Activity Log
- Mailgun
- PHPUnit
- PHP_CodeSniffer

## Requirements

- PHP 8.4+
- Composer
- Node.js and npm
- Shopify Partner account
- Shopify development store
- Shopify CLI
- Redis for queued emails
- Public tunnel, for example ngrok

## Setup

From the project root:

```shell
npm install
```

From `web`:

```shell
cd web
composer install
npm install
cp .env.example .env
php artisan key:generate
New-Item -ItemType File database/database.sqlite
php artisan migrate
npm run build
```

Create the SQLite file with:

```shell
touch database/database.sqlite
```

## Environment

Important values in `web/.env`:

```env
APP_URL=https://your-ngrok-url
HOST=https://your-ngrok-url
DB_CONNECTION=sqlite

SHOPIFY_STORE_DOMAIN=your-dev-store.myshopify.com
SHOPIFY_ACCESS_TOKEN=your-admin-api-token
SHOPIFY_API_VERSION=2026-07
SHOPIFY_API_SECRET=your-shopify-app-secret

SHOPIFY_ORDERS_LOAD_EXTERNAL_DATA=false
VITE_APP_STATUS=Test

SESSION_DRIVER=file
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=none

TELESCOPE_ENABLED=true
ACTIVITY_LOGGER_ENABLED=true
```

WS/BC environment variables may exist, but they are not required for the bachelor demo.

## Shopify App

Active config:

```shell
shopify.app.pick-and-pack-app.toml
```

Run the local Shopify preview:

```shell
shopify app dev --config=pick-and-pack-app --tunnel-url https://bagginess-gentile-explore.ngrok-free.dev:80
```

Deploy config changes:

```shell
shopify app deploy --config shopify.app.pick-and-pack-app.toml
```

When scopes change, deploy/release the new app version, reinstall the app in the development store and update `SHOPIFY_ACCESS_TOKEN`.

## Shopify Scopes

```text
read_orders
write_orders
read_products
write_products
read_inventory
write_inventory
read_locations
read_merchant_managed_fulfillment_orders
write_merchant_managed_fulfillment_orders
```

## Test User

Create a local admin user:

```shell
cd web
php artisan tinker
```

```php
\App\Models\User::updateOrCreate(
    ['email' => 'example@email.com'],
    [
        'name' => 'Admin',
        'password' => bcrypt('password'),
        'role' => 'super_admin',
    ]
);
```

## Shopify Test Data

All seed commands create real records in the connected Shopify development store. Run dry-run first.

Seed products:

```shell
php artisan shopify:seed-test-products --dry-run --count=5
php artisan shopify:seed-test-products --count=5
```

Seed mixed order states:

```shell
php artisan shopify:seed-test-orders --dry-run --count=30
php artisan shopify:seed-test-orders --count=30
```

Continue from a later seed plan:

```shell
php artisan shopify:seed-test-orders --start=19 --count=12
```

Seed extra **Ready to pack** demo orders:

```shell
php artisan shopify:seed-ready-to-pack-orders --dry-run --count=15
php artisan shopify:seed-ready-to-pack-orders --count=15
```

Continue extra ready orders:

```shell
php artisan shopify:seed-ready-to-pack-orders --start=5 --count=10
```

## Test Mode

The app runs in test mode unless `VITE_APP_STATUS=Production`.

In test mode:

- WS label and return-label creation is disabled.
- BC create/update actions are disabled.
- Shopify test orders can still be loaded.
- WS/BC placeholders and fallback states are shown.

## Error Handling

The UI should not show raw technical errors. Shopify permission/API errors are mapped to short user-facing messages, while technical details remain available in Laravel logs, Telescope and activity logs.

Missing WS/BC data is handled separately from Shopify order failure.

## Webhook Foundation

The app has a basic Shopify webhook receiver:

```text
POST /api/webhooks
```

It verifies Shopify HMAC signatures and stores received events in `shopify_webhook_events`.

This is a foundation only. It does not register webhook subscriptions in Shopify and does not update the UI in real time.

## Authentication and Email

- Laravel Breeze handles email/password login.
- Roles are `super_admin` and `coworker`.
- Super admins can invite coworkers by email.
- Mailgun sends coworker invite and password reset emails.
- Emails are queued through Redis.

On Windows, process queued emails with:

```shell
cd web
php artisan queue:work redis --queue=default --tries=3 --timeout=120
```

## Debugging and Logging

- Telescope: `/telescope`
- Horizon: `/horizon`
- Activity logs: `activity_log` table

Telescope and Horizon are protected by allowlisted gates in:

- `web/app/Providers/TelescopeServiceProvider.php`
- `web/app/Providers/HorizonServiceProvider.php`

## Database Tables

Current local database tables:

| Table                    | Purpose                                  |
| ------------------------ | ---------------------------------------- |
| `activity_log`           | Spatie activity log records.             |
| `failed_jobs`            | Failed queue jobs.                       |
| `migrations`             | Laravel migration history.               |
| `password_reset_tokens`  | Password reset tokens.                   |
| `sessions`               | Shopify/app session data.                |
| `shop_user`              | Relationship between shops and users.    |
| `shopify_webhook_events` | Stored webhook foundation/test events.   |
| `shops`                  | Connected shop records.                  |
| `sqlite_sequence`        | SQLite internal auto-increment tracking. |
| `telescope_entries`      | Telescope debug entries.                 |
| `telescope_entries_tags` | Telescope entry tags.                    |
| `telescope_monitoring`   | Telescope watched tags/monitoring.       |
| `users`                  | App users and roles.                     |

## Quality Checks

Run linting from `web`:

```shell
composer lint
```

The GitHub Actions CI workflow also runs `composer lint` on push and pull request using PHP 8.4.

Run backend tests locally from `web`:

```shell
php artisan test
```

The tests use in-memory SQLite and fake external API responses. They do not call real Shopify, WS or BC services.

## Known Limitations

- The app is built for one Shopify development store.
- Shopify is the only active external data source.
- WS and BC are not live integrations.
- True Shopify pickup orders are not seeded.
- Webhooks are implemented as a receiver foundation, not real-time synchronization.
- The project is a bachelor MVP only.
