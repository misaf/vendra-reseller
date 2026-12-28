<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Misaf\VendraReseller\Actions\OffboardResellerAction;
use Misaf\VendraReseller\Filament\Pages\Auth\Login;
use Misaf\VendraReseller\Filament\Pages\Auth\Register;
use Misaf\VendraReseller\Filament\Resources\Stores\Pages\CreateStore;
use Misaf\VendraReseller\Filament\Resources\Stores\Pages\EditStore;
use Misaf\VendraReseller\Filament\Resources\Stores\Pages\ListStores;
use Misaf\VendraReseller\Filament\Resources\Stores\Pages\ViewStore;
use Misaf\VendraReseller\Filament\Resources\Stores\RelationManagers\DomainsRelationManager;
use Misaf\VendraReseller\Filament\Resources\Stores\StoreResource;
use Misaf\VendraReseller\Filament\Resources\Stores\Widgets\StoreStatusOverview;
use Misaf\VendraReseller\Filament\Widgets\LatestStores;
use Misaf\VendraReseller\Filament\Widgets\PlanSummary;
use Misaf\VendraReseller\Filament\Widgets\StoresNeedingAttention;
use Misaf\VendraReseller\Models\Reseller;
use Misaf\VendraStore\Enums\StorefrontDeploymentStatus;
use Misaf\VendraStore\Enums\StorefrontDesiredState;
use Misaf\VendraStore\Enums\StoreStatus;
use Misaf\VendraStore\Filament\Widgets\StorePlanUsage;
use Misaf\VendraStore\Models\Store;
use Misaf\VendraStore\Models\StoreDomain;
use Misaf\VendraStore\Models\StorefrontDeployment;
use Misaf\VendraStore\Models\StorefrontImage;
use Misaf\VendraStore\Settings\StoreCreationSettings;
use Misaf\VendraSubscription\Models\Plan;
use Misaf\VendraSubscription\Models\Subscription;
use Misaf\VendraSupport\Enums\PlanLimit;
use Misaf\VendraSupport\Tenancy\Events\TenantProvisioned;
use Misaf\VendraUser\Filament\Pages\Auth\EditProfile;
use Misaf\VendraUser\Models\User;

use function Livewire\invade;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Event::fake([TenantProvisioned::class]);
    Artisan::shouldReceive('call')->andReturn(0);
    Config::set('container.drivers.docker.host', 'http://provisioner:8080');
    fakeDockerEngine();
});

function resellerUser(Reseller $reseller, array $attributes = []): User
{
    $user = User::factory()->create([
        'tenant_id' => null,
        ...$attributes,
    ]);

    $reseller->user()->associate($user)->save();

    return $user;
}

function actAsResellerUser(Reseller $reseller): User
{
    $user = resellerUser($reseller);
    actingAs($user, 'reseller');
    Filament::setCurrentPanel(Filament::getPanel('reseller'));

    return $user;
}

function resellerStorefrontFormData(): array
{
    return [
        'storefront_image_id' => StorefrontImage::factory()->active()->create()->id,
        'storefront_slug' => 'acme-flowers',
    ];
}

it('uses the package table presentation conventions for stores', function (): void {
    $reseller = Reseller::factory()->active()->create();
    actAsResellerUser($reseller);

    $component = livewire(ListStores::class)
        ->assertTableColumnExists('row')
        ->assertTableColumnExists('created_at')
        ->assertTableColumnExists('updated_at');
    $table = $component->instance()->getTable();

    expect($table->getDescription())->toBe(__('vendra-reseller::tables.description.stores'))
        ->and($table->getEmptyStateHeading())->toBe(__('vendra-reseller::tables.empty_state.heading.stores'))
        ->and($table->getEmptyStateDescription())->toBe(__('vendra-reseller::tables.empty_state.description.stores'))
        ->and($table->getEmptyStateIcon())->toBe(Heroicon::OutlinedGlobeAlt)
        ->and($table->getFiltersLayout())->toBe(FiltersLayout::AboveContentCollapsible);
});

