<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Contracts\CustomerSiteAccess;
use App\Exceptions\CustomerDomainDependencyConflictException;
use App\Exceptions\DuplicateResourceException;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\CustomerSiteSchema;
use App\Services\CustomerSiteService;
use App\Services\EstablishmentSchema;
use App\Services\EstablishmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses()->group('serial');

beforeEach(function (): void {
    $this->schema = 'customer_site_'.bin2hex(random_bytes(8));
    $this->originalSearchPath = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$this->schema);
    config(['database.connections.pgsql.search_path' => $this->schema]);
    DB::purge();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Schema::hasColumn('customers', 'legal_entity_id'))->toBeTrue()
        ->and(Schema::hasColumn('sites', 'access_instructions'))->toBeTrue();
    // The actual shared baseline supplies tenant, keys, audit and retained
    // dependent tables. Run the target definitions on a clean domain.
    expect(DB::scalar('SELECT current_schema()'))->toBe($this->schema);
    DB::statement('DROP TABLE sites, customer_establishments, customers, establishments CASCADE');
    app(EstablishmentSchema::class)->apply();
    app(CustomerSiteSchema::class)->apply();
    app(CustomerSiteSchema::class)->constrainCostCenters();

    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();
    $this->tenant = Tenant::factory()->create();
    $this->foreign = Tenant::factory()->create();
    $this->address = ['street' => 'Hafenstraße', 'house_number' => '12 a', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE'];
    $branches = app(EstablishmentService::class);
    $this->harbour = $branches->create($this->tenant->id, 'Harbour', 'HB', $this->address)->establishment_id;
    $this->warehouse = $branches->create($this->tenant->id, 'Warehouse', 'WH', $this->address)->establishment_id;
    $this->foreignBranch = $branches->create($this->foreign->id, 'Foreign', 'F', $this->address)->establishment_id;

});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
    DB::purge();
    config(['database.connections.pgsql.search_path' => $this->originalSearchPath]);
    DB::statement('DROP SCHEMA '.$this->schema.' CASCADE');
});

final class CustomerSiteTestAccess implements CustomerSiteAccess
{
    /** @var list<string> */
    public array $tenantPermissions = [];

    /** @var array<string, list<array<string, string>>> */
    public array $targetPermissions = [];

    /** @var array<string, list<string>> */
    public array $readableIds = [];

    public function __construct(private readonly User $actor, private readonly int $tenantId) {}

    public function allows(User $actor, int $tenantId, string $permission, array $targets): bool
    {
        return $actor === $this->actor && $tenantId === $this->tenantId && (
            in_array($permission, $this->tenantPermissions, true)
            || in_array($targets, $this->targetPermissions[$permission] ?? [], true)
        );
    }

    public function constrainRead(User $actor, int $tenantId, string $permission, Builder $records): bool
    {
        $ids = $this->readableIds[$records->getModel()->getTable()] ?? null;
        if ($actor !== $this->actor || $tenantId !== $this->tenantId || $ids === null) {
            return false;
        }
        $records->whereKey($ids);

        return true;
    }
}

/** @param array<string, string> $address */
function customerSiteInsertCustomer(int $tenantId, string $name, array $address, ?string $vatId = null): string
{
    $id = (string) Str::uuid7();
    DB::table('customers')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'customer_number' => (string) Str::uuid7(),
        'name' => $name, 'billing_address' => json_encode($address, JSON_THROW_ON_ERROR), 'vat_id' => $vatId,
    ]);

    return $id;
}

function customerSiteInsertLink(int $tenantId, string $customerId, string $branchId): void
{
    DB::table('customer_establishments')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'customer_id' => $customerId, 'establishment_id' => $branchId,
    ]);
}

/** @param array<string, string> $address */
function customerSiteInsertSite(int $tenantId, string $customerId, string $branchId, array $address): void
{
    DB::table('sites')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'site_number' => (string) Str::uuid7(),
        'customer_id' => $customerId, 'establishment_id' => $branchId, 'name' => 'Synthetic site',
        'address' => json_encode($address, JSON_THROW_ON_ERROR),
    ]);
}

