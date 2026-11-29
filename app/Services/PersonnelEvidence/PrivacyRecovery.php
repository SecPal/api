<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use App\Contracts\PersonnelPrivacyJournal;
use App\Models\EmployeeDocument;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/** The application publishes prior decisions and enforces the RecoverySet release fence. */
final readonly class PrivacyRecovery
{
    public function __construct(private ?PersonnelPrivacyJournal $journal = null) {}

    public function assertAvailable(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Personnel privacy access requires a transaction.');
        }
        $state = DB::table('personnel_privacy_state')->where('singleton', true)->sharedLock()->first();
        if ($state === null || $state->quarantined) {
            throw new AuthorizationException('Personnel evidence recovery is pending.');
        }
    }

    public function isPending(int $tenantId, string $documentId): bool
    {
        return DB::table('personnel_privacy_decisions')->where('tenant_id', $tenantId)->where('document_id', $documentId)
            ->whereNull('acknowledged_at')->exists();
    }

    public function record(
        EmployeeDocument $document,
        PrivacyAction $action,
        string $purposeId,
        string $actorMembershipId,
        CarbonImmutable $at,
        ?CarbonImmutable $reviewDueAt = null,
        ?string $authorityReference = null,
        ?string $holdEnvelope = null,
        ?CarbonImmutable $eventAt = null,
        ?string $reviewReference = null,
    ): PrivacyDecision {
        $this->assertAvailable();
        $this->lockPublication();
        $stream = $this->stream() ?? throw new DomainException('The personnel privacy stream is unavailable.');
        $pinnedStream = DB::table('personnel_privacy_state')->where('singleton', true)->value('stream');
        $boundStream = DB::table('personnel_privacy_decisions')->orderByDesc('sequence')->value('stream');
        if (($pinnedStream !== null && $pinnedStream !== $stream) || ($boundStream !== null && $boundStream !== $stream)) {
            throw new DomainException('The personnel privacy stream changed.');
        }
        $sequence = $this->lastSequence(DB::table('personnel_privacy_decisions')) + 1;
        $version = $document->getAttribute('privacy_object_version');
        if (! is_string($version)) {
            throw new DomainException('The exact personnel evidence version is unavailable.');
        }
        $decision = new PrivacyDecision(
            $sequence, $document->tenant_id, $document->id, $version,
            $action, $purposeId, $actorMembershipId, $at, $reviewDueAt, $authorityReference, $eventAt, $reviewReference,
        );
        $this->apply($decision, $holdEnvelope);
        $this->insert($stream, $decision, acknowledged: false);

        return $decision;
    }

    public function nextPending(): ?PrivacyDecision
    {
        $pending = DB::table('personnel_privacy_decisions')->whereNull('acknowledged_at')->orderBy('sequence')->value('canonical_decision');

        return is_string($pending) ? PrivacyDecision::fromBytes($pending) : null;
    }

    /** Invoke after the originating transaction has committed. Failure leaves the record pending. */
    public function acknowledge(int $sequence): bool
    {
        $this->requireOutsideTransaction();
        $stream = $this->stream();
        $journal = $this->journal;
        if ($stream === null || $journal === null) {
            return false;
        }

        return DB::transaction(function () use ($sequence, $stream, $journal): bool {
            $this->assertAvailable();
            $this->lockPublication();
            $entry = DB::table('personnel_privacy_decisions')->where('sequence', $sequence)->first();
            if ($entry === null || $entry->stream !== $stream || ! is_string($entry->canonical_decision)) {
                return false;
            }
            if ($entry->acknowledged_at !== null) {
                return true;
            }
            if (DB::table('personnel_privacy_decisions')->where('sequence', '<', $sequence)->whereNull('acknowledged_at')->exists()) {
                return false;
            }

            $decision = PrivacyDecision::fromBytes($entry->canonical_decision);
            try {
                $signature = $journal->append($stream, $decision);
            } catch (Throwable) {
                return false;
            }
            if (! $this->verifies($decision->receipt($stream), $signature)) {
                return false;
            }
            DB::table('personnel_privacy_decisions')->where('sequence', $sequence)->update(['acknowledged_at' => now()]);

            return true;
        });
    }

    /** Call on the isolated restored database before starting any application consumer. */
    public function quarantine(): void
    {
        $this->requireOutsideTransaction();
        if (DB::table('personnel_privacy_state')->where('singleton', true)->update(['quarantined' => true]) !== 1) {
            throw new LogicException('Personnel privacy recovery state is missing.');
        }
    }

    /**
     * The caller obtains the RecoverySet and sequence boundaries from independent
     * verified recovery evidence. Never derive them from the offered interval.
     */
    public function reconcile(
        string $recoverySet,
        int $snapshotSequence,
        int $latestSequence,
        ?PrivacyInterval $interval,
        ?string $failureClass = null,
    ): bool {
        $this->quarantine();
        $stream = $this->stream();
        if ($interval === null || $stream === null || $interval->stream !== $stream || $interval->recoverySet !== $recoverySet
            || $interval->snapshotSequence !== $snapshotSequence || $interval->latestSequence !== $latestSequence
            || ! $interval->isContinuous() || ! $this->verifies($interval->checkpoint(), $interval->signature)
            || $failureClass === null || $interval->failureClass !== $failureClass
            || $interval->coverageEvidenceId === null || ! PrivacyDecision::isCanonicalId($interval->coverageEvidenceId)
            || $interval->coverageSignature === null
            || ! $this->verifies($interval->coverageStatement(), $interval->coverageSignature, 'recovery_public_key')) {
            return false;
        }

        try {
            return DB::transaction(function () use ($interval, $stream, $snapshotSequence, $latestSequence): bool {
                $state = DB::table('personnel_privacy_state')->where('singleton', true)->lockForUpdate()->first();
                if ($state === null || ! $state->quarantined || ($state->stream !== null && $state->stream !== $stream)) {
                    return false;
                }
                $checkpoint = hash('sha256', $interval->coverageStatement());
                $maximum = $this->lastSequence(DB::table('personnel_privacy_decisions'));
                $acknowledged = $this->lastSequence(DB::table('personnel_privacy_decisions')->whereNotNull('acknowledged_at'));
                if (DB::table('personnel_privacy_decisions')->count() !== $maximum
                    || DB::table('personnel_privacy_decisions')->whereNotNull('acknowledged_at')->count() !== $acknowledged) {
                    return false;
                }
                if ($state->reconciled_checkpoint === $checkpoint && $maximum === $latestSequence && $acknowledged === $latestSequence) {
                    $this->release($stream, $checkpoint);

                    return true;
                }
                if ($acknowledged !== $snapshotSequence || $maximum > $latestSequence
                    || DB::table('personnel_privacy_decisions')->where('stream', '<>', $stream)->exists()) {
                    return false;
                }
                foreach ($interval->entries as $decision) {
                    $existing = DB::table('personnel_privacy_decisions')->where('sequence', $decision->sequence)->first();
                    if ($existing !== null) {
                        if ($existing->canonical_decision !== $decision->canonicalBytes()) {
                            throw new DomainException('Conflicting personnel privacy decision.');
                        }
                        DB::table('personnel_privacy_decisions')->where('sequence', $decision->sequence)->update(['acknowledged_at' => now()]);
                    } else {
                        $this->apply($decision);
                        $this->insert($stream, $decision, acknowledged: true);
                    }
                }
                $this->release($stream, $checkpoint);

                return true;
            });
        } catch (DomainException) {
            return false;
        }
    }

    private function apply(PrivacyDecision $decision, ?string $holdEnvelope = null): void
    {
        $documents = DB::table('employee_documents')->where('tenant_id', $decision->tenantId)->where('id', $decision->documentId);
        $document = (clone $documents)->lockForUpdate()->first();
        if ($document === null || $document->privacy_object_version !== $decision->objectVersion) {
            throw new DomainException('The exact personnel evidence version is unavailable.');
        }
        $holds = DB::table('personnel_evidence_holds')->where('tenant_id', $decision->tenantId)->where('document_id', $decision->documentId);
        $at = $decision->effectiveAt->format('Y-m-d H:i:s.uP');
        if ($decision->action->createsHold()) {
            if ($document->erasure_requested_at !== null || $decision->reviewDueAt === null) {
                throw new DomainException('This evidence cannot be held.');
            }
            DB::table('personnel_evidence_holds')->insert([
                'id' => $decision->purposeId, 'tenant_id' => $decision->tenantId, 'employee_id' => $document->employee_id,
                'document_id' => $decision->documentId, 'placed_by_membership_id' => $decision->actorMembershipId,
                'authority_enc' => $holdEnvelope, 'restricts_processing' => $decision->action === PrivacyAction::Restrict,
                'created_at' => $at, 'review_due_at' => $decision->reviewDueAt->format('Y-m-d H:i:s.uP'),
            ]);

            return;
        }
        if ($decision->action === PrivacyAction::Release) {
            if ($holds->where('id', $decision->purposeId)->whereNull('released_at')->update([
                'released_at' => $at, 'released_by_membership_id' => $decision->actorMembershipId,
                'release_reference' => $decision->authorityReference ?? $decision->purposeId,
            ]) !== 1) {
                throw new DomainException('The exact personnel evidence hold is unavailable.');
            }

            return;
        }
        $purposes = DB::table('personnel_evidence_purposes')->where('tenant_id', $decision->tenantId)->where('document_id', $decision->documentId);
        $purpose = (clone $purposes)->where('id', $decision->purposeId);
        if ($decision->action === PrivacyAction::ClosePurpose) {
            $changed = $purpose->whereNull('closed_at')->whereNotNull('event_reference')->update([
                'closed_at' => $at, 'closure_reference' => $decision->authorityReference ?? $decision->purposeId,
                'closure_event_reference' => DB::raw('event_reference'),
            ]);
            if ($changed !== 1) {
                throw new DomainException('The exact personnel evidence purpose is unavailable.');
            }

            return;
        }
        if ($decision->action->recordsPurposeEvent()) {
            if ($document->erasure_requested_at !== null || $decision->eventAt === null) {
                throw new DomainException('The exact personnel evidence purpose is unavailable.');
            }
            $event = [
                'event_at' => $decision->eventAt->format('Y-m-d H:i:s.uP'),
                'event_reference' => $decision->authorityReference,
            ];
            $changed = $decision->action === PrivacyAction::ReopenPurpose
                ? $purpose->whereNotNull('closed_at')->update([
                    ...$event, 'closed_at' => null, 'closure_reference' => null, 'closure_event_reference' => null,
                    'review_due_at' => $decision->reviewDueAt?->format('Y-m-d H:i:s.uP'),
                ])
                : $purpose->update($event);
            if ($changed !== 1) {
                throw new DomainException('The exact personnel evidence purpose transition is unavailable.');
            }

            return;
        }
        if ($document->erasure_requested_at !== null || $holds->whereNull('released_at')->exists()) {
            throw new DomainException('Protected personnel evidence cannot be erased or minimized.');
        }
        $minimized = ['title_enc' => null, 'file_name_enc' => null, 'description_enc' => null];
        if ($decision->action === PrivacyAction::Minimize) {
            if (! $purposes->where('id', $decision->purposeId)->whereNull('closed_at')->exists()) {
                throw new DomainException('The exact minimization purpose is unavailable.');
            }
            $documents->whereNull('metadata_minimized_at')->update([...$minimized, 'metadata_minimized_at' => $at]);

            return;
        }
        if (! (clone $purposes)->exists() || $purposes->whereNull('closed_at')->exists()) {
            throw new DomainException('Personnel evidence requires every known purpose to close before erasure.');
        }
        if ($this->hasSupersededClosure($decision->tenantId, $decision->documentId)) {
            throw new DomainException('A superseded employment decision requires renewed retention review.');
        }
        $documents->update(['erasure_requested_at' => $at]);
        $documents->update([
            ...$minimized, 'content_unlinked_at' => $at, 'file_path' => null, 'mime_type' => null, 'file_size' => null, 'uploaded_by' => null,
        ]);
    }

    /** Storage must recheck the exact version before opening classified bytes. */
    public function assertContentAvailable(EmployeeDocument $document): void
    {
        $this->assertAvailable();
        $current = EmployeeDocument::query()->where('tenant_id', $document->tenant_id)->whereKey($document->id)->sharedLock()->first();
        if ($current === null || $current->file_path !== $document->file_path
            || $current->getAttribute('privacy_object_version') !== $document->getAttribute('privacy_object_version')
            || ! $this->canProcess($current, now()->toImmutable())) {
            throw new AuthorizationException;
        }
    }

    public function currentEmploymentEnd(EmployeeDocument $document, ?string $periodId, ?string $reference = null): ?CarbonImmutable
    {
        if ($periodId === null) {
            return null;
        }
        $query = DB::table('personnel_employment_end_approvals as approval')
            ->join('employment_periods as period', 'period.end_verification', '=', 'approval.id')
            ->where('approval.tenant_id', $document->tenant_id)->where('approval.employee_id', $document->employee_id)
            ->where('approval.period_id', $periodId);
        if ($reference !== null) {
            $query->where('approval.id', $reference);
        }
        $effective = $query->value('approval.effective_at');

        return is_string($effective) ? CarbonImmutable::parse($effective) : null;
    }

    public function canProcess(EmployeeDocument $document, CarbonImmutable $at): bool
    {
        if ($document->getAttribute('erasure_requested_at') !== null || $this->isPending($document->tenant_id, $document->id)
            || DB::table('personnel_evidence_holds')->where('tenant_id', $document->tenant_id)
                ->where('document_id', $document->id)->where('restricts_processing', true)->whereNull('released_at')->exists()) {
            return false;
        }
        /** @var Collection<int, object{rule: string, rule_version: string, event_at: ?string, event_reference: ?string, employment_period_id: ?string}> $purposes */
        $purposes = DB::table('personnel_evidence_purposes')->where('tenant_id', $document->tenant_id)
            ->where('document_id', $document->id)->whereNull('closed_at')
            ->where('review_due_at', '>', $at->format('Y-m-d H:i:s.uP'))
            ->get(['rule', 'rule_version', 'event_at', 'event_reference', 'employment_period_id']);
        foreach ($purposes as $purpose) {
            $rule = RetentionRule::from($purpose->rule);
            if ($rule !== RetentionRule::ReviewedPurpose && $purpose->rule_version !== RetentionRule::VERSION) {
                continue;
            }
            $event = $purpose->event_at === null ? null : CarbonImmutable::parse($purpose->event_at);
            if ($rule->usesEmploymentEnd()) {
                $verified = $this->currentEmploymentEnd($document, $purpose->employment_period_id, $purpose->event_reference);
                if ($purpose->event_reference !== null && $verified != $event) {
                    continue;
                }
                $event = $verified;
            }
            $state = $rule->evaluate($event, $at)->state;
            if ($state === RetentionState::Retain || $state === RetentionState::AwaitEvent) {
                return true;
            }
        }

        return false;
    }

    private function insert(string $stream, PrivacyDecision $decision, bool $acknowledged): void
    {
        DB::table('personnel_privacy_decisions')->insert([
            'sequence' => $decision->sequence, 'stream' => $stream, 'tenant_id' => $decision->tenantId, 'document_id' => $decision->documentId,
            'canonical_decision' => $decision->canonicalBytes(), 'acknowledged_at' => $acknowledged ? now() : null,
        ]);
    }

    public function hasSupersededClosure(int $tenantId, string $documentId): bool
    {
        return DB::table('personnel_evidence_purposes')->where('tenant_id', $tenantId)->where('document_id', $documentId)
            ->whereNotNull('closed_at')->whereRaw('closure_event_reference IS DISTINCT FROM event_reference')->exists();
    }

    private function release(string $stream, string $checkpoint): void
    {
        DB::table('personnel_privacy_state')->where('singleton', true)->update([
            'quarantined' => false, 'stream' => $stream, 'reconciled_checkpoint' => $checkpoint,
        ]);
    }

    private function lockPublication(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['secpal/personnel-privacy/publication/v1']);
    }

    private function lastSequence(Builder $query): int
    {
        $latest = $query->max('sequence');
        if ($latest !== null && ! is_int($latest)) {
            throw new DomainException('Invalid personnel privacy ordering state.');
        }

        return $latest ?? 0;
    }

    private function stream(): ?string
    {
        $stream = config('personnel-evidence.stream');

        return is_string($stream) && PrivacyDecision::isCanonicalId($stream) ? $stream : null;
    }

    private function verifies(string $body, string $signature, string $keyOption = 'public_key'): bool
    {
        $encodedKey = config('personnel-evidence.'.$keyOption);
        $key = is_string($encodedKey) ? base64_decode($encodedKey, true) : false;
        $bytes = base64_decode($signature, true);
        if ($keyOption === 'recovery_public_key') {
            $publication = config('personnel-evidence.public_key');
            if (is_string($publication) && $key === base64_decode($publication, true)) {
                return false;
            }
        }

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && is_string($bytes) && strlen($bytes) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($bytes, $body, $key);
    }

    private function requireOutsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Personnel privacy publication and recovery require committed database state.');
        }
    }
}