it('globally searches only the authenticated reseller stores', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $otherReseller = Reseller::factory()->active()->create();
    actAsResellerUser($reseller);

    $store = Store::factory()->create([
        'reseller_id' => $reseller->getKey(),
        'name' => 'Owned Search Property',
    ]);
    $otherStore = Store::factory()->create([
        'reseller_id' => $otherReseller->getKey(),
        'name' => 'Other Search Property',
    ]);
    StoreDomain::factory()->for($store)->primary()->create([
        'name' => 'owned-global-search.test',
    ]);

    $result = StoreResource::getGlobalSearchResults('owned-global-search.test')->sole();
    $action = Arr::get($result->actions, 0);

    expect($result->title)->toBe($store->name)
        ->and($result->url)->toBe(StoreResource::getUrl('view', ['record' => $store]))
        ->and($result->details)->toBe([
            __('vendra-reseller::attributes.domain') => 'owned-global-search.test',
        ])
        ->and($action->getLabel())->toBe(__('vendra-reseller::attributes.admin_url'))
        ->and($action->getUrl())->toBe(
            'https://'.$store->slug.'.admin.'.Config::string('vendra-tenant.central_host'),
        )
        ->and($action->shouldOpenUrlInNewTab())->toBeTrue()
        ->and(StoreResource::getGlobalSearchResults($otherStore->name))->toBeEmpty()
        ->and(Filament::getCurrentPanel()?->getGlobalSearchKeyBindings())->toBe([
            'command+k',
            'ctrl+k',
        ]);
});

it('uses a store overview as the reseller record landing page', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $store = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'name' => 'Acme Flowers']);
    StoreDomain::factory()->for($store)->primary()->create(['name' => 'acme.test']);
    StorefrontDeployment::factory()->for($store)->create(['domain' => 'shop.acme.test', 'desired_state' => StorefrontDesiredState::Stopped]);
    actAsResellerUser($reseller);

    livewire(ListStores::class)
        ->assertActionVisible(TestAction::make('view')->table($store));

    livewire(ViewStore::class, ['record' => $store->getKey()])
        ->assertOk()
        ->assertSee('Acme Flowers')
        ->assertSee('acme.test')
        ->assertSee(StorefrontDesiredState::Stopped->getLabel());
});

it('lets a reseller edit store details without exposing protected billing or provisioning fields', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $otherReseller = Reseller::factory()->active()->create();
    $store = Store::factory()->active()->create([
        'reseller_id' => $reseller->getKey(),
        'name' => 'Original store',
    ]);
    $originalSlug = $store->slug;
    actAsResellerUser($reseller);

    livewire(EditStore::class, ['record' => $store->getKey()])
        ->assertFormFieldDoesNotExist('storefront_mobile_phone')
        ->fillForm([
            'name' => 'Updated store',
            'description' => 'Customer-facing store details.',
            'slug' => 'protected-slug',
            'reseller_id' => $otherReseller->getKey(),
            'active' => false,
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $store->refresh();

    expect($store->name)->toBe('Updated store')
        ->and($store->description)->toBe('Customer-facing store details.')
        ->and($store->slug)->toBe($originalSlug)
        ->and($store->reseller_id)->toBe($reseller->getKey())
        ->and($store->active)->toBeTrue();
});

it('does not resolve another reseller store on view or edit pages', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $otherStore = Store::factory()->create(['reseller_id' => Reseller::factory()->active()->create()->getKey()]);
    actAsResellerUser($reseller);

    $this->get(StoreResource::getUrl('view', ['record' => $otherStore]))->assertNotFound();
    $this->get(StoreResource::getUrl('edit', ['record' => $otherStore]))->assertNotFound();
});

it('uses the Vendra logo in light and dark modes', function (): void {
    $panel = Filament::getPanel('reseller');

    expect($panel->getBrandName())->toBe('Vendra Reseller')
        ->and($panel->getBrandLogo())->toBe(asset('images/vendra-logo.svg'))
        ->and($panel->getDarkModeBrandLogo())->toBe(asset('images/vendra-logo-dark.svg'))
        ->and($panel->getBrandLogoHeight())->toBe('2rem');
});

it('renders the reseller login without a current tenant', function (): void {
    $this->get('https://reseller.vendra.test/login')->assertSuccessful();
});

it('renders reseller password recovery without a current tenant', function (): void {
    $this->get('https://reseller.vendra.test/password-reset/request')->assertSuccessful();
});

it('renders reseller registration without a current tenant', function (): void {
    $this->get('https://reseller.vendra.test/register')->assertSuccessful();
});