it('binds branches and the exact customer relationship to the same tenant', function (): void {
    foreach (['customers', 'customer_establishments', 'sites'] as $table) {
        expect(Schema::hasColumn($table, 'legal_entity_id'))->toBeFalse();
    }
    foreach (['contact', 'access_instructions', 'notes', 'metadata'] as $attribute) {
        expect(Schema::hasColumn('sites', $attribute))->toBeFalse()
            ->and(Schema::hasColumn('sites', $attribute.'_enc'))->toBeTrue();
    }

    $tenant = $this->tenant->id;
    $foreign = $this->foreign->id;
    $customer = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    $other = customerSiteInsertCustomer($foreign, 'Other customer', $this->address);
    customerSiteInsertLink($tenant, $customer, $this->harbour);
    customerSiteInsertLink($foreign, $other, $this->foreignBranch);
    customerSiteInsertSite($tenant, $customer, $this->harbour, $this->address);

    expect(fn () => customerSiteInsertLink($tenant, $customer, $this->foreignBranch))->toThrow(QueryException::class, '23503')
        ->and(fn () => customerSiteInsertLink($tenant, $other, $this->warehouse))->toThrow(QueryException::class, '23503')
        ->and(fn () => customerSiteInsertSite($tenant, $other, $this->foreignBranch, $this->address))->toThrow(QueryException::class, '23503')
        ->and(fn () => customerSiteInsertSite($tenant, $customer, $this->warehouse, $this->address))->toThrow(QueryException::class, '23503');

    customerSiteInsertLink($tenant, $customer, $this->warehouse);
    customerSiteInsertSite($tenant, $customer, $this->warehouse, $this->address);
    expect(DB::table('sites')->where('tenant_id', $tenant)->count())->toBe(2);
});

it('preserves house number normalization and constrains normalized guards to the tenant', function (): void {
    $tenant = $this->tenant->id;
    customerSiteInsertCustomer($tenant, ' Harbour   Customer ', $this->address, 'DE 123.456');
    customerSiteInsertCustomer($this->foreign->id, 'harbour customer', [...$this->address, 'house_number' => '12A'], 'de123456');
    customerSiteInsertCustomer($tenant, 'Harbour Customer', [...$this->address, 'house_number' => '14'], null);

    expect(fn () => customerSiteInsertCustomer($tenant, 'harbour customer', [...$this->address, 'house_number' => '12A']))
        ->toThrow(QueryException::class, '23505')
        ->and(fn () => customerSiteInsertCustomer($tenant, 'Another name', [...$this->address, 'house_number' => '99'], 'de-123456'))
        ->toThrow(QueryException::class, '23505');
});

it('requires tenant master create authority before applying a neutral collision and keeps reads and updates scoped', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $attributes = ['name' => 'Hidden customer', 'vat_id' => 'DE-123', 'billing_address' => $this->address];
    $hiddenId = customerSiteInsertCustomer($tenant, 'Hidden Customer', $this->address, 'DE 123');
    $foreignId = customerSiteInsertCustomer($this->foreign->id, 'Foreign', $this->address);

    expect(fn () => $service->createCustomer($actor, $tenant, $attributes))->toThrow(AuthorizationException::class);
    $access->tenantPermissions = ['customers.create'];
    try {
        $service->createCustomer($actor, $tenant, $attributes);
        $this->fail('A normalized collision must be rejected.');
    } catch (DuplicateResourceException $exception) {
        expect($exception->getMessage())->toBe('A matching record already exists.')
            ->and($exception->getPrevious())->toBeNull();
    }

    $customer = $service->createCustomer($actor, $tenant, [...$attributes, 'name' => 'Visible customer', 'vat_id' => null,
        'tenant_id' => $this->foreign->id]);
    $access->readableIds['customers'] = [$customer->id, $foreignId];
    $access->targetPermissions['customers.update'] = [['customer' => $customer->id]];

    expect($customer->tenant_id)->toBe($tenant)
        ->and($service->visibleCustomers($actor, $tenant)->pluck('id')->all())->toBe([$customer->id])
        ->and(fn () => $service->updateCustomer($actor, $tenant, $hiddenId, ['name' => 'Changed']))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $service->updateCustomer($actor, $tenant, $foreignId, ['name' => 'Changed']))->toThrow(ModelNotFoundException::class)
        ->and($service->updateCustomer($actor, $tenant, $customer->id, ['name' => 'Changed'])->name)->toBe('Changed');

    $access->targetPermissions['customers.delete'] = [['customer' => $customer->id]];
    $service->deleteCustomer($actor, $tenant, $customer->id);
    expect($service->visibleCustomers($actor, $tenant)->count())->toBe(0);
});

