<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\TenantMembership;
use App\Services\EmployeeDocumentStorageService;
use App\Services\TenantPayloadCipher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

final readonly class PersonnelEvidenceService
{
    public function __construct(
        private PersonnelEvidenceAccess $access,
        private EmployeeDocumentStorageService $storage,
        private TenantPayloadCipher $cipher,
        private PrivacyRecovery $privacy,
    ) {}

    /** @param list<RetentionApproval> $approvals */
    public function create(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        EvidenceClassification $classification,
        #[SensitiveParameter] UploadedFile $file,
        #[SensitiveParameter] string $title,
        array $approvals,
    ): string {
        return $this->store($actor, $tenantId, $employeeId, $classification, $file, $title, $approvals, null);
    }

    /** @param list<RetentionApproval> $approvals */
    public function correct(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        EvidenceClassification $classification,
        #[SensitiveParameter] UploadedFile $file,
        #[SensitiveParameter] string $title,
        array $approvals,
        string $previousId,
    ): string {
        return $this->store($actor, $tenantId, $employeeId, $classification, $file, $title, $approvals, $previousId);
    }

    /** @param list<RetentionApproval> $approvals */
    private function store(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        EvidenceClassification $classification,
        #[SensitiveParameter] UploadedFile $file,
        #[SensitiveParameter] string $title,
        array $approvals,
        ?string $previousId,
    ): string {
        $attemptedPath = null;
        try {
            return $this->access->within($actor, $tenantId, $employeeId, function () use (
                $actor, $tenantId, $employeeId, $classification, $file, $title, $approvals, $previousId, &$attemptedPath,
            ): string {
                if (! $this->access->allows($actor, $employeeId, $classification, EvidenceAction::Retention)) {
                    throw new AuthorizationException;
                }
                if ($previousId === null) {
                    if (! $this->access->allows($actor, $employeeId, $classification, EvidenceAction::Create)) {
                        throw new AuthorizationException;
                    }
                } else {
                    $previous = $this->authorizedDocument($actor, $employeeId, $previousId, EvidenceAction::Correct);
                    if (self::classification($previous) !== $classification) {
                        throw new AuthorizationException;
                    }
                }

                RetentionApproval::validateFor($classification, $approvals, now()->toImmutable());
                if ($classification === EvidenceClassification::BwrUpload) {
                    throw new DomainException('BWR copies require a verified destruction and recovery boundary.');
                }
                Validator::make(['file' => $file, 'title' => $title], [
                    'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png'],
                    'title' => ['required', 'string', 'max:255'],
                ])->validate();

                $employee = Employee::withTrashed()->where('tenant_id', $tenantId)->findOrFail($employeeId);

                return $this->storage->store($file, $employee, function (array $stored) use (
                    $actor, $employee, $classification, $title, $approvals, $previousId, &$attemptedPath,
                ): string {
                    $attemptedPath = $stored['file_path'];
                    $document = new EmployeeDocument;
                    $document->id = (string) Str::uuid7();
                    $document->forceFill([
                        'tenant_id' => $employee->tenant_id,
                        'employee_id' => $employee->id,
                        ...$stored,
                        'file_name' => EmployeeDocumentStorageService::safeFilename($stored['file_name']),
                        'uploaded_by' => $actor->user_id,
                        'evidence_class' => $classification->value,
                        'replaces_id' => $previousId,
                        'title' => $title,
                    ])->save();

                    foreach ($approvals as $approval) {
                        DB::table('personnel_evidence_purposes')->insert([
                            'id' => (string) Str::uuid7(),
                            'tenant_id' => $employee->tenant_id,
                            'employee_id' => $employee->id,
                            'document_id' => $document->id,
                            'employment_period_id' => $approval->employmentPeriodId,
                            'rule' => $approval->rule->value,
                            'rule_version' => $approval->ruleVersion,
                            'legal_basis' => $approval->legalBasis,
                            'applicability_reference' => $approval->applicabilityReference,
                            'specific_authority_reference' => $approval->specificAuthorityReference,
                            'reviewed_by_membership_id' => $actor->id,
                            'source_reviewed_on' => $approval->sourceReviewedOn->toDateString(),
                            'review_due_at' => $approval->reviewDueAt->format('Y-m-d H:i:s.uP'),
                        ]);
                    }

                    return $document->id;
                });
            });
        } catch (Throwable $failure) {
            if ($attemptedPath !== null && DB::transactionLevel() === 0) {
                $this->storage->deleteUnreferenced($attemptedPath, $failure);
            }
            throw $failure;
        }
    }

    /** @return list<array{id: string, classification: string, title: ?string, file_name: ?string}> */
    public function metadata(TenantMembership $actor, int $tenantId, string $employeeId): array
    {
        return $this->access->within($actor, $tenantId, $employeeId, function () use ($actor, $tenantId, $employeeId): array {
            $result = [];
            $documents = EmployeeDocument::query()->where('tenant_id', $tenantId)->where('employee_id', $employeeId)
                ->whereNull('erasure_requested_at')->orderBy('id')->get();
            foreach ($documents as $document) {
                $classification = self::classification($document);
                if ($this->access->allows($actor, $employeeId, $classification, EvidenceAction::Metadata, $document)) {
                    $result[] = [
                        'id' => $document->id,
                        'classification' => $classification->value,
                        'title' => $document->title,
                        'file_name' => $document->file_name,
                    ];
                }
            }

            return $result;
        });
    }

    /** @return list<array{id: string}> */
    public function purposeReferences(TenantMembership $actor, int $tenantId, string $employeeId, string $documentId): array
    {
        return $this->access->within($actor, $tenantId, $employeeId, function () use ($actor, $employeeId, $documentId): array {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Retention);

            $references = [];
            foreach ($this->purposes($document)->orderBy('id')->pluck('id') as $id) {
                if (! is_string($id)) {
                    throw new \LogicException('An evidence purpose requires a stored reference.');
                }
                $references[] = ['id' => $id];
            }

            return $references;
        });
    }

    public function read(TenantMembership $actor, int $tenantId, string $employeeId, string $documentId): string
    {
        return $this->content($actor, $tenantId, $employeeId, $documentId, EvidenceAction::Read);
    }

    public function download(TenantMembership $actor, int $tenantId, string $employeeId, string $documentId): string
    {
        return $this->content($actor, $tenantId, $employeeId, $documentId, EvidenceAction::Download);
    }

    public function release(TenantMembership $actor, int $tenantId, string $employeeId, string $documentId): void
    {
        $this->access->within($actor, $tenantId, $employeeId, function () use ($actor, $employeeId, $documentId): void {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Approve);
            if (self::classification($document) !== EvidenceClassification::Agreement
                || $document->getAttribute('erasure_requested_at') !== null) {
                throw new AuthorizationException;
            }
            if ($document->getAttribute('released_at') === null) {
                $document->forceFill(['released_at' => now()->toImmutable()])->save();
            }
        });
    }

    public function hold(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        string $documentId,
        EvidenceHoldAuthority $authority,
        string $authorityReference,
        #[SensitiveParameter] string $reason,
        CarbonImmutable $reviewDueAt,
    ): PrivacyDecision {
        return $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $tenantId, $employeeId, $documentId, $authority, $authorityReference, $reason, $reviewDueAt,
        ): PrivacyDecision {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Hold);
            $at = now()->toImmutable();
            if ($document->getAttribute('erasure_requested_at') !== null
                || self::classification($document) === EvidenceClassification::BwrUpload) {
                throw new DomainException('The copy cannot be placed on hold.');
            }
            if (! Str::isUuid($authorityReference) || trim($reason) === '' || mb_strlen($reason) > 1000 || $reviewDueAt <= $at) {
                throw new DomainException('A hold requires a specific authority, reason and review instant.');
            }

            $holdId = (string) Str::uuid7();
            $protected = json_encode(['authority' => $authority->value, 'reference' => $authorityReference, 'reason' => $reason], JSON_THROW_ON_ERROR);
            try {
                $envelope = $this->cipher->seal($tenantId, 'personnel-evidence-hold', $documentId.':'.$holdId, $protected);
            } finally {
                sodium_memzero($protected);
            }
            $action = $authority === EvidenceHoldAuthority::ProcessingRestriction ? PrivacyAction::Restrict : PrivacyAction::Hold;

            return $this->privacy->record($document, $action, $holdId, $actor->id, $at, $reviewDueAt, $authorityReference, $envelope);
        });
    }

    public function releaseHold(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        string $documentId,
        string $holdId,
        string $releaseReference,
    ): PrivacyDecision {
        return $this->access->within($actor, $tenantId, $employeeId, function () use ($actor, $employeeId, $documentId, $holdId, $releaseReference): PrivacyDecision {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Hold);
            if (! Str::isUuid($holdId) || ! Str::isUuid($releaseReference)) {
                throw new DomainException('Hold release requires an exact reference.');
            }

            return $this->privacy->record($document, PrivacyAction::Release, $holdId, $actor->id, now()->toImmutable(),
                authorityReference: $releaseReference);
        });
    }

    public function observe(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        string $documentId,
        EvidenceObservation $observation,
        string $reference,
        CarbonImmutable $observedAt,
        ?EvidenceSignature $form,
    ): string {
        return $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $tenantId, $employeeId, $documentId, $observation, $reference, $observedAt, $form,
        ): string {
            $action = $observation === EvidenceObservation::Approval ? EvidenceAction::Approve : EvidenceAction::Observe;
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, $action);
            $at = now()->toImmutable();
            if ($document->getAttribute('erasure_requested_at') !== null
                || ! Str::isUuid($reference)
                || $observedAt > $at
                || (($observation === EvidenceObservation::Signature) !== ($form !== null))) {
                throw new DomainException('The exact evidence observation and its source are required.');
            }
            $id = (string) Str::uuid7();
            DB::table('personnel_evidence_observations')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'employee_id' => $employeeId,
                'document_id' => $document->id,
                'observation' => $observation->value,
                'signature_form' => $form?->value,
                'observation_reference' => $reference,
                'recorded_by_membership_id' => $actor->id,
                'observed_at' => $observedAt->format('Y-m-d H:i:s.uP'),
                'recorded_at' => $at->format('Y-m-d H:i:s.uP'),
            ]);

            return $id;
        });
    }

    public function recordPurposeEvent(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        string $documentId,
        string $purposeId,
        string $eventReference,
        ?CarbonImmutable $verifiedAt = null,
    ): ?PrivacyDecision {
        return $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $employeeId, $documentId, $purposeId, $eventReference, $verifiedAt,
        ): ?PrivacyDecision {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Retention);
            [$purpose, $rule] = $this->openPurpose($document, $purposeId);
            if (! PrivacyDecision::isCanonicalId($eventReference) || $rule === RetentionRule::BwrUploadCopy) {
                throw new DomainException('The exact applicable purpose event is required.');
            }
            $employmentEnd = $rule->usesEmploymentEnd();
            $event = $employmentEnd ? $this->privacy->currentEmploymentEnd($document, $purpose->employment_period_id, $eventReference) : $verifiedAt;
            if ($event === null || ($employmentEnd && $verifiedAt !== null)
                || (! $employmentEnd && $purpose->event_reference !== null && $purpose->event_reference !== $eventReference)
                || ($purpose->event_reference === $eventReference && CarbonImmutable::parse($purpose->event_at) != $event)) {
                throw new DomainException('The verified purpose event is unavailable or conflicts.');
            }
            if ($purpose->event_reference === $eventReference) {
                return null;
            }

            return $this->privacy->record($document, PrivacyAction::PurposeEvent, $purposeId, $actor->id, now()->toImmutable(),
                authorityReference: $eventReference, eventAt: $event);
        });
    }

    public function reviewCorrectedPurpose(
        TenantMembership $actor, int $tenantId, string $employeeId, string $documentId, string $purposeId,
        string $endApproval, string $reviewReference, CarbonImmutable $reviewDueAt,
    ): PrivacyDecision {
        return $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $employeeId, $documentId, $purposeId, $endApproval, $reviewReference, $reviewDueAt,
        ): PrivacyDecision {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Retention);
            $purpose = PrivacyDecision::isCanonicalId($purposeId)
                ? $this->purposes($document)->where('id', $purposeId)->whereNotNull('closed_at')->first() : null;
            $at = now()->toImmutable();
            if ($purpose === null || ! is_string($purpose->employment_period_id) || ! is_string($purpose->event_reference)
                || $purpose->event_reference !== $endApproval || $purpose->closure_event_reference === $endApproval
                || $document->getAttribute('erasure_requested_at') !== null
                || ! PrivacyDecision::isCanonicalId($endApproval) || ! PrivacyDecision::isCanonicalId($reviewReference)
                || $reviewDueAt <= $at || $this->privacy->isPending($actor->tenant_id, $documentId)) {
                throw new DomainException('An exact superseded employment-purpose closure is required.');
            }
            $effective = $this->privacy->currentEmploymentEnd($document, $purpose->employment_period_id, $endApproval);
            if ($effective === null) {
                throw new DomainException('The corrected employment end is unavailable.');
            }

            return $this->privacy->record($document, PrivacyAction::ReopenPurpose, $purposeId, $actor->id, $at,
                $reviewDueAt, $endApproval, eventAt: $effective, reviewReference: $reviewReference);
        });
    }

    public function closePurpose(
        TenantMembership $actor, int $tenantId, string $employeeId, string $documentId, string $purposeId, string $reviewReference,
    ): PrivacyDecision {
        return $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $employeeId, $documentId, $purposeId, $reviewReference,
        ): PrivacyDecision {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Retention);
            [$purpose, $rule] = $this->openPurpose($document, $purposeId);
            $at = now()->toImmutable();
            $event = $rule->usesEmploymentEnd() && $purpose->event_reference !== null
                ? $this->privacy->currentEmploymentEnd($document, $purpose->employment_period_id, $purpose->event_reference)
                : ($purpose->event_at === null ? null : CarbonImmutable::parse($purpose->event_at));
            if (! PrivacyDecision::isCanonicalId($reviewReference) || $event === null
                || ! in_array($rule->evaluate($event, $at)->state, [RetentionState::Review, RetentionState::PurposeEnded], true)) {
                throw new DomainException('The reviewed purpose still requires preservation or an applicable event.');
            }

            return $this->privacy->record($document, PrivacyAction::ClosePurpose, $purposeId, $actor->id, $at,
                authorityReference: $reviewReference);
        });
    }

    public function renewPurposeReview(
        TenantMembership $actor, int $tenantId, string $employeeId, string $documentId, string $purposeId,
        string $reviewReference, CarbonImmutable $reviewDueAt,
    ): void {
        $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $tenantId, $employeeId, $documentId, $purposeId, $reviewReference, $reviewDueAt,
        ): void {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Retention);
            [$purpose, $rule] = $this->openPurpose($document, $purposeId);
            $at = now()->toImmutable();
            $event = $purpose->event_at === null ? null : CarbonImmutable::parse($purpose->event_at);
            if (! PrivacyDecision::isCanonicalId($reviewReference) || $reviewDueAt <= $at
                || $reviewDueAt <= CarbonImmutable::parse($purpose->review_due_at)
                || ($rule->usesEmploymentEnd() && $purpose->event_reference !== null
                    && $this->privacy->currentEmploymentEnd($document, $purpose->employment_period_id, $purpose->event_reference) != $event)
                || ! in_array($rule->evaluate($event, $at)->state, [RetentionState::Retain, RetentionState::AwaitEvent], true)) {
                throw new DomainException('A current and still applicable purpose review is required.');
            }
            DB::table('personnel_evidence_purpose_reviews')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'employee_id' => $employeeId,
                'document_id' => $document->id, 'purpose_id' => $purposeId,
                'actor_membership_id' => $actor->id, 'authority_reference' => $reviewReference,
                'previous_review_due_at' => $purpose->review_due_at, 'review_due_at' => $reviewDueAt->format('Y-m-d H:i:s.uP'),
                'recorded_at' => $at->format('Y-m-d H:i:s.uP'),
            ]);
            $this->purposes($document)->where('id', $purposeId)->update(['review_due_at' => $reviewDueAt->format('Y-m-d H:i:s.uP')]);
        });
    }

    public function minimize(
        TenantMembership $actor, int $tenantId, string $employeeId, string $documentId, string $purposeId, string $reviewReference,
    ): PrivacyDecision {
        return $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $employeeId, $documentId, $purposeId, $reviewReference,
        ): PrivacyDecision {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Correct);
            $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Retention);
            $this->openPurpose($document, $purposeId);
            if (! PrivacyDecision::isCanonicalId($reviewReference) || $this->privacy->isPending($actor->tenant_id, $documentId)) {
                throw new DomainException('The exact minimization review or prior acknowledgement is unavailable.');
            }

            return $this->privacy->record($document, PrivacyAction::Minimize, $purposeId, $actor->id, now()->toImmutable(),
                authorityReference: $reviewReference);
        });
    }

    public function erase(
        TenantMembership $actor, int $tenantId, string $employeeId, string $documentId, string $reviewReference,
    ): PrivacyDecision {
        return $this->access->within($actor, $tenantId, $employeeId, function () use (
            $actor, $employeeId, $documentId, $reviewReference,
        ): PrivacyDecision {
            $document = $this->authorizedDocument($actor, $employeeId, $documentId, EvidenceAction::Destroy);
            $purposes = $this->purposes($document);
            if (! PrivacyDecision::isCanonicalId($reviewReference) || ! (clone $purposes)->exists()
                || (clone $purposes)->whereNull('closed_at')->exists() || $this->privacy->isPending($actor->tenant_id, $documentId)) {
                throw new DomainException('Business erasure requires every applicable purpose to be reviewed, closed and acknowledged.');
            }
            if ($this->privacy->hasSupersededClosure($actor->tenant_id, $documentId)) {
                throw new DomainException('A superseded employment decision requires renewed retention review.');
            }
            foreach ($purposes->whereNotNull('employment_period_id')->get(['employment_period_id', 'event_reference']) as $purpose) {
                if (! is_string($purpose->employment_period_id) || ! is_string($purpose->event_reference)
                    || $this->privacy->currentEmploymentEnd($document, $purpose->employment_period_id, $purpose->event_reference) === null) {
                    throw new DomainException('A superseded employment decision requires renewed retention review.');
                }
            }

            return $this->privacy->record($document, PrivacyAction::Erase, $reviewReference, $actor->id, now()->toImmutable(),
                authorityReference: $reviewReference);
        });
    }

    private function purposes(EmployeeDocument $document): Builder
    {
        return DB::table('personnel_evidence_purposes')->where('tenant_id', $document->tenant_id)->where('document_id', $document->id);
    }

    /** @return array{object{event_at: ?string, event_reference: ?string, employment_period_id: ?string, review_due_at: string}, RetentionRule} */
    private function openPurpose(EmployeeDocument $document, string $purposeId): array
    {
        $purpose = PrivacyDecision::isCanonicalId($purposeId)
            ? $this->purposes($document)->where('id', $purposeId)->whereNull('closed_at')->first() : null;
        if ($purpose === null || $document->getAttribute('erasure_requested_at') !== null) {
            throw new DomainException('The exact ongoing personnel evidence purpose is unavailable.');
        }
        /** @var object{rule: string, rule_version: string, event_at: ?string, event_reference: ?string, employment_period_id: ?string, review_due_at: string} $purpose */
        $rule = RetentionRule::from($purpose->rule);
        if ($rule !== RetentionRule::ReviewedPurpose && $purpose->rule_version !== RetentionRule::VERSION) {
            throw new DomainException('The reviewed rule version is unavailable.');
        }

        return [$purpose, $rule];
    }

    private function content(
        TenantMembership $actor,
        int $tenantId,
        string $employeeId,
        string $documentId,
        EvidenceAction $action,
    ): string {
        return $this->access->within($actor, $tenantId, $employeeId, fn (): string => $this->storage->retrieve(
            $this->authorizedDocument($actor, $employeeId, $documentId, $action),
        ));
    }

    private function authorizedDocument(
        TenantMembership $actor,
        string $employeeId,
        string $documentId,
        EvidenceAction $action,
    ): EmployeeDocument {
        $document = Str::isUuid($documentId)
            ? EmployeeDocument::query()->where('tenant_id', $actor->tenant_id)->where('employee_id', $employeeId)->find($documentId)
            : null;
        if ($document === null
            || ! $this->access->allows($actor, $employeeId, self::classification($document), $action, $document)) {
            throw new AuthorizationException;
        }

        return $document;
    }

    private static function classification(EmployeeDocument $document): EvidenceClassification
    {
        $value = $document->getAttribute('evidence_class');

        return is_string($value) ? EvidenceClassification::from($value) : throw new AuthorizationException;
    }
}