it('verifies the authenticated reseller user from a signed email link', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $user = resellerUser($reseller, ['email_verified_at' => null]);
    actingAs($user, 'reseller');

    $verificationUrl = URL::temporarySignedRoute(
        'filament.reseller.auth.email-verification.verify',
        now()->addHour(),
        [
            'id' => $user->getKey(),
            'hash' => sha1($user->getEmailForVerification()),
        ],
    );

    $this->get($verificationUrl)->assertRedirect();

    expect($user->fresh()?->hasVerifiedEmail())->toBeTrue();
});

it('registers a reseller with an initial subscription', function (): void {
    Notification::fake();
    $plan = Plan::factory()->active()->maxUnits(2)->create();
    Filament::setCurrentPanel(Filament::getPanel('reseller'));

    livewire(Register::class)
        ->fillForm([
            'email' => 'new@reseller.test',
            'password' => 'Secure123',
            'passwordConfirmation' => 'Secure123',
            'plan_id' => $plan->getKey(),
        ])
        ->call('register')
        ->assertHasNoFormErrors();

    $user = User::query()->where('email', 'new@reseller.test')->sole();
    $reseller = Reseller::forUser($user);

    expect(auth('reseller')->id())->toBe($user->getKey())
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->tenant_id)->toBeNull()
        ->and($user->canAccessPanel(Filament::getPanel('reseller')))->toBeTrue()
        ->and(Hash::check('Secure123', $user->password))->toBeTrue()
        ->and($user->username)->toBeNull()
        ->and($reseller?->displayName())->toBe('new@reseller.test')
        ->and($reseller?->activeSubscription()?->plan_id)->toBe($plan->getKey());
});

it('rejects inactive plans during reseller registration', function (): void {
    $plan = Plan::factory()->create(['active' => false]);
    Filament::setCurrentPanel(Filament::getPanel('reseller'));

    livewire(Register::class)
        ->fillForm([
            'email' => 'new@reseller.test',
            'password' => 'Secure123',
            'passwordConfirmation' => 'Secure123',
            'plan_id' => $plan->getKey(),
        ])
        ->call('register')
        ->assertHasFormErrors(['plan_id']);

    expect(Reseller::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(0);
});

it('allows a reseller user to open the reseller dashboard without a current tenant', function (): void {
    $reseller = Reseller::factory()->active()->create();

    actingAs(resellerUser($reseller), 'reseller');

    $this->get('https://reseller.vendra.test')->assertSuccessful();
});

it('allows a tenant-independent reseller user to sign in', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $user = resellerUser($reseller, ['email' => 'user@reseller.test']);
    Filament::setCurrentPanel(Filament::getPanel('reseller'));

    livewire(Login::class)
        ->fillForm([
            'email' => 'user@reseller.test',
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(auth('reseller')->id())->toBe($user->getKey())
        ->and(auth()->id())->toBeNull();
});

it('renders the reseller dashboard with its widgets for a user', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(3))->create();
    $store = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);
    StoreDomain::factory()->for($store)->primary()->create(['name' => 'shop.test']);

    actAsResellerUser($reseller);

    livewire(PlanSummary::class)
        ->assertOk()
        ->assertSee('1 / 3');

    livewire(LatestStores::class)
        ->call('loadTable')
        ->assertOk()
        ->assertCanSeeTableRecords([$store]);
});

it('scopes operational store and deployment filters to the authenticated reseller', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $otherReseller = Reseller::factory()->active()->create();
    $failedStore = Store::factory()->provisioningFailed()->create(['reseller_id' => $reseller->getKey()]);
    $readyStore = Store::factory()->active()->create(['reseller_id' => $reseller->getKey()]);
    $otherFailedStore = Store::factory()->provisioningFailed()->create(['reseller_id' => $otherReseller->getKey()]);
    StorefrontDeployment::factory()->for($failedStore)->create(['status' => StorefrontDeploymentStatus::Failed]);
    StorefrontDeployment::factory()->for($readyStore)->create(['status' => StorefrontDeploymentStatus::Ready]);
    StorefrontDeployment::factory()->for($otherFailedStore)->create(['status' => StorefrontDeploymentStatus::Failed]);

    actAsResellerUser($reseller);

    livewire(ListStores::class)
        ->call('loadTable')
        ->filterTable('status', StoreStatus::Failed->value)
        ->assertCanSeeTableRecords([$failedStore])
        ->assertCanNotSeeTableRecords([$readyStore, $otherFailedStore])
        ->resetTableFilters()
        ->filterTable('storefront_status', StorefrontDeploymentStatus::Ready->value)
        ->assertCanSeeTableRecords([$readyStore])
        ->assertTableColumnFormattedStateSet('storefront_status', StorefrontDeploymentStatus::Ready->getLabel(), $readyStore)
        ->assertCanNotSeeTableRecords([$failedStore, $otherFailedStore]);
});