it('preserves independent encrypted local contacts and exposes only authorized relationships', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $customerId = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->targetPermissions['customers.update'] = [
        ['customer' => $customerId, 'establishment' => $this->harbour],
        ['customer' => $customerId, 'establishment' => $this->warehouse],
    ];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);

    $first = $service->linkCustomer($actor, $tenant, $customerId, $this->harbour, ['contact_name' => 'Harbour contact']);
    $second = $service->linkCustomer($actor, $tenant, $customerId, $this->warehouse, ['contact_name' => 'Warehouse contact']);
    $access->readableIds['customer_establishments'] = [$first->id];

    expect($first->contact_name)->toBe('Harbour contact')
        ->and($first->getRawOriginal('contact_name_enc'))->not->toContain('Harbour contact')
        ->and($first->toArray())->not->toHaveKey('contact_name_enc')
        ->and($first->getRelations())->toBe([])
        ->and($second->contact_name)->toBe('Warehouse contact')
        ->and($service->visibleRelationships($actor, $tenant)->pluck('id')->all())->toBe([$first->id])
        ->and(fn () => $service->linkCustomer($actor, $tenant, $customerId, $this->foreignBranch))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $service->linkCustomer($actor, $tenant, $customerId, $this->harbour))->toThrow(DuplicateResourceException::class);

    $edited = $service->updateRelationship($actor, $tenant, $first->id, ['comments' => 'Updated local responsibility']);
    $service->deleteRelationship($actor, $tenant, $second->id);
    $restored = $service->linkCustomer($actor, $tenant, $customerId, $this->warehouse);

    expect($edited->comments)->toBe('Updated local responsibility')
        ->and($edited->contact_name)->toBe('Harbour contact')
        ->and($restored->id)->toBe($second->id)
        ->and($restored->contact_name)->toBeNull();
});

it('requires a visible authorized site domain and preserves coverage reductions after branch closure', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $customerId = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    customerSiteInsertLink($tenant, $customerId, $this->harbour);
    $target = ['customer' => $customerId, 'establishment' => $this->harbour];
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->targetPermissions['sites.create'] = [$target];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);

    $attributes = ['name' => 'Site', 'type' => 'temporary', 'address' => $this->address,
        'valid_from' => now()->addDay()->toDateString(), 'valid_until' => now()->addDays(5)->toDateString(),
        'contact' => ['name' => 'Synthetic contact'], 'access_instructions' => 'Synthetic access instruction',
        'notes' => 'Synthetic site note', 'metadata' => ['key' => 'Synthetic site metadata']];
    $site = $service->createSite($actor, $tenant, $customerId, $this->harbour, $attributes);
    $audit = DB::table('activity_log')->where('subject_id', $site->id)->sole(['properties', 'attribute_changes']);
    expect($service->visibleSites($actor, $tenant)->count())->toBe(0)
        ->and($service->internalSiteFields($actor, $tenant, $site))->toBe([])
        ->and($site->full_address)->toBe('Hafenstraße 12 a, 28217, Bremen')
        ->and($site->is_expired)->toBeFalse()
        ->and($site->contact)->toBe($attributes['contact'])
        ->and($site->access_instructions)->toBe($attributes['access_instructions'])
        ->and($site->notes)->toBe($attributes['notes'])
        ->and($site->metadata)->toBe($attributes['metadata'])
        ->and($site->toArray())->not->toHaveKeys(['contact', 'access_instructions', 'notes', 'metadata', 'access_instructions_enc'])
        ->and($site->getRawOriginal('access_instructions_enc'))->not->toContain($attributes['access_instructions'])
        ->and($audit->attribute_changes)->toContain('"Site"')
        ->and($audit->attribute_changes.$audit->properties)
        ->not->toContain($attributes['access_instructions'], $attributes['contact']['name'])
        ->and(Artisan::call('keys:rotate-dek', ['tenant' => (string) $tenant]))->toBe(1)
        ->and(Artisan::output())->toContain('DEK rotation requires support for ciphertext owned by customer_establishments.')
        ->and(fn () => $service->createSite($actor, $tenant, $customerId, $this->warehouse, $attributes))
        ->toThrow(ModelNotFoundException::class);
    $access->targetPermissions['sites.update'] = [[...$target, 'site' => $site->id]];
    expect($service->internalSiteFields($actor, $tenant, $site))->toBe([
        'access_instructions' => $attributes['access_instructions'], 'notes' => $attributes['notes'],
    ]);
    expect(fn () => $service->updateSite($actor, $tenant, $site->id, ['valid_until' => now()->toDateString()]))
        ->toThrow(ValidationException::class);
    app(EstablishmentService::class)->close($tenant, $this->harbour);

    $earlier = now()->addDays(4)->toDateString();
    expect($service->updateSite($actor, $tenant, $site->id, ['valid_until' => $earlier])->valid_until?->toDateString())->toBe($earlier)
        ->and(fn () => $service->updateSite($actor, $tenant, $site->id, ['valid_until' => $attributes['valid_until']]))
        ->toThrow(ValidationException::class);
});

