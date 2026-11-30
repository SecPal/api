<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use App\Services\PersonnelEvidence\EvidencePermissions;

/** Explicit actions in the clean Tenant authorization contract. */
final class AccessPermissionCatalog
{
    public const ASSIGN_PERMISSION = 'access_assignments.assign_permission';

    public const ASSIGN_ROLE = 'access_assignments.assign_role';

    public const ASSIGN_SCOPE = 'access_assignments.assign_scope';

    public const REVOKE = 'access_assignments.revoke';

    public const READ = 'access_assignments.read';

    public const DISCOVER_RECIPIENTS = 'access_assignments.discover_recipients';

    private const ADMINISTRATION = [self::ASSIGN_PERMISSION, self::ASSIGN_ROLE, self::ASSIGN_SCOPE, self::REVOKE, self::READ];

    // These ceilings allow explicit self-service grants to another member.
    // The resulting functional right still applies only to the linked Employee.
    private const SELF_SERVICE_DELEGATION = [
        'employee.profile.read' => 'access_assignments.delegate_employee_profile_read',
        'onboarding.self.read' => 'access_assignments.delegate_onboarding_self_read',
        'onboarding.self.update' => 'access_assignments.delegate_onboarding_self_update',
    ];

    private const TENANT_WIDE = [
        'customers.create', 'employees.create', 'establishments.create', 'memberships.invite', 'memberships.link_employee', 'users.reset_mfa',
        'onboarding_template.read', 'onboarding_template.create', 'onboarding_template.update', 'onboarding_template.delete',
        'internal_cost_centers.read', 'internal_cost_centers.create', 'internal_cost_centers.update', 'internal_cost_centers.deactivate',
        'qualification.read', 'qualification.write',
        'person.read', 'person.write',
        'cost_center_allocations.read', 'cost_center_allocations.update',
        'reports.generate', 'reports.view', 'reports.export', 'activity_log.read_system',
    ];

    private const SELF_SERVICE = ['employee.profile.read', 'onboarding.self.read', 'onboarding.self.update'];

    private const ESTABLISHMENT = [
        'establishments.read', 'establishments.update', 'establishments.close',
        'employees.read', 'employees.update', 'employees.delete', 'employees.read_sensitive', 'employees.read_salary',
        'employee_document.read', 'employee_document.create', 'employee_document.update', 'employee_document.delete',
        'employee_qualification.read', 'employee_qualification.write',
        'onboarding.read', 'onboarding.create', 'onboarding.update', 'onboarding.delete', 'onboarding.approve', 'onboarding.confirm',
        'works_council.access_employee_files', 'activity_log.read',
    ];

    private const CUSTOMER = [
        'customers.read', 'customers.update', 'customers.delete',
    ];

    private const CONTRACT = [
        'contracts.read', 'contracts.create', 'contracts.update', 'contracts.retire',
        'service_bookings.read', 'service_bookings.create', 'service_bookings.update', 'service_bookings.retire',
    ];

    private const SITE = [
        'sites.read', 'sites.update', 'sites.delete',
        'cost-centers.read', 'cost-centers.create', 'cost-centers.update', 'cost-centers.delete',
        'shifts.read', 'shifts.create', 'shifts.update', 'shifts.delete', 'shifts.publish', 'shifts.approve_as_br',
        'works_council.approve_shift_plans', 'guardbook.write', 'site_documents.read',
    ];

    /** @return list<string> */
    public static function codes(): array
    {
        return [
            ...self::ADMINISTRATION, self::DISCOVER_RECIPIENTS, ...array_values(self::SELF_SERVICE_DELEGATION), ...self::TENANT_WIDE, ...self::SELF_SERVICE,
            ...self::ESTABLISHMENT, ...self::CUSTOMER, ...self::CONTRACT, 'sites.create', ...self::SITE, ...EvidencePermissions::codes(),
        ];
    }

    public static function applies(string $permission, AccessScopeType $scope): bool
    {
        return match (true) {
            $permission === self::DISCOVER_RECIPIENTS => in_array($scope, [AccessScopeType::Tenant, AccessScopeType::RecipientMembership], true),
            $scope === AccessScopeType::RecipientMembership => in_array($permission, self::ADMINISTRATION, true),
            in_array($permission, self::ADMINISTRATION, true) || in_array($permission, self::SELF_SERVICE_DELEGATION, true) => true,
            in_array($permission, self::TENANT_WIDE, true) => $scope === AccessScopeType::Tenant,
            in_array($permission, self::SELF_SERVICE, true) => $scope === AccessScopeType::LinkedEmployee,
            in_array($permission, self::ESTABLISHMENT, true) => in_array($scope, [AccessScopeType::Tenant, AccessScopeType::Establishment], true),
            $permission === 'sites.create' || in_array($permission, self::CUSTOMER, true) => in_array($scope, [AccessScopeType::Tenant, AccessScopeType::Establishment, AccessScopeType::Customer], true),
            in_array($permission, self::CONTRACT, true) => in_array($scope, [AccessScopeType::Tenant, AccessScopeType::Customer], true),
            default => EvidencePermissions::applies($permission, $scope)
                || ($scope !== AccessScopeType::LinkedEmployee && in_array($permission, self::SITE, true)),
        };
    }

    /** @param list<string> $permissions
     * @param  list<AccessScope>  $targets
     */
    public static function permitsAll(array $permissions, array $targets): bool
    {
        return $permissions !== [] && $targets !== [] && array_all($permissions, static fn (string $permission): bool => array_all(
            $targets, static fn (AccessScope $target): bool => self::applies($permission, $target->type),
        ));
    }

    public static function delegationCeiling(string $permission): string
    {
        return self::SELF_SERVICE_DELEGATION[$permission] ?? EvidencePermissions::delegationCeiling($permission);
    }
}