it('shows reseller quota and operational counts without platform-wide data', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $otherReseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(3))->create();
    Store::factory()->active()->create(['reseller_id' => $reseller->getKey()]);
    Store::factory()->provisioningFailed()->create(['reseller_id' => $reseller->getKey()]);
    Store::factory()->active()->count(2)->create(['reseller_id' => $otherReseller->getKey()]);

    actAsResellerUser($reseller);

    livewire(PlanSummary::class)
        ->assertOk()
        ->assertSee('2 / 3')
        ->assertSee(__('vendra-reseller::attributes.remaining_stores').': 1')
        ->assertSee(__('vendra-reseller::attributes.active_stores'));

    livewire(StoresNeedingAttention::class)
        ->call('loadTable')
        ->assertCanSeeTableRecords(Store::query()->where('reseller_id', $reseller->getKey())->withStatus(StoreStatus::Failed)->get());
});

it('hides store widgets until the reseller has a store', function (): void {
    $reseller = Reseller::factory()->active()->create();

    actAsResellerUser($reseller);

    expect(StoresNeedingAttention::canView())->toBeFalse()
        ->and(LatestStores::canView())->toBeFalse();
});

it('grants reseller panel access only to reseller users', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $user = resellerUser($reseller);
    $regular = vendraTestingModelFactory(testUserModel())->forTenant(createTestTenant())->create();

    $panel = Filament::getPanel('reseller');

    expect($user->canAccessPanel($panel))->toBeTrue()
        ->and($regular->canAccessPanel($panel))->toBeFalse();
});

it('derives reseller panel access from the reseller, not the identity', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $user = resellerUser($reseller);

    $panel = Filament::getPanel('reseller');

    expect($user->canAccessPanel($panel))->toBeTrue()
        ->and(Reseller::forUser($user)?->is($reseller))->toBeTrue();

    $reseller->forceFill(['active' => false])->save();

    expect($user->canAccessPanel($panel))->toBeFalse()
        ->and(Reseller::forUser($user)?->is($reseller))->toBeTrue()
        ->and(User::query()->find($user->getKey()))->not->toBeNull();
});

/*
 | The platform freeze is the shared half of the gate: `vendra-store` owns the
 | rule and the console edits it, so closing it there closes reseller creation
 | too — without this package ever pointing at `misaf/vendra-console`.
 */
it('closes reseller store creation while the platform freeze is on', function (): void {
    $reseller = Reseller::factory()->create(['active' => true]);
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(2))->create();

    actAsResellerUser($reseller);

    expect(StoreResource::canCreate())->toBeTrue();

    resolve(StoreCreationSettings::class)->fill(['open' => false])->save();

    expect(StoreResource::canCreate())->toBeFalse();
});

it('locks an inactive reseller out of the panel and its store operations', function (): void {
    $reseller = Reseller::factory()->create(['active' => false]);
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(2))->create();
    $store = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);

    $user = actAsResellerUser($reseller);

    expect($user->canAccessPanel(Filament::getPanel('reseller')))->toBeFalse()
        ->and(StoreResource::canCreate())->toBeFalse();

    livewire(ListStores::class)
        ->assertActionHidden(TestAction::make('delete')->table($store));

    livewire(DomainsRelationManager::class, ['ownerRecord' => $store, 'pageClass' => EditStore::class])
        ->assertActionHidden(TestAction::make('addDomainAlias')->table());
});