it('prevents normalized duplicates across concurrent PostgreSQL sessions and reports a neutral conflict', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->tenantPermissions = ['customers.create'];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $original = ['name' => 'Harbour company', 'billing_address' => $this->address];
    $duplicate = ['name' => ' harbour   company ', 'billing_address' => [...$this->address, 'house_number' => '12A']];

    $observer = DB::build(config('database.connections.pgsql'));
    $observer->statement("SET lock_timeout TO '250ms'");
    $competingInsert = fn () => $observer->table('customers')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'customer_number' => 'INDEPENDENT-SESSION',
        'name' => $duplicate['name'], 'billing_address' => json_encode($duplicate['billing_address'], JSON_THROW_ON_ERROR),
    ]);
    try {
        DB::transaction(function () use ($actor, $tenant, $original, $service, $competingInsert): void {
            $service->createCustomer($actor, $tenant, $original);
            expect($competingInsert)->toThrow(QueryException::class, '55P03');
        });
        expect($competingInsert)->toThrow(QueryException::class, '23505')
            ->and(fn () => $service->createCustomer($actor, $tenant, $duplicate))
            ->toThrow(DuplicateResourceException::class, 'A matching record already exists.')
            ->and(DB::table('customers')->where('tenant_id', $tenant)->count())->toBe(1);
    } finally {
        $observer->disconnect();
    }
});

it('holds the customer relationship through Site creation and blocks deletion while the Site uses it', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $customerId = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    $target = ['customer' => $customerId, 'establishment' => $this->harbour];
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->targetPermissions = ['customers.update' => [$target], 'sites.create' => [$target]];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $link = $service->linkCustomer($actor, $tenant, $customerId, $this->harbour);
    $siteData = ['name' => 'Synthetic site', 'address' => $this->address];
    $observer = DB::build(config('database.connections.pgsql'));
    $observer->statement("SET lock_timeout TO '250ms'");

    try {
        $site = DB::transaction(function () use ($actor, $tenant, $customerId, $link, $observer, $service, $siteData) {
            $site = $service->createSite($actor, $tenant, $customerId, $this->harbour, $siteData);
            expect(fn () => $observer->table('customer_establishments')->where('id', $link->id)
                ->update(['deleted_at' => now()]))->toThrow(QueryException::class, '55P03');

            return $site;
        });

        expect(fn () => $service->deleteRelationship($actor, $tenant, $link->id))
            ->toThrow(CustomerDomainDependencyConflictException::class, 'The resource is still in use.');
        $access->targetPermissions['sites.delete'] = [[...$target, 'site' => $site->id]];
        $costCenterId = (string) Str::uuid7();
        $costCenter = ['id' => $costCenterId, 'tenant_id' => $tenant, 'site_id' => $site->id,
            'code' => 'SYNTHETIC', 'name' => 'Assigned cost center'];
        expect(fn () => DB::table('cost_centers')->insert([...$costCenter, 'tenant_id' => $this->foreign->id]))
            ->toThrow(QueryException::class, '23503');
        DB::table('cost_centers')->insert($costCenter);
        expect(fn () => $service->deleteSite($actor, $tenant, $site->id))->toThrow(CustomerDomainDependencyConflictException::class);
        DB::table('cost_centers')->where('id', $costCenterId)->update(['is_active' => false]);
        $service->deleteSite($actor, $tenant, $site->id);
        $service->deleteRelationship($actor, $tenant, $link->id);
        expect(fn () => $service->createSite($actor, $tenant, $customerId, $this->harbour, $siteData))
            ->toThrow(ValidationException::class);
    } finally {
        $observer->disconnect();
    }
});
