<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use App\Models\EmployeeDocument;
use App\Models\Employment\EmploymentPeriod;
use App\Models\TenantMembership;
use App\Repositories\EmploymentRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\TenantMembershipService;
use App\Services\TenantPayloadCipher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

final readonly class PersonnelEmploymentEnd
{
    public function __construct(
        private EmploymentRepository $employment,
        private TenantMembershipService $memberships,
        private PersonnelEvidenceAccess $evidence,
        private AccessAssignmentService $access,
        private EmployeeEstablishmentAssignmentService $assignments,
        private TenantPayloadCipher $cipher,
        private PrivacyRecovery $privacy,
    ) {}

    public function reviewBoundary(
        TenantMembership $actor,
        int $tenantId,
        string $periodId,
        string $evidenceId,
        EmploymentEndBasis $basis,
        CarbonImmutable $effectiveAt,
        string $authorityReference,
        ?string $expectedEmployeeId = null,
    ): string {
        if ($actor->tenant_id !== $tenantId || $actor->user_id === null) {
            throw new AuthorizationException;
        }
        try {
            $employeeId = $this->employment->employeeForPeriod($tenantId, $periodId);
            if ($expectedEmployeeId !== null && $expectedEmployeeId !== $employeeId) {
                throw new AuthorizationException;
            }

            return $this->evidence->within($actor, $tenantId, $employeeId, function () use (
                $actor, $tenantId, $employeeId, $periodId, $evidenceId, $basis, $effectiveAt, $authorityReference,
            ): string {
                $period = $this->employment->lockPeriod($tenantId, $periodId);
                $document = $this->document($actor, $employeeId, $evidenceId, $basis, EvidenceAction::Observe);
                $governingTerms = $basis === EmploymentEndBasis::FixedTermExpiry
                    ? $this->governingTerms($period, $effectiveAt, $document) : null;
                if (! PrivacyDecision::isCanonicalId($authorityReference) || $effectiveAt <= $period->valid_from
                    || ($basis === EmploymentEndBasis::FixedTermExpiry && ($effectiveAt > now() || $governingTerms === null))) {
                    throw new DomainException('The reviewed boundary must apply to the exact employment period and governing evidence.');
                }
                $id = (string) Str::uuid7();
                DB::table('personnel_employment_end_boundaries')->insert([
                    'id' => $id, 'tenant_id' => $tenantId, 'employee_id' => $employeeId, 'period_id' => $periodId,
                    'evidence_id' => $document->id, 'basis' => $basis->value, 'authority_reference' => $authorityReference,
                    'governing_terms_id' => $governingTerms,
                    'actor_membership_id' => $actor->id, 'effective_at' => $effectiveAt->format('Y-m-d H:i:s.uP'),
                    'recorded_at' => now()->format('Y-m-d H:i:s.uP'),
                ]);

                return $id;
            });
        } catch (ModelNotFoundException) {
            throw new AuthorizationException;
        }
    }

    public function apply(
        TenantMembership $actor,
        int $tenantId,
        string $periodId,
        #[SensitiveParameter] EmploymentEndDecision $decision,
        ?string $expectedEmployeeId = null,
    ): EmploymentPeriod {
        if ($actor->tenant_id !== $tenantId || $actor->user_id === null) {
            throw new AuthorizationException;
        }
        try {
            $employeeId = $this->employment->employeeForPeriod($tenantId, $periodId);
            if ($expectedEmployeeId !== null && $expectedEmployeeId !== $employeeId) {
                throw new AuthorizationException;
            }

            return $this->memberships->changeEmployment($tenantId, $employeeId, function () use (
                $actor, $tenantId, $employeeId, $periodId, $decision,
            ): EmploymentPeriod {
                $this->privacy->assertAvailable();
                $period = $this->employment->lockPeriod($tenantId, $periodId);
                $document = $this->document($actor, $employeeId, $decision->evidenceId, $decision->basis, EvidenceAction::Approve);
                $previous = $period->getAttribute('end_verification');
                if ($previous !== $decision->replacesApproval || ! PrivacyDecision::isCanonicalId($decision->authorityReference)
                    || trim($decision->reason) === '' || mb_strlen($decision->reason) > 1000
                    || $decision->effectiveAt <= $period->valid_from
                    || ($decision->basis === EmploymentEndBasis::FixedTermExpiry && $decision->effectiveAt > now())) {
                    throw new DomainException('A current, evidenced employment-end decision is required.');
                }
                $boundary = $decision->boundaryId !== null && PrivacyDecision::isCanonicalId($decision->boundaryId)
                    ? DB::table('personnel_employment_end_boundaries')->where('id', $decision->boundaryId)
                        ->where('tenant_id', $tenantId)->where('employee_id', $employeeId)->where('period_id', $periodId)
                        ->where('evidence_id', $document->id)->where('basis', $decision->basis->value)
                        ->where('effective_at', $decision->effectiveAt->format('Y-m-d H:i:s.uP'))->first() : null;
                if ($boundary === null || ($decision->basis === EmploymentEndBasis::FixedTermExpiry
                    && (! is_string($boundary->governing_terms_id)
                        || $boundary->governing_terms_id !== $this->governingTerms($period, $decision->effectiveAt, $document)))) {
                    throw new DomainException('An independently reviewed notice, expiry or agreement boundary is required.');
                }
                $this->validateObservations($document, $decision);
                $extendFrom = $period->valid_until !== null && $period->valid_until < $decision->effectiveAt ? $period->valid_until : null;
                $coverage = $decision->coverageEstablishment;
                if ($extendFrom !== null && ($coverage === null || ! Str::isUuid($coverage)
                    || ! $this->access->allows($actor, 'employees.update', AccessScope::establishment($coverage)))) {
                    throw new DomainException('An authorized Establishment assignment must cover an extended interval.');
                }
                $approval = (string) Str::uuid7();
                DB::table('personnel_employment_end_approvals')->insert([
                    'id' => $approval, 'tenant_id' => $tenantId, 'employee_id' => $employeeId, 'period_id' => $periodId,
                    'evidence_id' => $document->id, 'previous_approval_id' => $previous, 'actor_membership_id' => $actor->id,
                    'basis' => $decision->basis->value, 'authority_reference' => $decision->authorityReference,
                    'boundary_id' => $decision->boundaryId,
                    'effective_at' => $decision->effectiveAt->format('Y-m-d H:i:s.uP'), 'recorded_at' => now()->format('Y-m-d H:i:s.uP'),
                    'observations' => json_encode($decision->observations, JSON_THROW_ON_ERROR),
                    'reason_enc' => $this->cipher->seal($tenantId, 'personnel-employment-end', $approval, $decision->reason),
                ]);
                $ended = $this->employment->end($period, $decision->effectiveAt, $document->id, $approval);
                if ($extendFrom !== null && $coverage !== null) {
                    $this->assignments->schedule($tenantId, $employeeId, $coverage, $extendFrom, $decision->effectiveAt);
                }
                $this->recordPurposeBoundaries($ended, $approval, $actor);

                return $ended;
            }, requiredActive: false, decisionActorId: $actor->user_id);
        } catch (ModelNotFoundException) {
            throw new AuthorizationException;
        }
    }

    private function governingTerms(EmploymentPeriod $period, CarbonImmutable $effectiveAt, EmployeeDocument $document): ?string
    {
        $end = $period->valid_until !== null && $period->valid_until < $effectiveAt ? $period->valid_until : $effectiveAt;
        $terms = $this->employment->termsAt($period->tenant_id, $period->id, $end->subMicrosecond());

        return $terms?->evidence_id === $document->id ? $terms->id : null;
    }

    private function recordPurposeBoundaries(EmploymentPeriod $period, string $approval, TenantMembership $actor): void
    {
        $purposes = DB::table('personnel_evidence_purposes')->where('tenant_id', $period->tenant_id)
            ->where('employment_period_id', $period->id)->orderBy('id')->get(['id', 'document_id']);
        foreach ($purposes as $purpose) {
            if (! is_string($purpose->id) || ! is_string($purpose->document_id) || $period->valid_until === null) {
                throw new DomainException('An exact employment purpose boundary is unavailable.');
            }
            $document = EmployeeDocument::query()->where('tenant_id', $period->tenant_id)->findOrFail($purpose->document_id);
            if ($document->getAttribute('erasure_requested_at') !== null) {
                continue;
            }
            $this->privacy->record($document, PrivacyAction::PurposeEvent, $purpose->id, $actor->id, now()->toImmutable(),
                authorityReference: $approval, eventAt: $period->valid_until);
        }
    }

    private function document(TenantMembership $actor, string $employeeId, string $evidenceId, EmploymentEndBasis $basis, EvidenceAction $action): EmployeeDocument
    {
        $classification = $basis->classification();
        $document = Str::isUuid($evidenceId)
            ? EmployeeDocument::query()->where('tenant_id', $actor->tenant_id)->where('employee_id', $employeeId)->find($evidenceId)
            : null;
        if ($document === null || $document->getAttribute('evidence_class') !== $classification->value
            || ! $this->evidence->allows($actor, $employeeId, $classification, $action, $document)) {
            throw new AuthorizationException;
        }

        return $document;
    }

    private function validateObservations(EmployeeDocument $document, #[SensitiveParameter] EmploymentEndDecision $decision): void
    {
        if (! array_is_list($decision->observations) || count($decision->observations) > 30
            || ! array_all($decision->observations, PrivacyDecision::isCanonicalId(...))) {
            throw new DomainException('The evidence references are invalid.');
        }
        $rows = DB::table('personnel_evidence_observations')->where('tenant_id', $document->tenant_id)
            ->where('document_id', $document->id)->whereIn('id', $decision->observations)
            ->where('observed_at', '<=', $decision->effectiveAt->format('Y-m-d H:i:s.uP'))->orderBy('observed_at')->get();
        if ($rows->count() !== count($decision->observations)) {
            throw new DomainException('Evidence must be available for the exact document and effective instant.');
        }
        $signature = $rows->first(fn (object $row): bool => $row->observation === EvidenceObservation::Signature->value
            && $row->signature_form === EvidenceSignature::OriginalWriting->value);
        $receipt = $rows->firstWhere('observation', EvidenceObservation::Receipt->value);
        if ($decision->basis->requiresOriginalWriting() && $signature === null
            || ($decision->basis->requiresReceipt() && ($receipt === null || $signature === null
                || ! is_string($receipt->observed_at) || ! is_string($signature->observed_at)
                || CarbonImmutable::parse($receipt->observed_at) < CarbonImmutable::parse($signature->observed_at)))) {
            throw new DomainException('Verified original writing and applicable receipt evidence are required.');
        }
    }
}