it('disables adding a domain alias once the store reaches the plan domain limit', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(2)->withLimits([PlanLimit::DomainsPerStore->value => 1]))->create();
    $fullStore = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);
    StoreDomain::factory()->for($fullStore)->primary()->create();
    $roomyStore = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);

    actAsResellerUser($reseller);

    livewire(DomainsRelationManager::class, ['ownerRecord' => $fullStore, 'pageClass' => EditStore::class])
        ->assertActionDisabled(TestAction::make('addDomainAlias')->table());

    livewire(DomainsRelationManager::class, ['ownerRecord' => $roomyStore, 'pageClass' => EditStore::class])
        ->assertActionEnabled(TestAction::make('addDomainAlias')->table());
});

it('shows each store usage against the plan limits', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(2)->withLimits([PlanLimit::DomainsPerStore->value => 3]))->create();
    $store = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);
    StoreDomain::factory()->for($store)->primary()->create();
    StoreDomain::factory()->for($store)->active()->create();

    actAsResellerUser($reseller);

    livewire(ListStores::class)
        ->call('loadTable')
        ->assertTableColumnStateSet('usage_'.PlanLimit::DomainsPerStore->value, '2 / 3', $store);
});

it('shows a user only their own reseller stores', function (): void {
    $resellerA = Reseller::factory()->active()->create();
    $resellerB = Reseller::factory()->active()->create();
    $storeA = Store::factory()->create(['reseller_id' => $resellerA->getKey(), 'active' => true]);
    $storeB = Store::factory()->create(['reseller_id' => $resellerB->getKey(), 'active' => true]);

    actAsResellerUser($resellerA);

    livewire(ListStores::class)
        ->call('loadTable')
        ->assertCanSeeTableRecords([$storeA])
        ->assertCanNotSeeTableRecords([$storeB]);
});

/*
 | Offboarding soft-deletes the Reseller but leaves the user's canonical
 | identity — and its membership — able to sign in. A scope written as
 | `where('reseller_id', $maybeNull)` becomes `whereNull` in that state —
 | which is every store the platform owns directly.
 */
it('shows a user nothing once their reseller is gone, platform stores included', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $ownedStore = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);
    $platformStore = Store::factory()->create(['reseller_id' => null, 'active' => true]);

    actAsResellerUser($reseller);
    resolve(OffboardResellerAction::class)->execute($reseller, 'Contract ended.');

    expect(StoreResource::currentResellerId())->toBeNull()
        ->and(StoreResource::getEloquentQuery()->count())->toBe(0)
        ->and(StoreResource::getGlobalSearchResults($platformStore->name))->toBeEmpty();

    livewire(ListStores::class)
        ->call('loadTable')
        ->assertCanNotSeeTableRecords([$ownedStore, $platformStore]);
});

it("keeps platform-owned stores out of an active user's panel", function (): void {
    $reseller = Reseller::factory()->active()->create();
    $ownedStore = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);
    $platformStore = Store::factory()->create(['reseller_id' => null, 'active' => true]);

    actAsResellerUser($reseller);

    expect(StoreResource::getEloquentQuery()->pluck('id')->all())->toBe([$ownedStore->id]);

    livewire(ListStores::class)
        ->call('loadTable')
        ->assertCanSeeTableRecords([$ownedStore])
        ->assertCanNotSeeTableRecords([$platformStore]);
});

it('lets a user create a store within the plan limit', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(2))->create();

    actAsResellerUser($reseller);

    livewire(CreateStore::class)
        ->fillForm([
            'domain' => 'acme.test',
            'email' => 'admin@gmail.com',
            ...resellerStorefrontFormData(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    assertDatabaseHas('stores', [
        'name' => 'Acme',
        'reseller_id' => $reseller->getKey(),
    ]);
    assertDatabaseHas('users', [
        'username' => 'admin',
        'email' => 'admin@gmail.com',
    ]);
    $deployment = StorefrontDeployment::query()->where('slug', 'acme-flowers')->firstOrFail();
    expect(Arr::get($deployment->configuration, 'contact.email'))->toBe('contact@acme.test')
        ->and(Arr::get($deployment->configuration, 'contact.mobilePhone'))->toBe('00000000000');
});

it('allows a reseller to create a Persian-only storefront', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(2))->create();
    actAsResellerUser($reseller);

    livewire(CreateStore::class)
        ->fillForm([
            ...resellerStorefrontFormData(),
            'domain' => 'persian-only.test',
            'email' => 'admin@persian-only.test',
            'storefront_default_locale' => 'fa',
            'storefront_name_fa' => 'باغ رز',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $deployment = StorefrontDeployment::query()->sole();
    expect($deployment->configuration['localization'])->toBe([
        'defaultLocale' => 'fa', 'enabledLocales' => ['fa'], 'multilingual' => false,
    ])->and($deployment->configuration['name'])->toBe(['fa' => 'باغ رز']);
});

it('requires only storefront identity when a reseller creates a store', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(2))->create();
    actAsResellerUser($reseller);

    livewire(CreateStore::class)
        ->fillForm([
            'domain' => 'required-storefront.test',
            'email' => 'admin@required-storefront.test',
        ])
        ->call('create')
        ->assertHasFormErrors([
            'storefront_slug' => 'required',
            'storefront_image_id' => 'required',
        ]);
});

