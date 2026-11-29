<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\CustomerSiteAccess;
use App\Http\Middleware\BindActiveMembership;
use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class ActiveCustomerSiteAccess implements CustomerSiteAccess
{
    public function __construct(private AccessAssignmentService $assignments) {}

    /** @param array{customer?: string, establishment?: string, site?: string} $targets */
    public function allows(User $actor, int $tenantId, string $permission, array $targets): bool
    {
        $scopes = $this->scopes($actor, $tenantId, $permission);
        if (array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Tenant)) {
            return true;
        }

        $customer = isset($targets['customer'])
            && array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Customer
                && $scope->id === $targets['customer']);
        $establishment = isset($targets['establishment'])
            && array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Establishment
                && $scope->id === $targets['establishment']);

        if ($permission === 'customers.update' && isset($targets['customer'], $targets['establishment'])) {
            return $customer && $establishment;
        }
        if ($customer || $establishment) {
            return true;
        }

        // A Site grant covers its stored relationship. Moving the Site requires
        // authority on the proposed relationship as well.
        return isset($targets['site'], $targets['customer'], $targets['establishment'])
            && array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Site && $scope->id === $targets['site'])
            && Site::query()->where('tenant_id', $tenantId)->whereKey($targets['site'])
                ->where('customer_id', $targets['customer'])->where('establishment_id', $targets['establishment'])->exists();
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $records
     */
    public function constrainRead(User $actor, int $tenantId, string $permission, Builder $records): bool
    {
        $scopes = $this->scopes($actor, $tenantId, $permission);
        if ($scopes === []) {
            return false;
        }

        $targets = [];
        foreach ($scopes as $scope) {
            if ($scope->type === AccessScopeType::Tenant) {
                return true;
            }
            $targets[$scope->type->value][] = $scope->id;
        }

        $customers = $targets[AccessScopeType::Customer->value] ?? [];
        $establishments = $targets[AccessScopeType::Establishment->value] ?? [];
        $sites = $targets[AccessScopeType::Site->value] ?? [];
        $model = $records->getModel();
        if (! $model instanceof Customer && ! $model instanceof CustomerEstablishment && ! $model instanceof Site) {
            return false;
        }

        $records->where(static function (Builder $query) use ($model, $tenantId, $customers, $establishments, $sites): void {
            if ($model instanceof Customer) {
                $linked = CustomerEstablishment::query()->where('tenant_id', $tenantId)
                    ->whereIn('establishment_id', $establishments)->select('customer_id');
                $query->whereIn('id', $customers)->orWhereIn('id', $linked);

                return;
            }
            $query->whereIn('customer_id', $customers)->orWhereIn('establishment_id', $establishments);
            if ($model instanceof Site) {
                $query->orWhereIn('id', $sites);
            }
        });

        return true;
    }

    /** @return list<AccessScope> */
    private function scopes(User $actor, int $tenantId, string $permission): array
    {
        $membership = BindActiveMembership::optional(request());

        return $membership !== null && $membership->tenant_id === $tenantId && $membership->user_id === $actor->id
            ? $this->assignments->scopesFor($membership, $permission)
            : [];
    }
}
