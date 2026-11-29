<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use App\Models\EmployeeDocument;
use App\Models\TenantMembership;
use App\Repositories\EmployeeEstablishmentAssignmentRepository;
use App\Repositories\EmploymentRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\TenantMembershipService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Resolves a personnel resource within the existing account and access authority. */
final readonly class PersonnelEvidenceAccess
{
    public function __construct(
        private TenantMembershipService $memberships,
        private AccessAssignmentService $access,
        private EmploymentRepository $employment,
        private EmployeeEstablishmentAssignmentRepository $establishments,
        private PrivacyRecovery $privacy,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function within(TenantMembership $actor, int $tenantId, string $employeeId, Closure $operation): mixed
    {
        if ($actor->user_id === null || $actor->tenant_id !== $tenantId) {
            throw new AuthorizationException;
        }

        try {
            return $this->memberships->forAccount($actor->user_id, function () use ($tenantId, $employeeId, $operation): mixed {
                $this->privacy->assertAvailable();
                $this->employment->lockEmployee($tenantId, $employeeId, requiredActive: false);

                return $operation();
            });
        } catch (ModelNotFoundException) {
            throw new AuthorizationException;
        }
    }

    public function allows(
        TenantMembership $actor,
        string $employeeId,
        EvidenceClassification $classification,
        EvidenceAction $action,
        ?EmployeeDocument $document = null,
    ): bool {
        if (DB::transactionLevel() === 0
            || ($document !== null && ($document->tenant_id !== $actor->tenant_id || $document->employee_id !== $employeeId))) {
            return false;
        }
        $at = now()->toImmutable();
        if ($document !== null && $action->isOrdinaryProcessing() && ! $this->privacy->canProcess($document, $at)) {
            return false;
        }

        $permission = $classification->permission($action);
        if ($this->access->allows($actor, $permission, AccessScope::tenant())) {
            return true;
        }
        if ($document?->getAttribute('released_at') !== null
            && ($own = $classification->ownPermission($action)) !== null
            && $this->access->allows($actor, $own, AccessScope::linkedEmployee($employeeId))) {
            return true;
        }
        if ($action->isRetentionAdministration()) {
            return false;
        }

        if ($this->establishments->lockEmployment($actor->tenant_id, $employeeId, $at->format('Y-m-d H:i:s.uP')) === null) {
            return false;
        }
        $assignment = $this->establishments->at($actor->tenant_id, $employeeId, $at);

        return $assignment !== null && $this->access->allows(
            $actor,
            $permission,
            AccessScope::establishment($assignment['assignment']->establishment_id),
        );
    }
}