it('lets a user soft-delete their own store', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $store = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);

    actAsResellerUser($reseller);

    livewire(ListStores::class)
        ->callAction(TestAction::make('delete')->table($store))
        ->assertHasNoErrors();

    expect($store->fresh()?->trashed())->toBeTrue();
});

it('lets a user add and remove a domain alias while the primary domain stays', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active())->create();
    $store = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);
    StoreDomain::factory()->for($store)->primary()->create(['name' => 'main.test']);

    actAsResellerUser($reseller);

    $domains = livewire(DomainsRelationManager::class, ['ownerRecord' => $store, 'pageClass' => EditStore::class])
        ->loadTable()
        ->callAction(TestAction::make('addDomainAlias')->table(), ['domain' => 'alias.test'])
        ->assertHasNoFormErrors();

    $alias = $store->aliasDomains()->sole();

    $domains->callAction(TestAction::make('removeDomainAlias')->table($alias))
        ->assertNotified(__('vendra-store::messages.domain_alias_removed'));

    expect($store->aliasDomains()->exists())->toBeFalse()
        ->and($store->primaryDomain()->value('name'))->toBe('main.test')
        ->and($store->execute(fn () => $store->storeDomains()->onlyTrashed()->where('name', 'alias.test')->exists()))->toBeTrue();
});

it('validates the alias domain format and active-domain uniqueness', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active())->create();
    $store = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);
    StoreDomain::factory()->for($store)->primary()->create(['name' => 'current.test']);

    $other = Store::factory()->create();
    StoreDomain::factory()->for($other)->primary()->create(['name' => 'taken.test']);

    actAsResellerUser($reseller);

    livewire(DomainsRelationManager::class, ['ownerRecord' => $store, 'pageClass' => EditStore::class])
        ->callAction(TestAction::make('addDomainAlias')->table(), ['domain' => 'not a domain'])
        ->assertHasFormErrors(['domain' => 'regex']);

    livewire(DomainsRelationManager::class, ['ownerRecord' => $store, 'pageClass' => EditStore::class])
        ->callAction(TestAction::make('addDomainAlias')->table(), ['domain' => 'taken.test'])
        ->assertHasFormErrors(['domain' => 'unique']);
});

it('blocks a user from exceeding the plan limit', function (): void {
    $reseller = Reseller::factory()->active()->create();
    Subscription::factory()->forSubscriber($reseller)->for(Plan::factory()->active()->maxUnits(1))->create();
    Store::factory()->create(['reseller_id' => $reseller->getKey()]);

    actAsResellerUser($reseller);

    livewire(CreateStore::class)
        ->fillForm([
            'domain' => 'second.test',
            'email' => 'admin@second.test',
        ])
        ->call('create');

    assertDatabaseMissing('store_domains', ['name' => 'second.test']);
});

