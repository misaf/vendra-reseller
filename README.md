# Vendra Reseller

The reseller domain and self-service Filament panel for managing and billing
multiple Vendra stores.

## Features

- A tenantless Filament panel scoped to one reseller.
- Store provisioning and management within plan limits.
- Subscription, wallet, and account lifecycle actions.

## Requirements

PHP 8.4+ and Laravel 13, with Filament 5 for panel integration.
See [`composer.json`](composer.json) for dependency constraints.

Reseller registration requires a username, email address, and password.
Store provisioning requires a username for the store administrator.

## Installation

```bash
composer require misaf/vendra-reseller
php artisan vendor:publish --tag=vendra-reseller-migrations
php artisan migrate
```

## Usage

Create a reseller through the console or the domain action. It creates the
tenantless main account and starts a subscription on the selected plan.

```php
use Misaf\VendraReseller\Actions\CreateResellerAction;

['reseller' => $reseller] = app(CreateResellerAction::class)->execute(
    plan: $plan,
    username: 'acme',
    email: 'user@acme.test',
    password: $password,
);
```

The main account can sign in to the `reseller.` subdomain of the central host
while the reseller is active. Its panel only shows that reseller's stores.

## Further reading

[Main accounts, billing, offboarding, and panel configuration](docs/reseller-lifecycle.md)

## Development checks

From the Vendra monorepo root, run `php artisan test --parallel --compact --testsuite=vendra-reseller`.

## License

MIT. See [LICENSE](LICENSE).
