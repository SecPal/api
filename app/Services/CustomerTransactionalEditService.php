<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Contracts\CustomerSiteAccess;
use App\Exceptions\CustomerTransactionalEditException;
use App\Http\Requests\Api\V1\CustomerTransactionalEditRequest;
use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\User;
use App\Repositories\CustomerRepository;
use App\Repositories\CustomerSiteRepository;
use App\Support\CustomerRepresentationETag;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class CustomerTransactionalEditService
{
    private const CONTACT_FIELDS = ['contact_name', 'phone', 'email', 'comments'];

    public function __construct(
        private CustomerRepository $customers,
        private CustomerSiteRepository $sites,
        private CustomerService $customerService,
        private CustomerSiteAccess $access,
        private EstablishmentService $establishments,
        private CustomerTransactionalEditRequest $requestContract,
    ) {}

    /** @param array<string, mixed> $normalizedInput */
    public function edit(
        User $actor,
        int $tenantId,
        string $customerId,
        ?string $ifMatch,
        #[SensitiveParameter] string $requestContent,
        #[SensitiveParameter] array $normalizedInput,
    ): Customer {
        $this->authorize($actor, $tenantId, $customerId);
        $validationFailure = null;
        try {
            $payload = $this->requestContract->validate($requestContent, $customerId, $normalizedInput);
        } catch (CustomerTransactionalEditException|ValidationException $failure) {
            // Lookup and If-Match take precedence over request validation.
            $validationFailure = $failure;
            $payload = ['customer' => [], 'customer_establishments' => []];
        }

        try {
            return DB::transaction(function () use ($actor, $tenantId, $customerId, $ifMatch, $payload, $validationFailure): Customer {
                if ($validationFailure === null) {
                    $this->sites->fenceWrites($tenantId);
                    $this->customers->lockRepresentationWriters();
                    $this->customers->lockRepresentationAuthorizationWriters();
                }
                $this->authorize($actor, $tenantId, $customerId);
                $customer = $this->customers->findLockedForTenant($tenantId, $customerId)
                    ?? throw CustomerTransactionalEditException::notFound();

                $this->assertCurrentIfMatch($ifMatch, CustomerRepresentationETag::strong(
                    $this->customerService->representation($actor, $customer),
                ));
                if ($validationFailure !== null) {
                    throw $validationFailure;
                }

                $assignments = $payload['customer_establishments'];
                $this->lockEligibleEstablishments($actor, $tenantId, $customerId, $assignments);
                $links = $this->sites->lockCustomerRelationships($tenantId, $customerId)->keyBy('establishment_id');
                if (! ($payload['customer']['is_active'] ?? $customer->is_active)) {
                    $errors = [];
                    foreach ($assignments as $index => $assignment) {
                        $link = $links->get($this->establishmentId($assignment));
                        if ($link === null || $link->trashed()) {
                            $errors["customer_establishments.{$index}.establishment_id"] = ['The selected establishment is invalid.'];
                        }
                    }
                    if ($errors !== []) {
                        throw ValidationException::withMessages($errors);
                    }
                }
                $requested = array_fill_keys(array_map($this->establishmentId(...), $assignments), true);
                $removals = $links->filter(static fn (CustomerEstablishment $link): bool => ! $link->trashed() && ! isset($requested[$link->establishment_id]));
                foreach ($removals as $link) {
                    if (! $this->canEditRelationship($actor, $link->tenant_id, $customerId, $link->establishment_id)) {
                        throw CustomerTransactionalEditException::forbidden();
                    }
                    if (Site::query()->where('tenant_id', $tenantId)->where('customer_id', $customerId)
                        ->where('establishment_id', $link->establishment_id)->exists()) {
                        throw CustomerTransactionalEditException::conflict();
                    }
                }

                $this->authorize($actor, $tenantId, $customerId);
                foreach ($removals as $link) {
                    $this->sites->deleteRelationship($link);
                }
                if ($payload['customer'] !== []) {
                    $this->customers->update($customer, $payload['customer']);
                }
                foreach ($assignments as $assignment) {
                    $establishmentId = $this->establishmentId($assignment);
                    $this->replaceRelationship($tenantId, $customerId, $establishmentId, $links->get($establishmentId), $assignment);
                }
                $this->authorize($actor, $tenantId, $customerId);
                foreach ($assignments as $assignment) {
                    if (! $this->canEditRelationship($actor, $tenantId, $customerId, $this->establishmentId($assignment))) {
                        throw CustomerTransactionalEditException::forbidden();
                    }
                }
                foreach ($removals as $link) {
                    if (! $this->canEditRelationship($actor, $tenantId, $customerId, $link->establishment_id)) {
                        throw CustomerTransactionalEditException::forbidden();
                    }
                }

                return $this->customerService->loadTransactionalCustomerResult($customer);
            });
        } catch (QueryException $failure) {
            if (in_array((string) $failure->getCode(), ['23503', '23505'], true)) {
                throw CustomerTransactionalEditException::conflict($failure);
            }

            throw $failure;
        }
    }

    public function canEdit(User $actor, int $tenantId, string $customerId): bool
    {
        return $this->access->allows($actor, $tenantId, 'customers.update', ['customer' => $customerId])
            && $this->access->allows($actor, $tenantId, 'customers.read', []);
    }

    private function authorize(User $actor, int $tenantId, string $customerId): void
    {
        if (! $this->canEdit($actor, $tenantId, $customerId)) {
            throw CustomerTransactionalEditException::forbidden();
        }
    }

    private function assertCurrentIfMatch(?string $ifMatch, string $currentETag): void
    {
        if ($ifMatch === null || preg_match('/^"[!#-~\x80-\xFF]*"$/D', $ifMatch) !== 1) {
            throw CustomerTransactionalEditException::badRequest();
        }
        if (! hash_equals($currentETag, $ifMatch)) {
            throw CustomerTransactionalEditException::stale();
        }
    }

    /** @param list<array<string, mixed>> $assignments */
    private function lockEligibleEstablishments(User $actor, int $tenantId, string $customerId, array $assignments): void
    {
        $ids = array_map($this->establishmentId(...), $assignments);
        asort($ids);
        $errors = [];
        foreach ($ids as $index => $id) {
            try {
                if (! $this->canEditRelationship($actor, $tenantId, $customerId, $id)) {
                    throw new DomainException;
                }
                $this->establishments->lockAssignable($tenantId, $id);
            } catch (DomainException|ModelNotFoundException) {
                $errors["customer_establishments.{$index}.establishment_id"] = ['The selected establishment is invalid.'];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function canEditRelationship(User $actor, int $tenantId, string $customerId, string $establishmentId): bool
    {
        return $this->access->allows($actor, $tenantId, 'customers.update', [
            'customer' => $customerId,
            'establishment' => $establishmentId,
        ]);
    }

    /** @param array<string, mixed> $assignment */
    private function replaceRelationship(
        int $tenantId,
        string $customerId,
        string $establishmentId,
        ?CustomerEstablishment $existing,
        #[SensitiveParameter] array $assignment,
    ): void {
        $attributes = [];
        foreach (self::CONTACT_FIELDS as $field) {
            if ($existing === null || $existing->trashed() || array_key_exists($field, $assignment)) {
                $attributes["{$field}_plain"] = $assignment[$field] ?? null;
            }
        }
        if ($existing === null) {
            $this->sites->createRelationship([
                'tenant_id' => $tenantId,
                'customer_id' => $customerId,
                'establishment_id' => $establishmentId,
                ...$attributes,
            ]);
        } elseif ($existing->trashed()) {
            $this->sites->restoreRelationship($existing, $attributes);
        } elseif ($attributes !== []) {
            $this->sites->updateRelationship($existing, $attributes);
        }
    }

    /** @param array<string, mixed> $assignment */
    private function establishmentId(array $assignment): string
    {
        $id = $assignment['establishment_id'] ?? null;
        if (! is_string($id)) {
            throw new \LogicException('A validated relationship requires an Establishment identifier.');
        }

        return $id;
    }
}