it('changes the reseller password through the user password action', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $user = actAsResellerUser($reseller);
    $user->forceFill(['password' => Hash::make('old-password'), 'remember_token' => 'old-token'])->save();

    livewire(EditProfile::class)
        ->fillForm([
            'password' => 'new-password-123',
            'passwordConfirmation' => 'new-password-123',
            'currentPassword' => 'old-password',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $user->refresh();

    expect(Hash::check('new-password-123', $user->password))->toBeTrue()
        ->and($user->remember_token)->not->toBe('old-token');
});

it('offers only free plans at registration', function (): void {
    $free = Plan::factory()->create(['active' => true]);
    $paid = Plan::factory()->priced(5_000)->create(['active' => true]);
    Filament::setCurrentPanel(Filament::getPanel('reseller'));

    livewire(Register::class)
        ->assertFormFieldExists('plan_id', fn (Select $field): bool => array_keys($field->getOptions()) === [$free->getKey()])
        ->fillForm([
            'email' => 'paid@reseller.test',
            'password' => 'Secure123',
            'passwordConfirmation' => 'Secure123',
            'plan_id' => $paid->getKey(),
        ])
        ->call('register')
        ->assertHasFormErrors(['plan_id']);
});

it('lets a store administrator register as a reseller with the same email', function (): void {
    $plan = Plan::factory()->create(['active' => true]);
    User::factory()->create([
        'tenant_id' => createTestTenant()->getKey(),
        'username' => 'shared_name',
        'email' => 'shared@reseller.test',
    ]);
    forgetCurrentTestTenant();
    Filament::setCurrentPanel(Filament::getPanel('reseller'));

    livewire(Register::class)
        ->fillForm([
            'email' => 'shared@reseller.test',
            'password' => 'Secure123',
            'passwordConfirmation' => 'Secure123',
            'plan_id' => $plan->getKey(),
        ])
        ->call('register')
        ->assertHasNoFormErrors();
});

it('offboards a deleted store and still allows it while store creation is frozen', function (): void {
    $reseller = Reseller::factory()->active()->create();
    $store = Store::factory()->create(['reseller_id' => $reseller->getKey(), 'active' => true]);
    resolve(StoreCreationSettings::class)->fill(['open' => false])->save();

    actAsResellerUser($reseller);

    livewire(ListStores::class)
        ->callAction(TestAction::make('delete')->table($store))
        ->assertHasNoErrors();

    $trashed = Store::query()->withTrashed()->findOrFail($store->getKey());

    expect($trashed->trashed())->toBeTrue()
        ->and($trashed->metadata('offboarding.previous_active'))->toBeTrue();
});

it('serves the panel on the reseller subdomain of the central host', function (): void {
    expect(Filament::getPanel('reseller')->getDomains())
        ->toBe(['reseller.'.Config::string('vendra-tenant.central_host')]);
});

it("counts only the reseller's own stores by status above the store list", function (): void {
    $reseller = Reseller::factory()->active()->create();
    Store::factory()->active()->create(['reseller_id' => $reseller->getKey()]);
    $failing = Store::factory()->active()->create(['reseller_id' => $reseller->getKey()]);
    StorefrontDeployment::factory()->for($failing)->create(['status' => StorefrontDeploymentStatus::Failed]);
    Store::factory()->provisioningFailed()->create(['reseller_id' => $reseller->getKey()]);
    Store::factory()->active()->count(3)->create();

    actAsResellerUser($reseller);

    $stats = collect(invade(livewire(StoreStatusOverview::class)->instance())->getStats())
        ->mapWithKeys(fn (Stat $stat): array => [(string) $stat->getLabel() => $stat->getValue()]);

    expect($stats->get(StoreStatus::Active->getLabel()))->toBe(2)
        ->and($stats->get(StoreStatus::Failed->getLabel()))->toBe(1)
        ->and($stats->get(__('vendra-store::attributes.failed_storefronts')))->toBe(1);
});

it("shows a store's plan usage on its view page only when the plan limits it", function (): void {
    $reseller = Reseller::factory()->active()->create();
    $plan = Plan::factory()->active()->maxUnits(2)->create();
    Subscription::factory()->forSubscriber($reseller)->for($plan)->create();
    $store = Store::factory()->active()->create(['reseller_id' => $reseller->getKey()]);
    StoreDomain::factory()->for($store)->primary()->create();

    actAsResellerUser($reseller);

    expect(invade(livewire(ViewStore::class, ['record' => $store->getKey()])->instance())->getHeaderWidgets())->toBe([]);

    $plan->update(['limits' => [PlanLimit::DomainsPerStore->value => 3]]);

    expect(invade(livewire(ViewStore::class, ['record' => $store->getKey()])->instance())->getHeaderWidgets())->toBe([StorePlanUsage::class]);

    livewire(StorePlanUsage::class, ['record' => $store])
        ->assertSee(PlanLimit::DomainsPerStore->getLabel())
        ->assertSee('1 / 3');
});
