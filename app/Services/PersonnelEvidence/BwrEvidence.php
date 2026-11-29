<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use App\Models\Employee;
use App\Models\TenantMembership;
use App\Services\BwrReportingReadiness;
use App\Services\TenantPayloadCipher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/** Authorized observations of the existing manual workflow. There is no file input. */
final readonly class BwrEvidence
{
    public function __construct(private PersonnelEvidenceAccess $access, private TenantPayloadCipher $cipher) {}

    public function record(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        BwrEvidenceKind $kind,
        string $reference,
        CarbonImmutable $observedAt,
        ?string $uploadId = null,
        ?string $registrationState = null,
        #[SensitiveParameter] ?string $bwrIdentifier = null,
    ): string {
        return $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $tenantId, $employeeId, $kind, $reference, $observedAt, $uploadId, $registrationState, $bwrIdentifier,
        ): string {
            $action = $kind === BwrEvidenceKind::RegistrationState ? EvidenceAction::Approve : EvidenceAction::Observe;
            if (! $this->access->allows($actor, $employeeId, EvidenceClassification::BwrUpload, $action)) {
                throw new AuthorizationException;
            }
            $at = now()->toImmutable();
            if (! PrivacyDecision::isCanonicalId($reference) || $observedAt > $at
                || ($kind === BwrEvidenceKind::UploadCompleted) !== ($uploadId === null)
                || ($kind === BwrEvidenceKind::RegistrationState) !== ($registrationState !== null)
                || ($bwrIdentifier !== null && ($registrationState === null || $registrationState === 'pending'
                    || preg_match('/\A[0-9]{7}\z/', $bwrIdentifier) !== 1))) {
                throw new DomainException('The manual BWR evidence is incomplete.');
            }
            if ($uploadId !== null) {
                $this->verifyUpload($tenantId, $employeeId, $uploadId, $observedAt);
            }

            $employee = Employee::withTrashed()->where('tenant_id', $tenantId)->findOrFail($employeeId);
            $resultingId = $bwrIdentifier ?? $employee->bwr_id;
            if (($registrationState === 'active' && ($resultingId === null || preg_match('/\A[0-9]{7}\z/', $resultingId) !== 1))
                || ($bwrIdentifier !== null && Employee::withTrashed()->where('bwr_id', $bwrIdentifier)->whereKeyNot($employeeId)->exists())) {
                throw new DomainException('The manual BWR state requires a valid available identifier.');
            }
            if ($registrationState !== null
                && (! BwrReportingReadiness::permitsTransition($employee->bwr_status, $registrationState)
                    || DB::table('personnel_bwr_evidence')->where('tenant_id', $tenantId)->where('employee_id', $employeeId)
                        ->where('kind', BwrEvidenceKind::RegistrationState->value)
                        ->where('observed_at', '>', $observedAt->format('Y-m-d H:i:s.uP'))->exists())) {
                throw new DomainException('The manual BWR transition is unavailable.');
            }
            $id = (string) Str::uuid7();
            DB::table('personnel_bwr_evidence')->insert([
                'id' => $id, 'tenant_id' => $tenantId, 'employee_id' => $employeeId, 'kind' => $kind->value,
                'upload_id' => $uploadId, 'external_reference' => $reference, 'actor_membership_id' => $actor->id,
                'observed_at' => $observedAt->format('Y-m-d H:i:s.uP'), 'recorded_at' => $at->format('Y-m-d H:i:s.uP'),
                'registration_state' => $registrationState,
                'bwr_identifier_enc' => $bwrIdentifier === null ? null : $this->cipher->seal($tenantId, 'bwr-registration-evidence', $id, $bwrIdentifier),
            ]);
            if ($kind === BwrEvidenceKind::UploadCompleted) {
                $submission = $observedAt->setTimezone('Europe/Berlin')->toDateString();
                if ($employee->bwr_submission_date === null || $employee->bwr_submission_date->toDateString() < $submission) {
                    $employee->updateQuietly(['bwr_submission_date' => $submission]);
                }
            }
            if ($registrationState !== null) {
                $employee->updateQuietly([
                    'bwr_status' => $registrationState,
                    'bwr_id' => $bwrIdentifier ?? $employee->bwr_id,
                    'bwr_registered_at' => $employee->bwr_registered_at ?? ($registrationState === 'active' ? $observedAt : null),
                ]);
            }

            return $id;
        });
    }

    private function verifyUpload(int $tenantId, string $employeeId, string $uploadId, CarbonImmutable $observedAt): void
    {
        if (! PrivacyDecision::isCanonicalId($uploadId)
            || ! DB::table('personnel_bwr_evidence')->where('tenant_id', $tenantId)->where('employee_id', $employeeId)
                ->where('id', $uploadId)->where('kind', BwrEvidenceKind::UploadCompleted->value)
                ->where('observed_at', '<=', $observedAt->format('Y-m-d H:i:s.uP'))->exists()) {
            throw new DomainException('The exact BWR upload evidence is unavailable.');
        }
    }
}
