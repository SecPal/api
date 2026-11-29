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
use Illuminate\Database\DeadlockException;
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
        ->and(Schema::hasColumn('sites', 'access_instructions_enc'))->toBeTrue();
    // The actual shared baseline supplies tenant, keys, audit and retained
    // dependent tables. Run the target definitions on a clean domain.
    expect(DB::scalar('SELECT current_schema()'))->toBe($this->schema);
    DB::statement('DROP TABLE sites, customer_establishments, customers, establishments CASCADE');
    app(EstablishmentSchema::class)->apply();
    app(CustomerSiteSchema::class)->apply();
    app(CustomerSiteSchema::class)->constrainCostCenters();

    $this->kekPath = storage_path(TEST_KEK_BASE_PATH.'/'.$this->schema.'.key');
    TenantKey::setKekPath($this->kekPath);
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
    if (isset($this->kekPath) && is_file($this->kekPath)) {
        unlink($this->kekPath);
    }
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

    $visible = $service->visibleRelationships($actor, $tenant)->whereHas('establishment')->sole();
    expect($visible->establishment->id)->toBe($this->harbour);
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
    $older = DB::build([...config('database.connections.pgsql'), 'name' => 'customer-site-old-snapshot']);
    $older->beginTransaction();
    $older->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    expect($older->table('sites')->count())->toBe(0);

    try {
        [$site, $tenantLock] = DB::transaction(function () use ($actor, $tenant, $customerId, $link, $observer, $service, $siteData) {
            $site = $service->createSite($actor, $tenant, $customerId, $this->harbour, $siteData);
            try {
                $tenantLock = $observer->table('tenants')->where('id', $tenant)->lock('for key share')->sole()->id;
            } catch (QueryException $failure) {
                $tenantLock = $failure->getCode();
            }
            expect(fn () => $observer->table('customer_establishments')->where('id', $link->id)
                ->update(['deleted_at' => now()]))->toThrow(QueryException::class, '55P03');

            return [$site, $tenantLock];
        });

        try {
            $older->table('customer_establishments')->where('id', $link->id)->lockForUpdate()->sole();
            $snapshotState = 'locked';
        } catch (QueryException $failure) {
            $snapshotState = $failure->getCode();
        }

        expect([$tenantLock, $snapshotState])->toBe([$tenant, '40001']);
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
        $older->rollBack();
        $older->disconnect();
        $observer->disconnect();
    }
});

it('reads Site secrets only for the current stored domain and retains the final coverage day', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $customer = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    customerSiteInsertLink($tenant, $customer, $this->harbour);
    customerSiteInsertLink($tenant, $customer, $this->warehouse);
    $target = ['customer' => $customer, 'establishment' => $this->harbour];
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->targetPermissions['sites.create'] = [$target];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $day = now()->toDateString();
    $this->travelTo(now()->setTime(14, 0));
    $site = $service->createSite($actor, $tenant, $customer, $this->harbour, [
        'name' => 'Synthetic site', 'address' => $this->address, 'valid_from' => $day, 'valid_until' => $day,
        'access_instructions' => 'Restricted Site field',
    ]);
    $access->targetPermissions['sites.update'] = [[...$target, 'site' => $site->id]];

    $before = $service->internalSiteFields($actor, $tenant, $site);
    DB::table('sites')->where('tenant_id', $tenant)->where('id', $site->id)->update(['establishment_id' => $this->warehouse]);
    $after = $service->internalSiteFields($actor, $tenant, $site);
    expect([$site->is_expired, $before['access_instructions'] ?? null, $after])->toBe([false, 'Restricted Site field', []]);

    DB::table('sites')->where('id', $site->id)->update(['establishment_id' => $this->harbour]);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'customer-site-authoritative-read']);
    $observer->statement("SET lock_timeout TO '250ms'");
    try {
        $policy = Mockery::mock(CustomerSiteAccess::class);
        $policy->shouldReceive('allows')->once()->with($actor, $tenant, 'sites.update', [...$target, 'site' => $site->id])
            ->andReturnUsing(function () use ($site, $observer): bool {
                expect(fn () => $observer->table('sites')->where('id', $site->id)
                    ->update(['establishment_id' => $this->warehouse]))->toThrow(QueryException::class, '55P03');

                return true;
            });
        $this->app->instance(CustomerSiteAccess::class, $policy);
        expect(app(CustomerSiteService::class)->internalSiteFields($actor, $tenant, $site)['access_instructions'])
            ->toBe('Restricted Site field');

        $attempts = 0;
        $fields = DB::transaction(function () use ($actor, $tenant, $site, $observer, $service, &$attempts): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::table('sites')->where('id', $site->id)->sole();
            if (++$attempts === 1) {
                $observer->table('sites')->where('id', $site->id)->update(['establishment_id' => $this->warehouse]);
            }

            return $service->internalSiteFields($actor, $tenant, $site);
        }, attempts: 2);
        expect($attempts)->toBe(2)->and($fields)->toBe([]);
    } finally {
        $observer->disconnect();
    }
});

