<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Contracts\CustomerSiteAccess;
use App\Exceptions\CustomerDomainDependencyConflictException;
use App\Exceptions\CustomerSiteWriteException;
use App\Exceptions\DuplicateResourceException;
use App\Exceptions\TenantKeyMaintenanceException;
use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\User;
use App\Repositories\CustomerRepository;
use App\Repositories\CustomerSiteRepository;
use App\Support\SiteCoverage;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use SensitiveParameter;
use Throwable;

/** Tenant-local operations consumed by the coordinated application cutover. */
final readonly class CustomerSiteService
{
    private const CUSTOMER_FIELDS = ['customer_number', 'name', 'vat_id', 'billing_address', 'is_active'];

    private const CONTACT_FIELDS = ['contact_name', 'phone', 'email', 'comments'];

    private const SITE_FIELDS = ['site_number', 'name', 'type', 'address', 'is_active', 'valid_from', 'valid_until'];

    private const PRIVATE_SITE_FIELDS = ['contact', 'access_instructions', 'notes', 'metadata'];

    public function __construct(
        private CustomerRepository $customers,
        private CustomerSiteRepository $sites,
        private EstablishmentService $establishments,
        private CustomerSiteAccess $access,
    ) {}

    /** @return Builder<Customer> */
    public function visibleCustomers(User $actor, int $tenantId): Builder
    {
        return $this->sites->visible(Customer::class, $tenantId,
            fn (Builder $query) => $this->access->constrainRead($actor, $tenantId, 'customers.read', $query));
    }

    /** @return Builder<CustomerEstablishment> */
    public function visibleRelationships(User $actor, int $tenantId): Builder
    {
        return $this->sites->visible(CustomerEstablishment::class, $tenantId,
            fn (Builder $query) => $this->access->constrainRead($actor, $tenantId, 'customers.read', $query));
    }

    /** @return Builder<Site> */
    public function visibleSites(User $actor, int $tenantId): Builder
    {
        return $this->sites->visible(Site::class, $tenantId,
            fn (Builder $query) => $this->access->constrainRead($actor, $tenantId, 'sites.read', $query));
    }

    /** @return array{access_instructions?: string|null, notes?: string|null} */
    public function internalSiteFields(User $actor, int $tenantId, Site $site): array
    {
        if (! $site->exists || $site->tenant_id !== $tenantId) {
            return [];
        }

        $read = function () use ($actor, $tenantId, $site): array {
            $current = $this->sites->findSite($tenantId, $site->id);
            if ($current === null || ! $this->access->allows($actor, $tenantId, 'sites.update',
                ['customer' => $current->customer_id, 'establishment' => $current->establishment_id, 'site' => $current->id])) {
                return [];
            }

            return ['access_instructions' => $current->access_instructions, 'notes' => $current->notes];
        };

        // Reuse the caller's transaction so its retry sees the original SQLSTATE.
        return DB::transactionLevel() > 0 ? $read() : DB::transaction($read);
    }

    /** @param array<string, mixed> $attributes */
    public function createCustomer(User $actor, int $tenantId, #[SensitiveParameter] array $attributes): Customer
    {
        return $this->write($tenantId, function () use ($actor, $tenantId, $attributes): Customer {
            if (! $this->access->allows($actor, $tenantId, 'customers.create', [])) {
                throw new AuthorizationException;
            }
            $data = array_intersect_key($attributes, array_flip(self::CUSTOMER_FIELDS));
            $data['customer_number'] ??= $this->customers->nextCustomerNumber($tenantId);
            $data['is_active'] ??= true;

            return $this->customers->create(['tenant_id' => $tenantId, ...$data]);
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateCustomer(User $actor, int $tenantId, string $id, #[SensitiveParameter] array $attributes): Customer
    {
        return $this->write($tenantId, function () use ($actor, $tenantId, $id, $attributes): Customer {
            $this->authorizeTarget($actor, $tenantId, 'customers.update', ['customer' => $id]);

            return $this->customers->update($this->lockCustomer($tenantId, $id),
                array_intersect_key($attributes, array_flip(self::CUSTOMER_FIELDS)));
        });
    }

    public function deleteCustomer(User $actor, int $tenantId, string $id): void
    {
        $this->write($tenantId, function () use ($actor, $tenantId, $id): void {
            $this->authorizeTarget($actor, $tenantId, 'customers.delete', ['customer' => $id]);
            $this->customers->delete($this->lockCustomer($tenantId, $id));
        });
    }

    /** @param array<string, mixed> $attributes */
    public function linkCustomer(
        User $actor,
        int $tenantId,
        string $customerId,
        string $establishmentId,
        #[SensitiveParameter] array $attributes = [],
    ): CustomerEstablishment {
        return $this->write($tenantId, function () use ($actor, $tenantId, $customerId, $establishmentId, $attributes): CustomerEstablishment {
            $this->authorizeTarget($actor, $tenantId, 'customers.update', ['customer' => $customerId, 'establishment' => $establishmentId]);
            $this->lockActivePair($tenantId, $customerId, $establishmentId);
            $existing = $this->sites->lockPair($tenantId, $customerId, $establishmentId);
            if ($existing !== null) {
                if (! $existing->trashed()) {
                    throw new DuplicateResourceException('A matching record already exists.');
                }

                return $this->sites->restoreRelationship($existing, $this->privateFields($attributes, self::CONTACT_FIELDS, clearMissing: true));
            }

            return $this->sites->createRelationship([
                'tenant_id' => $tenantId, 'customer_id' => $customerId, 'establishment_id' => $establishmentId,
                ...$this->privateFields($attributes, self::CONTACT_FIELDS),
            ]);
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateRelationship(
        User $actor,
        int $tenantId,
        string $id,
        #[SensitiveParameter] array $attributes,
    ): CustomerEstablishment {
        return $this->write($tenantId, function () use ($actor, $tenantId, $id, $attributes): CustomerEstablishment {
            $relationship = $this->authorizedRelationship($actor, $tenantId, $id);

            return $this->sites->updateRelationship($relationship, $this->privateFields($attributes, self::CONTACT_FIELDS));
        });
    }

    public function deleteRelationship(User $actor, int $tenantId, string $id): void
    {
        $this->write($tenantId, function () use ($actor, $tenantId, $id): void {
            $this->sites->deleteRelationship($this->authorizedRelationship($actor, $tenantId, $id));
        });
    }

    /** @param array<string, mixed> $attributes */
    public function createSite(
        User $actor,
        int $tenantId,
        string $customerId,
        string $establishmentId,
        #[SensitiveParameter] array $attributes,
    ): Site {
        return $this->write($tenantId, function () use ($actor, $tenantId, $customerId, $establishmentId, $attributes): Site {
            $this->authorizeTarget($actor, $tenantId, 'sites.create', ['customer' => $customerId, 'establishment' => $establishmentId]);
            $data = array_intersect_key($attributes, array_flip(self::SITE_FIELDS));
            $data['site_number'] ??= $this->sites->nextSiteNumber($tenantId);
            $data['is_active'] ??= true;
            $this->lockActiveRelationship($tenantId, $customerId, $establishmentId);

            return $this->sites->createSite([
                'tenant_id' => $tenantId, 'customer_id' => $customerId, 'establishment_id' => $establishmentId,
                ...$data, ...$this->privateFields($attributes, self::PRIVATE_SITE_FIELDS),
            ]);
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateSite(User $actor, int $tenantId, string $id, #[SensitiveParameter] array $attributes): Site
    {
        return $this->write($tenantId, function () use ($actor, $tenantId, $id, $attributes): Site {
            $site = $this->sites->findSite($tenantId, $id, lock: true) ?? throw new ModelNotFoundException;
            $this->authorizeTarget($actor, $tenantId, 'sites.update',
                ['customer' => $site->customer_id, 'establishment' => $site->establishment_id, 'site' => $id]);

            $customerId = $attributes['customer_id'] ?? $site->customer_id;
            $establishmentId = $attributes['establishment_id'] ?? $site->establishment_id;
            if (! is_string($customerId) || ! is_string($establishmentId)) {
                throw $this->unavailableRelationship();
            }
            $data = array_intersect_key($attributes, array_flip(self::SITE_FIELDS));
            $updated = (clone $site)->fill($data);
            if ($customerId !== $site->customer_id || $establishmentId !== $site->establishment_id) {
                if (! $this->access->allows($actor, $tenantId, 'sites.update', ['customer' => $customerId, 'establishment' => $establishmentId, 'site' => $id])) {
                    throw new AuthorizationException;
                }
                $this->lockActiveRelationship($tenantId, $customerId, $establishmentId);
            } elseif (SiteCoverage::siteExpands($site, $updated)) {
                $this->lockActiveRelationship($tenantId, $customerId, $establishmentId);
            }

            return $this->sites->updateSite($site, [
                'customer_id' => $customerId, 'establishment_id' => $establishmentId,
                ...$data, ...$this->privateFields($attributes, self::PRIVATE_SITE_FIELDS),
            ]);
        });
    }

    public function deleteSite(User $actor, int $tenantId, string $id): void
    {
        $this->write($tenantId, function () use ($actor, $tenantId, $id): void {
            $site = $this->sites->findSite($tenantId, $id, lock: true) ?? throw new ModelNotFoundException;
            $this->authorizeTarget($actor, $tenantId, 'sites.delete',
                ['customer' => $site->customer_id, 'establishment' => $site->establishment_id, 'site' => $id]);
            $this->sites->deleteSite($site);
        });
    }

    private function lockCustomer(int $tenantId, string $id): Customer
    {
        $customer = Str::isUuid($id) ? $this->customers->findLockedForTenant($tenantId, $id) : null;

        return $customer ?? throw new ModelNotFoundException;
    }

    private function authorizedRelationship(User $actor, int $tenantId, string $id): CustomerEstablishment
    {
        $relationship = $this->sites->lockRelationship($tenantId, $id) ?? throw new ModelNotFoundException;
        $this->authorizeTarget($actor, $tenantId, 'customers.update',
            ['customer' => $relationship->customer_id, 'establishment' => $relationship->establishment_id]);

        return $relationship;
    }

    private function lockActivePair(int $tenantId, string $customerId, string $establishmentId): void
    {
        try {
            if (! $this->lockCustomer($tenantId, $customerId)->is_active) {
                throw $this->unavailableRelationship();
            }
            $this->establishments->lockAssignable($tenantId, $establishmentId);
        } catch (DomainException|ModelNotFoundException) {
            throw $this->unavailableRelationship();
        }
    }

    private function lockActiveRelationship(int $tenantId, string $customerId, string $establishmentId): void
    {
        $this->lockActivePair($tenantId, $customerId, $establishmentId);
        $relationship = $this->sites->lockPair($tenantId, $customerId, $establishmentId);
        if ($relationship === null || $relationship->trashed()) {
            throw $this->unavailableRelationship();
        }
    }

    private function unavailableRelationship(): ValidationException
    {
        return ValidationException::withMessages(['establishment_id' => __('The selected customer and establishment combination is invalid.')]);
    }

    /** @param array{customer?: string, establishment?: string, site?: string} $targets */
    private function authorizeTarget(User $actor, int $tenantId, string $permission, array $targets): void
    {
        if (! $this->access->allows($actor, $tenantId, $permission, $targets)) {
            throw new ModelNotFoundException;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function privateFields(#[SensitiveParameter] array $attributes, array $fields, bool $clearMissing = false): array
    {
        $data = [];
        foreach ($fields as $field) {
            if ($clearMissing || array_key_exists($field, $attributes)) {
                $data[$field.'_plain'] = $attributes[$field] ?? null;
            }
        }

        return $data;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function write(int $tenantId, #[SensitiveParameter] Closure $operation): mixed
    {
        try {
            return DB::transaction(function () use ($tenantId, $operation): mixed {
                // Acquire the same tenant fence before all record locks.
                // This also orders separately called operations in one transaction.
                $this->sites->fenceWrites($tenantId);

                return $operation();
            });
        } catch (AuthorizationException) {
            throw new AuthorizationException;
        } catch (ModelNotFoundException) {
            throw new ModelNotFoundException;
        } catch (DuplicateResourceException) {
            throw new DuplicateResourceException('A matching record already exists.');
        } catch (ValidationException $failure) {
            throw ValidationException::withMessages($failure->errors());
        } catch (TenantKeyMaintenanceException) {
            throw new TenantKeyMaintenanceException;
        } catch (PDOException $failure) {
            $driver = $failure instanceof DeadlockException ? $failure->getPrevious() : $failure;
            $state = (string) ($driver?->getCode() ?? $failure->getCode());
            if ($state === '40001') {
                throw new DeadlockException('The customer or site transaction must be retried.', 40001);
            }
            if ($state === '40P01' || $failure instanceof DeadlockException) {
                throw new DeadlockException('Database deadlock detected while saving a customer or site change.');
            }
            if ($state === '23505') {
                throw new DuplicateResourceException('A matching record already exists.');
            }
            $driverMessage = $failure->errorInfo[2] ?? null;
            if ($state === '23514' && is_string($driverMessage)) {
                $diagnostic = explode("\n", $driverMessage, 2)[0];
                if (str_contains($diagnostic, '"'.CustomerSiteSchema::SITE_VALIDITY.'"')) {
                    throw ValidationException::withMessages(['valid_until' => __('The end date must be on or after the start date.')]);
                }
                if (str_contains($diagnostic, CustomerSiteSchema::DEPENDENCY_CONFLICT)) {
                    throw new CustomerDomainDependencyConflictException('The resource is still in use.');
                }
            }

            throw new CustomerSiteWriteException($state);
        } catch (Throwable) {
            // Eloquent arguments and transaction callbacks may retain
            // plaintext even when the outer public parameters are sensitive.
            throw new CustomerSiteWriteException;
        }
    }
}
