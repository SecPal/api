<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use App\Contracts\CustomerSiteAccess;
use App\Models\Employee;
use App\Models\Organization\Site;
use App\Models\TenantMembership;
use App\Models\User;
use App\Policies\EmployeePolicy;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\CustomerSiteService;
use App\Services\CustomerTransactionalEditService;
use App\Support\ApiTimestamp;
use Carbon\CarbonImmutable;

final readonly class MembershipUiAuthorization
{
    private const COLLECTIONS = [
        'customers' => 'customers.read',
        'sites' => 'sites.read',
        'employees' => 'employees.read',
        'establishments' => 'establishments.read',
        'activity_logs' => 'activity_log.read',
    ];

    private const TARGETLESS_WITHOUT_VERIFIED_EMAIL = ['employees.create', 'memberships.invite'];

    private const TARGETLESS = ['customers.create', 'sites.create', ...self::TARGETLESS_WITHOUT_VERIFIED_EMAIL];

    private const ADMINISTRATION = [
        'read' => AccessPermissionCatalog::READ,
        'assign_permission' => AccessPermissionCatalog::ASSIGN_PERMISSION,
        'assign_role' => AccessPermissionCatalog::ASSIGN_ROLE,
        'assign_scope' => AccessPermissionCatalog::ASSIGN_SCOPE,
        'revoke' => AccessPermissionCatalog::REVOKE,
    ];

    public function __construct(
        private AccessAssignmentService $assignments,
        private CustomerSiteService $domain,
        private CustomerSiteAccess $domainAccess,
        private CustomerTransactionalEditService $transactionalEdit,
        private EmployeePolicy $employees,
    ) {}

    /** @return array<string, mixed> */
    public function summary(User $actor, TenantMembership $membership, ?CarbonImmutable $credentialExpiry): array
    {
        $snapshot = $this->assignments->scopeSnapshot($membership, [
            ...array_values(self::COLLECTIONS), ...self::TARGETLESS, ...array_values(self::ADMINISTRATION),
        ]);
        $verified = $actor->hasVerifiedEmail();
        $collections = [];
        foreach (self::COLLECTIONS as $feature => $permission) {
            $collections[$feature] = $verified || $feature === 'establishments'
                ? $this->coverage($snapshot['scopes'][$permission]) : 'none';
        }

        $targetless = array_values(array_filter(self::TARGETLESS, fn (string $permission): bool => (
            $verified || in_array($permission, self::TARGETLESS_WITHOUT_VERIFIED_EMAIL, true)
        ) && $this->coverage($snapshot['scopes'][$permission]) === 'tenant'));

        return [
            'context' => $this->context($membership, $snapshot['checked_at'], $snapshot['expires_at'], $credentialExpiry),
            'collections' => $collections,
            'targetless_actions' => $targetless,
            'administration' => array_map(fn (string $permission): string => $this->coverage($snapshot['scopes'][$permission]), self::ADMINISTRATION),
        ];
    }

    /** @return array<string, mixed>|null */
    public function resource(User $actor, TenantMembership $membership, string $kind, string $id, ?CarbonImmutable $credentialExpiry): ?array
    {
        if (! $actor->hasVerifiedEmail()) {
            return null;
        }

        $permissions = match ($kind) {
            'customer' => ['customers.read', 'customers.update', 'customers.delete'],
            'site' => ['sites.read', 'sites.update', 'sites.delete'],
            'employee' => ['employees.read', 'employee.profile.read', 'employees.update', 'employees.delete', 'onboarding.confirm'],
            default => [],
        };
        $snapshot = $this->assignments->scopeSnapshot($membership, $permissions);
        $actions = match ($kind) {
            'customer' => $this->customerActions($actor, $membership->tenant_id, $id),
            'site' => $this->siteActions($actor, $membership->tenant_id, $id),
            'employee' => $this->employeeActions($actor, $membership->tenant_id, $id),
            default => null,
        };

        return $actions === null ? null : [
            'context' => $this->context($membership, $snapshot['checked_at'], $snapshot['expires_at'], $credentialExpiry),
            'actions' => $actions,
        ];
    }

    /** @return list<string>|null */
    private function customerActions(User $actor, int $tenantId, string $id): ?array
    {
        if (! $this->domain->visibleCustomers($actor, $tenantId)->whereKey($id)->exists()) {
            return null;
        }

        $actions = [];
        if ($this->transactionalEdit->canEdit($actor, $tenantId, $id)) {
            $actions[] = 'customers.transactional_edit';
        }
        if ($this->domainAccess->allows($actor, $tenantId, 'customers.delete', ['customer' => $id])) {
            $actions[] = 'customers.delete';
        }

        return $actions;
    }

    /** @return list<string>|null */
    private function siteActions(User $actor, int $tenantId, string $id): ?array
    {
        $site = $this->domain->visibleSites($actor, $tenantId)->whereKey($id)->first();
        if (! $site instanceof Site) {
            return null;
        }

        $targets = ['customer' => $site->customer_id, 'establishment' => $site->establishment_id, 'site' => $site->id];

        return array_values(array_filter(['sites.update', 'sites.delete'],
            fn (string $permission): bool => $this->domainAccess->allows($actor, $tenantId, $permission, $targets)));
    }

    /** @return list<string>|null */
    private function employeeActions(User $actor, int $tenantId, string $id): ?array
    {
        $employee = Employee::query()->where('tenant_id', $tenantId)->find($id);
        if ($employee === null || ! $this->employees->view($actor, $employee)) {
            return null;
        }

        return array_keys(array_filter([
            'employees.update' => $this->employees->update($actor, $employee),
            'employees.delete' => $this->employees->delete($actor, $employee),
            'onboarding.confirm' => $this->employees->confirmOnboarding($actor, $employee),
        ]));
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @return 'none'|'scoped'|'tenant'
     */
    private function coverage(array $scopes): string
    {
        if ($scopes === []) {
            return 'none';
        }

        return array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Tenant)
            ? 'tenant' : 'scoped';
    }

    /** @return array{membership_id: string, checked_at: string, expires_at: string} */
    private function context(TenantMembership $membership, CarbonImmutable $checked, CarbonImmutable $expires, ?CarbonImmutable $credentialExpiry): array
    {
        return [
            'membership_id' => $membership->id,
            'checked_at' => ApiTimestamp::format($checked),
            'expires_at' => ApiTimestamp::format($credentialExpiry !== null && $credentialExpiry < $expires ? $credentialExpiry : $expires),
        ];
    }
}