it('keeps private input out of the exception chain and trace on failed encrypted writes', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $customer = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    customerSiteInsertLink($tenant, $customer, $this->harbour);
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->targetPermissions = [
        'sites.create' => [['customer' => $customer, 'establishment' => $this->harbour]],
        'customers.update' => [['customer' => $customer, 'establishment' => $this->warehouse]],
    ];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $previous = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');
    TenantKey::setKekPath($this->kekPath.'.missing');

    $marker = 'Synthetic private write value';
    try {
        foreach (['site', 'link'] as $kind) {
            try {
                if ($kind === 'site') {
                    $service->createSite($actor, $tenant, $customer, $this->harbour, [
                        'name' => 'Site', 'address' => $this->address, 'notes' => $marker,
                    ]);
                } else {
                    $service->linkCustomer($actor, $tenant, $customer, $this->warehouse, ['phone' => $marker]);
                }
            } catch (RuntimeException $failure) {
                $seen = new SplObjectStorage;
                $containsMarker = function (mixed $value) use (&$containsMarker, $seen, $marker): bool {
                    if (is_string($value)) {
                        return str_contains($value, $marker);
                    }
                    if (is_array($value)) {
                        return array_any($value, $containsMarker);
                    }
                    if ($value instanceof Closure && ! $seen->contains($value)) {
                        $seen->attach($value);

                        return $containsMarker((new ReflectionFunction($value))->getStaticVariables());
                    }

                    return false;
                };

                expect($failure->getPrevious())->toBeNull()
                    ->and($containsMarker($failure->getMessage()))->toBeFalse()
                    ->and($containsMarker($failure->getTrace()))->toBeFalse();

                continue;
            }
            $this->fail('An unavailable key must abort the encrypted write.');
        }
    } finally {
        TenantKey::setKekPath($this->kekPath);
        ini_set('zend.exception_ignore_args', $previous);
    }

    expect(DB::table('sites')->count())->toBe(0)
        ->and(DB::table('customer_establishments')->count())->toBe(1);
});

it('invalidates older snapshots at adjacent customer and cost-center ownership boundaries', function (): void {
    $tenant = $this->tenant->id;
    $customer = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    $observer = DB::build(config('database.connections.pgsql'));

    try {
        $observer->beginTransaction();
        $observer->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        expect($observer->table('customer_establishments')->count())->toBe(0);
        customerSiteInsertLink($tenant, $customer, $this->harbour);
        expect(fn () => $observer->table('customers')->where('id', $customer)->update(['deleted_at' => now()]))
            ->toThrow(QueryException::class, '40001');
        $observer->rollBack();

        customerSiteInsertSite($tenant, $customer, $this->harbour, $this->address);
        $site = DB::table('sites')->value('id');
        $observer->beginTransaction();
        $observer->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        expect($observer->table('cost_centers')->count())->toBe(0);
        DB::table('cost_centers')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'site_id' => $site,
            'code' => 'SYNTHETIC', 'name' => 'Assigned cost center']);
        expect(fn () => $observer->table('sites')->where('id', $site)->update(['deleted_at' => now()]))
            ->toThrow(QueryException::class, '40001');
    } finally {
        $observer->rollBack();
        $observer->disconnect();
    }

    expect(DB::table('customers')->where('id', $customer)->value('deleted_at'))->toBeNull()
        ->and(DB::table('sites')->where('id', $site)->value('deleted_at'))->toBeNull();
});

it('aborts a stale Site write when DEK rotation committed before the first relationship', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $customer = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    $target = ['customer' => $customer, 'establishment' => $this->harbour];
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->targetPermissions = ['customers.update' => [$target], 'sites.create' => [$target]];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $attributes = ['name' => 'Site', 'address' => $this->address, 'notes' => 'Protected Site note'];
    $write = function () use ($actor, $tenant, $customer, $service, $attributes) {
        $service->linkCustomer($actor, $tenant, $customer, $this->harbour);

        return $service->createSite($actor, $tenant, $customer, $this->harbour, $attributes);
    };
    $rotation = DB::build([...config('database.connections.pgsql'), 'name' => 'customer-site-key-rotation']);

    try {
        expect(fn () => DB::transaction(function () use ($tenant, $rotation, $write): void {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $oldVersion = TenantKey::forTenant($tenant)->key_version;
            $primary = DB::getDefaultConnection();
            DB::setDefaultConnection($rotation->getName());
            try {
                expect(Artisan::call('keys:rotate-dek', ['tenant' => (string) $tenant]))->toBe(0)
                    ->and(TenantKey::forTenant($tenant)->key_version)->toBe($oldVersion + 1);
            } finally {
                DB::setDefaultConnection($primary);
            }
            $write();
        }))->toThrow(DeadlockException::class, 'must be retried');
    } finally {
        $rotation->disconnect();
    }

    expect(DB::table('sites')->count())->toBe(0)
        ->and(DB::table('customer_establishments')->count())->toBe(0)
        ->and(DB::transaction($write)->notes)->toBe('Protected Site note');
});

it('preserves an enclosing Laravel retry after redacting a PostgreSQL deadlock', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $attempts = 0;
    $access = Mockery::mock(CustomerSiteAccess::class);
    $access->shouldReceive('allows')->with($actor, $tenant, 'customers.create', [])->twice()
        ->andReturnUsing(function () use (&$attempts): bool {
            if (++$attempts === 1) {
                DB::unprepared(<<<'SQL'
                    DO $$ BEGIN
                        RAISE EXCEPTION 'Synthetic deadlock detected during write' USING ERRCODE = '40P01';
                    END $$;
                    SQL);
            }

            return true;
        });
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $customer = DB::transaction(fn () => $service->createCustomer($actor, $tenant, [
        'name' => 'Retry customer', 'billing_address' => $this->address,
    ]), attempts: 2);

    expect($attempts)->toBe(2)->and($customer->name)->toBe('Retry customer');
});

it('fences stale snapshots before allocating Customer and Site numbers', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->tenantPermissions = ['customers.create'];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'customer-site-number-observer']);

    $allocationState = function (Closure $write) use ($observer, $tenant): string {
        $observer->beginTransaction();
        try {
            $observer->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $observer->table('tenants')->where('id', $tenant)->sole();
            $write();
            try {
                $observer->table('tenants')->where('id', $tenant)->lock('for no key update')->sole();

                return 'stale allocation allowed';
            } catch (QueryException $failure) {
                return (string) $failure->getCode();
            }
        } finally {
            $observer->rollBack();
        }
    };
    try {
        $customer = $service->createCustomer($actor, $tenant, ['name' => 'First', 'billing_address' => $this->address]);
        $target = ['customer' => $customer->id, 'establishment' => $this->harbour];
        $access->targetPermissions['sites.create'] = [$target];
        $access->targetPermissions['customers.update'] = [['customer' => $customer->id], $target];
        customerSiteInsertLink($tenant, $customer->id, $this->harbour);

        $master = $allocationState(fn () => $service->createCustomer($actor, $tenant, ['name' => 'Second', 'billing_address' => $this->address]));
        $site = null;
        $allocation = $allocationState(function () use ($service, $actor, $tenant, $customer, &$site): void {
            $site = $service->createSite($actor, $tenant, $customer->id, $this->harbour, [
                'name' => 'Allocated Site', 'address' => $this->address,
            ]);
        });
        $access->targetPermissions['sites.update'] = [[...$target, 'site' => $site->id]];
        $customerRenumber = $allocationState(fn () => $service->updateCustomer($actor, $tenant, $customer->id, [
            'customer_number' => 'MANUAL-2',
        ]));
        $siteRenumber = $allocationState(fn () => $service->updateSite($actor, $tenant, $site->id, [
            'site_number' => 'MANUAL-3',
        ]));

        expect([$master, $allocation, $customerRenumber, $siteRenumber])->toBe(array_fill(0, 4, '40001'));
    } finally {
        $observer->disconnect();
    }
});

it('takes the common write fence before linking a Customer and keeps it through a composed Site create', function (): void {
    $tenant = $this->tenant->id;
    $actor = new User;
    $customerId = customerSiteInsertCustomer($tenant, 'Customer', $this->address);
    $target = ['customer' => $customerId, 'establishment' => $this->harbour];
    $access = new CustomerSiteTestAccess($actor, $tenant);
    $access->targetPermissions = ['customers.update' => [$target], 'sites.create' => [$target]];
    $this->app->instance(CustomerSiteAccess::class, $access);
    $service = app(CustomerSiteService::class);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'customer-site-composed-writer']);

    try {
        $site = DB::transaction(function () use ($service, $actor, $tenant, $customerId, $observer) {
            $service->linkCustomer($actor, $tenant, $customerId, $this->harbour);
            expect(fn () => $observer->table('tenants')->where('id', $tenant)
                ->lock('for no key update nowait')->sole())->toThrow(QueryException::class, '55P03');

            return $service->createSite($actor, $tenant, $customerId, $this->harbour, [
                'name' => 'Composed Site', 'address' => $this->address,
            ]);
        });
        expect($site->customer_id)->toBe($customerId);
    } finally {
        $observer->disconnect();
    }
});
