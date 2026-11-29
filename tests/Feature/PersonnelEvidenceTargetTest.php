<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Contracts\PersonnelPrivacyJournal;
use App\Enums\TenantMembershipState;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\EmployeeDocumentStorageService;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\EmploymentService;
use App\Services\EstablishmentService;
use App\Services\PersonnelEvidence\BwrEvidence;
use App\Services\PersonnelEvidence\BwrEvidenceKind;
use App\Services\PersonnelEvidence\EmploymentEndBasis;
use App\Services\PersonnelEvidence\EmploymentEndDecision;
use App\Services\PersonnelEvidence\EvidenceAction;
use App\Services\PersonnelEvidence\EvidenceClassification;
use App\Services\PersonnelEvidence\EvidenceHoldAuthority;
use App\Services\PersonnelEvidence\EvidenceObservation;
use App\Services\PersonnelEvidence\EvidenceSignature;
use App\Services\PersonnelEvidence\PersonnelEmploymentEnd;
use App\Services\PersonnelEvidence\PersonnelEvidenceService;
use App\Services\PersonnelEvidence\PrivacyAction;
use App\Services\PersonnelEvidence\PrivacyDecision;
use App\Services\PersonnelEvidence\PrivacyInterval;
use App\Services\PersonnelEvidence\PrivacyRecovery;
use App\Services\PersonnelEvidence\RetentionApproval;
use App\Services\PersonnelEvidence\RetentionRule;
use App\Services\TenantMembershipService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses()->group('serial');

beforeEach(function (): void {
    $this->schema = 'personnel_evidence_'.bin2hex(random_bytes(8));
    $this->originalSearchPath = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$this->schema);
    config(['database.connections.pgsql.search_path' => $this->schema]);
    DB::purge();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Schema::hasTable('personnel_evidence_purposes'))->toBeTrue();

    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();
    $this->tenant = Tenant::factory()->create();
    $this->employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
    DB::purge();
    config(['database.connections.pgsql.search_path' => $this->originalSearchPath]);
    DB::statement('DROP SCHEMA '.$this->schema.' CASCADE');
});

it('protects document references and encrypted content against a bypass of the evidence lifecycle', function (): void {
    $document = EmployeeDocument::factory()->contract()->create([
        'employee_id' => $this->employee->id,
        'uploaded_by' => null,
        'evidence_class' => EvidenceClassification::Agreement->value,
    ]);

    expect(fn () => $document->fresh()->forceDelete())->toThrow(QueryException::class, 'Personnel evidence records are retained')
        ->and(fn () => $document->fresh()->delete())->toThrow(QueryException::class, 'Personnel evidence content is immutable')
        ->and(fn () => app(EmployeeDocumentStorageService::class)->delete($document))->toThrow(LogicException::class)
        ->and(fn () => $document->update(['file_path' => 'employees/other.enc']))
        ->toThrow(QueryException::class, 'Personnel evidence content is immutable')
        ->and(fn () => $this->employee->forceDelete())->toThrow(QueryException::class);

    expect(DB::table('employee_documents')->where('id', $document->id)->value('file_path'))
        ->toBe($document->getRawOriginal('file_path'));
});

it('keeps metadata, encrypted content and own release behind separate effective grants', function (): void {
    Storage::fake('local');
    $staff = User::factory()->create();
    $linked = User::factory()->create();
    $memberships = app(TenantMembershipService::class);
    $staffMembership = $memberships->link($this->tenant->id, $staff->id, null);
    $ownMembership = $memberships->link($this->tenant->id, $linked->id, $this->employee->id);
    $class = EvidenceClassification::Agreement;
    $other = EvidenceClassification::Identity;

    $service = app(PersonnelEvidenceService::class);
    $scope = [$this->tenant->id, $this->employee->id];
    $tenant = AccessScope::tenant();
    foreach ([EvidenceAction::Create, EvidenceAction::Retention] as $action) {
        personnelTestGrant($staffMembership, $class->permission($action), $tenant);
    }
    $at = now()->toImmutable();
    $review = new RetentionApproval(RetentionRule::RedundantMaterial, RetentionRule::VERSION, 'GDPR Art. 6(1)(b)',
        (string) Str::uuid7(), $at, $at->addMonth());
    $bytes = "%PDF-1.4\n% Confidential fixture";
    $agreementId = $service->create($staffMembership, ...[
        ...$scope, $class, UploadedFile::fake()->createWithContent('agreement.pdf', $bytes), 'Agreement', [$review],
    ]);
    $agreement = EmployeeDocument::query()->findOrFail($agreementId);
    $restricted = EmployeeDocument::factory()->create([
        'employee_id' => $this->employee->id,
        'uploaded_by' => null,
        'evidence_class' => $other->value,
        'visible_to_employee' => true,
    ]);
    $own = AccessScope::linkedEmployee($this->employee->id);
    personnelTestGrant($staffMembership, $class->permission(EvidenceAction::Metadata), $tenant);
    personnelTestGrant($staffMembership, $class->permission(EvidenceAction::Approve), $tenant);
    personnelTestGrant($ownMembership, (string) $class->ownPermission(EvidenceAction::Metadata), $own);
    personnelTestGrant($ownMembership, (string) $class->ownPermission(EvidenceAction::Download), $own);

    expect(array_column($service->metadata($staffMembership, ...$scope), 'id'))->toBe([$agreement->id])
        ->and($service->metadata($ownMembership, ...$scope))->toBe([])
        ->and(fn () => $service->download($staffMembership, ...[...$scope, $agreement->id]))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->download($ownMembership, ...[...$scope, $restricted->id]))->toThrow(AuthorizationException::class);

    $service->release($staffMembership, ...[...$scope, $agreement->id]);
    expect(array_column($service->metadata($ownMembership, ...$scope), 'id'))->toBe([$agreement->id])
        ->and($service->download($ownMembership, ...[...$scope, $agreement->id]))->toBe($bytes)
        ->and(Storage::disk('local')->get($agreement->file_path))->not->toContain('Confidential fixture');

    $this->travelTo($review->reviewDueAt);
    expect($service->metadata($ownMembership, ...$scope))->toBe([])
        ->and(fn () => $service->download($ownMembership, ...[...$scope, $agreement->id]))->toThrow(AuthorizationException::class);
    $purpose = DB::table('personnel_evidence_purposes')->where('document_id', $agreement->id)->value('id');
    $service->renewPurposeReview($staffMembership, ...[
        ...$scope, $agreement->id, $purpose, (string) Str::uuid7(), $review->reviewDueAt->addDay(),
    ]);
    expect($service->download($ownMembership, ...[...$scope, $agreement->id]))->toBe($bytes)
        ->and(DB::table('personnel_evidence_purpose_reviews')->where('purpose_id', $purpose)->count())->toBe(1);
    $this->travelBack();
    personnelTestGrant($staffMembership, $class->permission(EvidenceAction::Download), $tenant);
    $this->employee->delete();
    expect($service->download($staffMembership, ...[...$scope, $agreement->id]))->toBe($bytes);
});

it('blocks unsupported collection and records a reviewed purpose before publishing encrypted bytes', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $member = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $class = EvidenceClassification::Agreement;
    $service = app(PersonnelEvidenceService::class);
    $file = UploadedFile::fake()->createWithContent('agreement.pdf', "%PDF-1.4\n% Personnel fixture");
    personnelTestGrant($member, $class->permission(EvidenceAction::Create), AccessScope::tenant());
    personnelTestGrant($member, $class->permission(EvidenceAction::Retention), AccessScope::tenant());

    expect(fn () => $service->create($member, $this->tenant->id, $this->employee->id, $class, $file, 'Private agreement', []))
        ->toThrow(DomainException::class);
    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and(DB::table('employee_documents')->count())->toBe(0);

    $at = now()->toImmutable();
    $review = new RetentionApproval(RetentionRule::RedundantMaterial, RetentionRule::VERSION, 'GDPR Art. 6(1)(b)',
        (string) Str::uuid7(), $at, $at->addMonth());
    $id = $service->create($member, $this->tenant->id, $this->employee->id, $class, $file, 'Private agreement', [$review]);
    $document = DB::table('employee_documents')->where('id', $id)->first();
    $purpose = DB::table('personnel_evidence_purposes')->where('document_id', $id)->first();

    expect($document->title_enc)->not->toContain('Private agreement')
        ->and($purpose->rule_version)->toBe(RetentionRule::VERSION)
        ->and($purpose->applicability_reference)->toBe($review->applicabilityReference)
        ->and(Storage::disk('local')->get($document->file_path))->not->toContain('Personnel fixture');
});

it('restricts all ordinary disclosure under a reviewed hold and rechecks access after its release', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $staff = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $class = EvidenceClassification::Agreement;
    foreach ([EvidenceAction::Create, EvidenceAction::Retention, EvidenceAction::Metadata, EvidenceAction::Read, EvidenceAction::Hold] as $action) {
        personnelTestGrant($staff, $class->permission($action), AccessScope::tenant());
    }
    $at = now()->toImmutable();
    $review = new RetentionApproval(RetentionRule::RedundantMaterial, RetentionRule::VERSION, 'GDPR Art. 6(1)(b)',
        (string) Str::uuid7(), $at, $at->addMonth());
    $keys = sodium_crypto_sign_keypair();
    config([
        'personnel-evidence.stream' => (string) Str::uuid7(),
        'personnel-evidence.public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
    ]);
    $journal = new class(sodium_crypto_sign_secretkey($keys)) implements PersonnelPrivacyJournal
    {
        public array $written = [];

        public function __construct(private readonly string $secret) {}

        public function append(string $stream, PrivacyDecision $decision): string
        {
            $bytes = $decision->canonicalBytes();
            $previous = $this->written[$decision->sequence] ?? null;
            if ($previous !== null && $previous !== $bytes) {
                throw new RuntimeException('Conflicting synthetic journal decision.');
            }
            $this->written[$decision->sequence] = $bytes;
            if ($previous === null && $decision->sequence === 1) {
                throw new RuntimeException('Synthetic lost acknowledgement after durable append.');
            }

            return base64_encode(sodium_crypto_sign_detached($decision->receipt($stream), $this->secret));
        }
    };
    app()->instance(PersonnelPrivacyJournal::class, $journal);
    $service = app(PersonnelEvidenceService::class);
    $recovery = app(PrivacyRecovery::class);
    $scope = [$this->tenant->id, $this->employee->id];
    $id = $service->create($staff, ...[
        ...$scope, $class, UploadedFile::fake()->createWithContent('agreement.pdf', "%PDF-1.4\n% Retention fixture"),
        'Restricted agreement', [$review],
    ]);
    $reference = (string) Str::uuid7();
    config(['database.connections.personnel_hold_peer' => config('database.connections.pgsql')]);
    $peer = DB::connection('personnel_hold_peer');
    $peer->beginTransaction();
    try {
        $peer->table('employees')->where('id', $this->employee->id)->lockForUpdate()->first();
        expect(fn () => $service->hold($staff, ...[
            ...$scope, $id, EvidenceHoldAuthority::ProcessingRestriction, $reference, 'Interrupted concurrent action', $at->addDay(),
        ]))->toThrow(DeadlockException::class)
            ->and(DB::table('personnel_privacy_decisions')->count())->toBe(0);
    } finally {
        $peer->rollBack();
        DB::purge('personnel_hold_peer');
    }
    $hold = $service->hold($staff, ...[
        ...$scope, $id, EvidenceHoldAuthority::ProcessingRestriction, $reference, 'Private reason', $at->addDay(),
    ]);
    expect($service->metadata($staff, ...$scope))->toBe([])
        ->and(fn () => $service->read($staff, ...[...$scope, $id]))->toThrow(AuthorizationException::class)
        ->and(DB::table('personnel_evidence_holds')->where('id', $hold->purposeId)->value('authority_enc'))->not->toContain('Private reason')
        ->and($recovery->acknowledge($hold->sequence))->toBeFalse()
        ->and($recovery->acknowledge($hold->sequence))->toBeTrue();

    $release = $service->releaseHold($staff, ...[...$scope, $id, $hold->purposeId, (string) Str::uuid7()]);
    expect($service->metadata($staff, ...$scope))->toBe([])
        ->and($recovery->acknowledge($release->sequence))->toBeTrue()
        ->and($recovery->acknowledge($release->sequence))->toBeTrue()
        ->and(count($journal->written))->toBe(2)
        ->and(array_column($service->metadata($staff, ...$scope), 'id'))->toBe([$id])
        ->and($service->read($staff, ...[...$scope, $id]))->toContain('Retention fixture');
});

it('records the evidence chronology without ending employment by approval, signature or receipt', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $member = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $agreement = EmployeeDocument::factory()->contract()->create([
        'employee_id' => $this->employee->id,
        'uploaded_by' => null,
        'evidence_class' => EvidenceClassification::Agreement->value,
    ]);
    $at = now()->toImmutable();
    $employment = app(EmploymentService::class);
    $site = app(EstablishmentService::class)->create($this->tenant->id, 'Training', null, [
        'street' => 'Hafenstraße', 'house_number' => '12', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
    ]);
    $period = DB::transaction(function () use ($employment, $agreement, $site) {
        $period = $employment->start($this->tenant->id, $this->employee->id, $site->effective_at, null, $agreement->id, [
            'contract_type' => 'full_time',
        ]);
        app(EmployeeEstablishmentAssignmentService::class)->schedule(
            $this->tenant->id, $this->employee->id, $site->establishment_id, $site->effective_at, null,
        );

        return $period;
    });
    $class = EvidenceClassification::Termination;
    foreach ([EvidenceAction::Create, EvidenceAction::Retention, EvidenceAction::Observe, EvidenceAction::Approve, EvidenceAction::Hold] as $action) {
        personnelTestGrant($member, $class->permission($action), AccessScope::tenant());
    }
    $journal = personnelTestConfigureJournal();
    $service = app(PersonnelEvidenceService::class);
    $review = new RetentionApproval(RetentionRule::ClaimDefenseReview, RetentionRule::VERSION, 'GDPR Art. 6(1)(b)',
        (string) Str::uuid7(), $at, $at->addMonth(), employmentPeriodId: $period->id);
    $continuing = new RetentionApproval(RetentionRule::ReviewedPurpose, 'synthetic-case-review-v1', 'GDPR Art. 6(1)(f)',
        (string) Str::uuid7(), $at, $at->addMonth(), specificAuthorityReference: (string) Str::uuid7());
    $id = $service->create($member, $this->tenant->id, $this->employee->id, $class,
        UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\n% End evidence fixture"), 'Notice', [$review, $continuing]);
    foreach (EvidenceObservation::cases() as $observation) {
        $service->observe($member, $this->tenant->id, $this->employee->id, $id, $observation,
            (string) Str::uuid7(), $at, $observation === EvidenceObservation::Signature ? EvidenceSignature::Electronic : null);
    }

    expect(DB::table('personnel_evidence_observations')->where('document_id', $id)->count())->toBe(7)
        ->and($period->fresh()->valid_until)->toBeNull()
        ->and($employment->endHistory($this->tenant->id, $period->id))->toBeEmpty();

    $end = app(PersonnelEmploymentEnd::class);
    $observations = DB::table('personnel_evidence_observations')->where('document_id', $id)->pluck('id')->all();
    $initialEnd = now()->toImmutable()->addDays(2);
    expect(fn () => DB::table('employment_periods')->where('id', $period->id)->update([
        'confirmed_end_at' => $initialEnd->toIso8601String(), 'end_evidence_id' => $id,
    ]))
        ->toThrow(QueryException::class, 'The employment end requires an authorized evidence decision');
    $electronicOnly = new EmploymentEndDecision(EmploymentEndBasis::OrdinaryTermination, $id, (string) Str::uuid7(),
        'Reviewed synthetic end', $initialEnd, $observations);
    expect(fn () => $end->apply($member, $this->tenant->id, $period->id, $electronicOnly))->toThrow(DomainException::class);
    $signed = $service->observe($member, $this->tenant->id, $this->employee->id, $id, EvidenceObservation::Signature,
        (string) Str::uuid7(), $at->subHour(), EvidenceSignature::OriginalWriting);
    $accepted = new EmploymentEndDecision(EmploymentEndBasis::OrdinaryTermination, $id, (string) Str::uuid7(),
        'Reviewed original and receipt', $initialEnd, [...$observations, $signed]);
    expect(fn () => $end->apply($member, $this->tenant->id, $period->id, $accepted))->toThrow(DomainException::class);
    $boundary = $end->reviewBoundary(
        $member, $this->tenant->id, $period->id, $id, EmploymentEndBasis::OrdinaryTermination, $initialEnd, (string) Str::uuid7(),
    );
    $accepted = new EmploymentEndDecision(EmploymentEndBasis::OrdinaryTermination, $id, (string) Str::uuid7(),
        'Reviewed original, receipt and notice boundary', $initialEnd, [...$observations, $signed], boundaryId: $boundary);
    $recorded = $end->apply($member, $this->tenant->id, $period->id, $accepted);
    expect($recorded->valid_until)->toEqual($initialEnd);
    $privacy = app(PrivacyRecovery::class);
    $boundaryEvent = $privacy->nextPending();
    expect($boundaryEvent?->documentId)->toBe($id)
        ->and($boundaryEvent?->eventAt)->toEqual($initialEnd)
        ->and($privacy->acknowledge($boundaryEvent->sequence))->toBeTrue();

    personnelTestGrant($member, 'employees.update', AccessScope::tenant());
    $permitClass = EvidenceClassification::WorkAuthorization;
    foreach ([EvidenceAction::Create, EvidenceAction::Retention, EvidenceAction::Destroy] as $action) {
        personnelTestGrant($member, $permitClass->permission($action), AccessScope::tenant());
    }
    $permitRule = RetentionRule::WorkAuthorizationCopy;
    $permitApproval = new RetentionApproval($permitRule, RetentionRule::VERSION, 'GDPR Art. 6(1)(c)',
        (string) Str::uuid7(), $at, $at->addMonth(), employmentPeriodId: $period->id);
    $permit = $service->create($member, $this->tenant->id, $this->employee->id, $permitClass,
        UploadedFile::fake()->createWithContent('permit.pdf', "%PDF-1.4\n% Synthetic work permit"), 'Permit', [$permitApproval]);
    $purpose = DB::table('personnel_evidence_purposes')->where('document_id', $permit)->value('id');
    $firstEnd = $recorded->getAttribute('end_verification');
    $trigger = $service->recordPurposeEvent($member, $this->tenant->id, $this->employee->id, $permit, $purpose, $firstEnd);
    $this->travelTo($initialEnd);
    $closed = $service->closePurpose($member, $this->tenant->id, $this->employee->id, $permit, $purpose, (string) Str::uuid7());
    if ($trigger !== null) {
        expect($privacy->acknowledge($trigger->sequence))->toBeTrue();
    }
    expect($privacy->acknowledge($closed->sequence))->toBeTrue();
    $snapshot = personnelTestDatabaseSnapshot(false);

    $correctedUntil = $initialEnd->addDay();
    $correctedBoundary = $end->reviewBoundary(
        $member, $this->tenant->id, $period->id, $id, EmploymentEndBasis::OrdinaryTermination, $correctedUntil, (string) Str::uuid7(),
    );
    $correction = new EmploymentEndDecision(EmploymentEndBasis::OrdinaryTermination, $id, (string) Str::uuid7(),
        'Reviewed correction', $correctedUntil, [...$observations, $signed], $recorded->getAttribute('end_verification'),
        $site->establishment_id, $correctedBoundary);
    $restricted = $service->hold($member, $this->tenant->id, $this->employee->id, $id, EvidenceHoldAuthority::ProcessingRestriction,
        (string) Str::uuid7(), 'Synthetic processing restriction', $correctedUntil);
    expect($privacy->acknowledge($restricted->sequence))->toBeTrue()
        ->and(fn () => $end->apply($member, $this->tenant->id, $period->id, $correction))->toThrow(AuthorizationException::class);
    $released = $service->releaseHold($member, $this->tenant->id, $this->employee->id, $id, $restricted->purposeId, (string) Str::uuid7());
    expect($privacy->acknowledge($released->sequence))->toBeTrue();
    $corrected = $end->apply($member, $this->tenant->id, $period->id, $correction);
    $correctedEvent = $privacy->nextPending();
    expect($correctedEvent?->eventAt)->toEqual($correctedUntil)
        ->and($privacy->acknowledge($correctedEvent->sequence))->toBeTrue();
    $secondEvent = $privacy->nextPending();
    if ($secondEvent !== null) {
        expect($secondEvent->eventAt)->toEqual($correctedUntil)
            ->and($privacy->acknowledge($secondEvent->sequence))->toBeTrue();
    }
    expect($corrected->valid_until)->toEqual($correctedUntil)
        ->and($employment->endHistory($this->tenant->id, $period->id)->pluck('valid_until')->all())->toEqual([$initialEnd, $correctedUntil])
        ->and(DB::table('personnel_employment_end_approvals')->where('period_id', $period->id)->count())->toBe(2)
        ->and(DB::table('employee_establishment_assignments')->where('employment_period_id', $period->id)->count())->toBe(2)
        ->and(fn () => $service->erase($member, $this->tenant->id, $this->employee->id, $permit, (string) Str::uuid7()))
        ->toThrow(DomainException::class, 'A superseded employment decision requires renewed retention review.');
    try {
        $recoverySet = (string) Str::uuid7();
        $stream = config('personnel-evidence.stream');
        $coverageKeys = sodium_crypto_sign_keypair();
        config(['personnel-evidence.recovery_public_key' => base64_encode(sodium_crypto_sign_publickey($coverageKeys))]);
        $entries = array_slice($journal['entries']->getArrayCopy(), $closed->sequence);
        $latest = $closed->sequence + count($entries);
        $unsigned = new PrivacyInterval($stream, $recoverySet, $closed->sequence, $latest, $entries, '');
        $signature = base64_encode(sodium_crypto_sign_detached($unsigned->checkpoint(), $journal['signing_key']));
        $covered = personnelCoverInterval(new PrivacyInterval($stream, $recoverySet, $closed->sequence, $latest, $entries, $signature), $coverageKeys);
        personnelTestSelectSnapshot($snapshot);
        expect(DB::table('employment_periods')->where('id', $period->id)->value('end_verification'))->toBe($firstEnd)
            ->and($privacy->reconcile($recoverySet, $closed->sequence, $latest, $covered, 'host-loss'))->toBeTrue()
            ->and(fn () => $service->erase($member, $this->tenant->id, $this->employee->id, $permit, (string) Str::uuid7()))
            ->toThrow(DomainException::class, 'A superseded employment decision requires renewed retention review.');
    } finally {
        personnelTestReleaseSnapshot($snapshot);
    }
    $renewed = $service->reviewCorrectedPurpose($member, $this->tenant->id, $this->employee->id, $permit, $purpose,
        $corrected->getAttribute('end_verification'), (string) Str::uuid7(), $correctedUntil->addDay());
    expect($privacy->acknowledge($renewed->sequence))->toBeTrue()
        ->and(fn () => $service->closePurpose($member, $this->tenant->id, $this->employee->id, $permit, $purpose, (string) Str::uuid7()))
        ->toThrow(DomainException::class);

    $worker = User::factory()->create();
    $memberships = app(TenantMembershipService::class);
    $workerMembership = $memberships->link($this->tenant->id, $worker->id, $this->employee->id);
    personnelTestGrant($workerMembership, 'employees.read', AccessScope::tenant());
    $otherTenant = Tenant::factory()->create();
    $otherMembership = $memberships->link($otherTenant->id, $worker->id, null);
    personnelTestGrant($otherMembership, 'employees.read', AccessScope::tenant());
    $rehireAt = $correctedUntil->addDay();
    $rehire = DB::transaction(function () use ($employment, $rehireAt, $agreement, $site) {
        $period = $employment->start($this->tenant->id, $this->employee->id, $rehireAt, null, $agreement->id, ['contract_type' => 'full_time']);
        app(EmployeeEstablishmentAssignmentService::class)->schedule(
            $this->tenant->id, $this->employee->id, $site->establishment_id, $rehireAt, null,
        );

        return $period;
    });
    $secondPermitApproval = new RetentionApproval($permitRule, RetentionRule::VERSION, 'GDPR Art. 6(1)(c)',
        (string) Str::uuid7(), $at, $at->addMonth(), employmentPeriodId: $rehire->id);
    $secondPermit = $service->create($member, $this->tenant->id, $this->employee->id, $permitClass,
        UploadedFile::fake()->createWithContent('rehire.pdf', "%PDF-1.4\n% Synthetic rehire permit"), 'Rehire permit', [$secondPermitApproval]);
    $secondPurpose = DB::table('personnel_evidence_purposes')->where('document_id', $secondPermit)->value('id');
    expect(fn () => $service->recordPurposeEvent($member, $this->tenant->id, $this->employee->id, $secondPermit, $secondPurpose,
        $corrected->getAttribute('end_verification')))->toThrow(DomainException::class);
    $this->travelTo($correctedUntil);
    try {
        $basis = $employment->basis($this->tenant->id, $this->employee->id, $correctedUntil);
        expect($basis['current'])->toBeNull()
            ->and($basis['future']?->id)->toBe($rehire->id)
            ->and($memberships->reconcile($this->tenant->id, $worker->id)->state)->toBe(TenantMembershipState::Active)
            ->and($memberships->reconcile($otherTenant->id, $worker->id)->state)->toBe(TenantMembershipState::Active);
    } finally {
        $this->travelBack();
    }
});

it('does not collect BWR copies without a supported immediate destruction boundary', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $member = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $class = EvidenceClassification::BwrUpload;
    foreach ([EvidenceAction::Create, EvidenceAction::Retention] as $action) {
        personnelTestGrant($member, $class->permission($action), AccessScope::tenant());
    }
    $at = now()->toImmutable();
    $approval = new RetentionApproval(RetentionRule::BwrUploadCopy, RetentionRule::VERSION, 'GDPR Art. 6(1)(c)',
        (string) Str::uuid7(), $at, $at->addDay());
    $service = app(PersonnelEvidenceService::class);

    expect(fn () => $service->create($member, $this->tenant->id, $this->employee->id, $class,
        UploadedFile::fake()->createWithContent('copy.pdf', "%PDF-1.4\n% BWR fixture"), 'Upload copy', [$approval]))
        ->toThrow(DomainException::class, 'BWR copies require a verified destruction and recovery boundary.')
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(DB::table('employee_documents')->count())->toBe(0);
});

it('requires the governing terms at review and again at an authorized fixed-term expiry', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $member = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $class = EvidenceClassification::Agreement;
    foreach ([EvidenceAction::Create, EvidenceAction::Retention, EvidenceAction::Observe, EvidenceAction::Approve] as $action) {
        personnelTestGrant($member, $class->permission($action), AccessScope::tenant());
    }
    $at = now()->toImmutable();
    $site = app(EstablishmentService::class)->create($this->tenant->id, 'Training', null, [
        'street' => 'Hafenstraße', 'house_number' => '12', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
    ]);
    $purpose = new RetentionApproval(RetentionRule::RedundantMaterial, RetentionRule::VERSION, 'GDPR Art. 6(1)(b)',
        (string) Str::uuid7(), $at, $at->addMonth());
    $service = app(PersonnelEvidenceService::class);
    $file = UploadedFile::fake()->createWithContent('agreement.pdf', "%PDF-1.4\n% Synthetic fixed terms");
    $agreement = $service->create($member, $this->tenant->id, $this->employee->id, $class, $file, 'Initial agreement', [$purpose]);
    $amendment = $service->create($member, $this->tenant->id, $this->employee->id, $class, $file, 'Amendment', [$purpose]);
    $employment = app(EmploymentService::class);
    $worker = User::factory()->create();
    $memberships = app(TenantMembershipService::class);
    $linked = $memberships->link($this->tenant->id, $worker->id, $this->employee->id);
    $expiry = $site->effective_at->addHour();
    $period = DB::transaction(function () use ($employment, $site, $agreement, $expiry) {
        $period = $employment->start($this->tenant->id, $this->employee->id, $site->effective_at, $expiry, $agreement, [
            'contract_type' => 'full_time',
        ]);
        app(EmployeeEstablishmentAssignmentService::class)->schedule(
            $this->tenant->id, $this->employee->id, $site->establishment_id, $site->effective_at, $expiry,
        );

        return $period;
    });
    expect($period->valid_until)->toEqual($expiry)
        ->and($period->end_verification)->toBeNull()
        ->and($employment->endHistory($this->tenant->id, $period->id))->toBeEmpty()
        ->and($linked->fresh()->state)->toBe(TenantMembershipState::Active);
    $this->travelTo($expiry->addDay());
    try {
        $end = app(PersonnelEmploymentEnd::class);
        $basis = EmploymentEndBasis::FixedTermExpiry;
        $memberships->reconcileDue();
        expect($linked->fresh()->state)->toBe(TenantMembershipState::Ended)
            ->and($linked->fresh()->user_id)->toBe($worker->id)
            ->and(User::query()->whereKey($worker->id)->exists())->toBeTrue()
            ->and($employment->endHistory($this->tenant->id, $period->id))->toBeEmpty();
        $original = $end->reviewBoundary($member, $this->tenant->id, $period->id, $agreement, $basis, $expiry, (string) Str::uuid7());
        $employment->recordTerms($this->tenant->id, $period->id, $site->effective_at->addMinutes(20), $amendment, [
            'contract_type' => 'part_time',
        ]);
        $decision = new EmploymentEndDecision($basis, $agreement, (string) Str::uuid7(), 'Obsolete terms', $expiry, boundaryId: $original);
        expect(fn () => $end->apply($member, $this->tenant->id, $period->id, $decision))->toThrow(DomainException::class)
            ->and(fn () => $end->reviewBoundary($member, $this->tenant->id, $period->id, $agreement, $basis, $expiry, (string) Str::uuid7()))
            ->toThrow(DomainException::class);
        $reviewed = $end->reviewBoundary($member, $this->tenant->id, $period->id, $amendment, $basis, $expiry, (string) Str::uuid7());
        $current = new EmploymentEndDecision($basis, $amendment, (string) Str::uuid7(), 'Confirmed expiry', $expiry, boundaryId: $reviewed);
        $confirmed = $end->apply($member, $this->tenant->id, $period->id, $current);
        expect($confirmed->valid_until)->toEqual($expiry)
            ->and($confirmed->end_verification)->not->toBeNull()
            ->and($employment->endHistory($this->tenant->id, $period->id)->sole()->verification_id)->toBe($confirmed->end_verification)
            ->and($linked->fresh()->user_id)->toBeNull()
            ->and(User::query()->whereKey($worker->id)->exists())->toBeFalse();
    } finally {
        $this->travelBack();
    }
});

it('publishes the bounded employment period and its scoped assignment through HTTP', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $member = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $class = EvidenceClassification::Agreement;
    foreach ([EvidenceAction::Create, EvidenceAction::Retention] as $action) {
        personnelTestGrant($member, $class->permission($action), AccessScope::tenant());
    }
    foreach (['employees.read', 'employees.update', 'establishments.read'] as $permission) {
        personnelTestGrant($member, $permission, AccessScope::tenant());
    }
    $site = app(EstablishmentService::class)->create($this->tenant->id, 'Training', 'TR', [
        'street' => 'Hafenstraße', 'house_number' => '12', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
    ]);
    $at = $site->effective_at->addDay()->startOfSecond();
    $expiry = $at->addDays(30);
    $purpose = new RetentionApproval(RetentionRule::RedundantMaterial, RetentionRule::VERSION, 'GDPR Art. 6(1)(b)',
        (string) Str::uuid7(), now()->toImmutable(), $expiry->addMonth());
    $evidence = app(PersonnelEvidenceService::class)->create(
        $member, $this->tenant->id, $this->employee->id, $class,
        UploadedFile::fake()->createWithContent('agreement.pdf', "%PDF-1.4\n% Synthetic terms"),
        'Employment agreement', [$purpose],
    );
    $token = $this->postJson('/v1/auth/token', ['email' => $user->emailForDisplay(), 'password' => 'password'])
        ->assertCreated()->json('token');
    $this->withToken($token);
    $employee = '/v1/employees/'.$this->employee->id;
    $uri = $employee.'/employment-periods';
    $payload = [
        'valid_from' => $at->toIso8601String(), 'valid_until' => $expiry->toIso8601String(),
        'establishment_id' => $site->establishment_id,
        'initial_terms' => ['contract_type' => 'part_time', 'weekly_hours' => 32, 'evidence_id' => $evidence],
    ];
    $this->postJson($uri, $payload)->assertNotFound();
    personnelTestGrant($member, $class->permission(EvidenceAction::Metadata), AccessScope::tenant());
    $this->postJson($uri, [...$payload, 'valid_until' => $payload['valid_from']])->assertUnprocessable();
    $id = $this->postJson($uri, $payload)->assertCreated()->assertJsonPath('valid_until', $expiry->toIso8601ZuluString())->json('id');
    $this->postJson($uri, $payload)->assertConflict()->assertJsonPath('code', 'TEMPORAL_CONFLICT');
    $this->getJson($uri)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $id);
    $this->getJson($uri.'/'.$id.'/applicable-terms?effective_at='.urlencode($at->toIso8601String()))->assertOk()
        ->assertJsonPath('evidence_id', $evidence)->assertJsonPath('weekly_hours', 32);
    $assignments = $employee.'/establishment-assignments';
    $initial = $this->getJson($assignments.'?effective_at='.urlencode($at->toIso8601String()))->assertOk()
        ->assertJsonPath('establishment.id', $site->establishment_id)->json('id');
    $target = app(EstablishmentService::class)->create($this->tenant->id, 'Warehouse', 'WH', $site->address);
    $transfer = $at->addDays(2);
    $reassignment = [
        'establishment_id' => $target->establishment_id,
        'valid_from' => $transfer->toIso8601String(),
        'valid_until' => $expiry->toIso8601String(),
    ];
    $this->postJson($assignments, [...$reassignment, 'replaces_assignment_id' => (string) Str::uuid7()])->assertNotFound();
    $this->postJson($assignments, [...$reassignment, 'replaces_assignment_id' => $initial])->assertCreated()
        ->assertJsonPath('establishment.id', $target->establishment_id);
    $this->getJson($assignments.'?effective_at='.urlencode($transfer->subSecond()->toIso8601String()))->assertOk()
        ->assertJsonPath('establishment.id', $site->establishment_id);
    $this->getJson($assignments.'?effective_at='.urlencode($transfer->toIso8601String()))->assertOk()
        ->assertJsonPath('establishment.id', $target->establishment_id);
    $this->getJson($uri.'/'.$id.'/applicable-terms?effective_at='.urlencode($expiry->toIso8601String()))->assertConflict();
    $this->assertDatabaseCount('employment_period_ends', 0);
});

it('records manual BWR upload and declared destruction without granting registration approval', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $member = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $class = EvidenceClassification::BwrUpload;
    personnelTestGrant($member, $class->permission(EvidenceAction::Observe), AccessScope::tenant());
    personnelTestGrant($member, $class->permission(EvidenceAction::Approve), AccessScope::tenant());
    $at = now()->toImmutable();
    $scope = [$this->tenant->id, $this->employee->id];
    $service = app(BwrEvidence::class);
    $upload = $service->record($member, ...[...$scope, BwrEvidenceKind::UploadCompleted, (string) Str::uuid7(), $at]);
    $service->record($member, ...[...$scope, BwrEvidenceKind::CopyDestructionDeclared, (string) Str::uuid7(), $at, $upload]);

    expect($this->employee->fresh()->bwr_status)->toBe('not_registered')
        ->and(DB::table('personnel_bwr_evidence')->where('upload_id', $upload)->value('actor_membership_id'))->toBe($member->id)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(fn () => $service->record($member, ...[
            ...$scope, BwrEvidenceKind::CopyDestructionDeclared, (string) Str::uuid7(), $at, (string) Str::uuid7(),
        ]))->toThrow(DomainException::class);
    $this->employee->updateQuietly(['bwr_status' => 'pending']);
    expect(fn () => $service->record($member, ...[
        ...$scope, BwrEvidenceKind::RegistrationState, (string) Str::uuid7(), $at, $upload, 'active',
    ]))->toThrow(DomainException::class)
        ->and(fn () => $service->record($member, ...[
            ...$scope, BwrEvidenceKind::RegistrationState, (string) Str::uuid7(), $at, $upload, 'active', 'invalid',
        ]))->toThrow(DomainException::class);
    $service->record($member, ...[
        ...$scope, BwrEvidenceKind::RegistrationState, (string) Str::uuid7(), $at, $upload, 'active', '4803627',
    ]);
    expect($this->employee->fresh()->bwr_id)->toBe('4803627');
});

it('quarantines earlier PostgreSQL and ciphertext until an exact authenticated privacy interval is applied', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $member = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $class = EvidenceClassification::Agreement;
    foreach ([EvidenceAction::Create, EvidenceAction::Retention, EvidenceAction::Metadata, EvidenceAction::Download] as $action) {
        personnelTestGrant($member, $class->permission($action), AccessScope::tenant());
    }
    $at = now()->toImmutable();
    $stream = (string) Str::uuid7();
    $set = (string) Str::uuid7();
    $keys = sodium_crypto_sign_keypair();
    $coverageKeys = sodium_crypto_sign_keypair();
    config([
        'personnel-evidence.stream' => $stream,
        'personnel-evidence.public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        'personnel-evidence.recovery_public_key' => base64_encode(sodium_crypto_sign_publickey($coverageKeys)),
    ]);
    $approval = new RetentionApproval(RetentionRule::RedundantMaterial, RetentionRule::VERSION, 'GDPR Art. 6(1)(b)',
        (string) Str::uuid7(), $at, $at->addDay());
    $service = app(PersonnelEvidenceService::class);
    $scope = [$this->tenant->id, $this->employee->id];
    $file = UploadedFile::fake()->createWithContent('agreement.pdf', "%PDF-1.4\n% prior synthetic ciphertext");
    $document = $service->create($member, ...[...$scope, $class, $file, 'Prior filename', [$approval]]);
    $row = DB::table('employee_documents')->where('id', $document)->first();
    $restriction = (string) Str::uuid7();
    $version = hash('sha256', $row->file_path);
    $entry1 = new PrivacyDecision(1, $this->tenant->id, $document, $version, PrivacyAction::Restrict, $restriction, $member->id,
        $at, $at->addDay());
    $entry2 = new PrivacyDecision(2, $this->tenant->id, $document, $version, PrivacyAction::Release, $restriction, $member->id, $at);
    $purposeId = DB::table('personnel_evidence_purposes')->where('document_id', $document)->value('id');
    $entry3 = new PrivacyDecision(3, $this->tenant->id, $document, $version, PrivacyAction::PurposeEvent, $purposeId, $member->id,
        $at, authorityReference: (string) Str::uuid7(), eventAt: $at);
    $entry4 = new PrivacyDecision(4, $this->tenant->id, $document, $version, PrivacyAction::ClosePurpose, $purposeId, $member->id, $at);
    $entry5 = new PrivacyDecision(5, $this->tenant->id, $document, $version, PrivacyAction::Erase, (string) Str::uuid7(), $member->id, $at);
    $ordered = [$entry1, $entry2, $entry3, $entry4];
    $unsigned = new PrivacyInterval($stream, $set, 0, 5, [...$ordered, $entry5], '');
    $signature = base64_encode(sodium_crypto_sign_detached($unsigned->checkpoint(), sodium_crypto_sign_secretkey($keys)));
    $signed = new PrivacyInterval($stream, $set, 0, 5, [...$ordered, $entry5], $signature);
    $otherTenant = new PrivacyDecision(5, $this->tenant->id + 1, $document, $version, PrivacyAction::Erase,
        $entry5->purposeId, $member->id, $at);
    $substituted = new PrivacyInterval($stream, $set, 0, 5, [...$ordered, $otherTenant], $signature);
    $wrongVersion = new PrivacyDecision(5, $this->tenant->id, $document, hash('sha256', 'wrong object'), PrivacyAction::Erase,
        $entry5->purposeId, $member->id, $at);
    $mismatch = new PrivacyInterval($stream, $set, 0, 5, [...$ordered, $wrongVersion], '');
    $mismatchSignature = base64_encode(sodium_crypto_sign_detached($mismatch->checkpoint(), sodium_crypto_sign_secretkey($keys)));
    $signedMismatch = new PrivacyInterval($stream, $set, 0, 5, $mismatch->entries, $mismatchSignature);
    $recovery = app(PrivacyRecovery::class);
    $covered = personnelCoverInterval($signed, $coverageKeys);

    expect($service->download($member, ...[...$scope, $document]))->toContain('prior synthetic ciphertext');
    expect($recovery->reconcile($set, 0, 5, $signed, 'host-loss'))->toBeFalse()
        ->and($recovery->reconcile($set, 0, 5, null))->toBeFalse()
        ->and($recovery->reconcile($set, 0, 5, personnelCoverInterval($substituted, $coverageKeys), 'host-loss'))->toBeFalse()
        ->and($recovery->reconcile($set, 0, 6, $covered, 'host-loss'))->toBeFalse()
        ->and($recovery->reconcile($set, 0, 5, $covered, 'object-loss'))->toBeFalse()
        ->and($recovery->reconcile($set, 0, 5, personnelCoverInterval($signedMismatch, $coverageKeys), 'host-loss'))->toBeFalse()
        ->and(DB::table('personnel_privacy_decisions')->count())->toBe(0)
        ->and(DB::table('personnel_evidence_holds')->count())->toBe(0)
        ->and(fn () => $service->metadata($member, ...$scope))->toThrow(AuthorizationException::class);
    expect($recovery->reconcile($set, 0, 5, $covered, 'host-loss'))->toBeTrue()
        ->and($recovery->reconcile($set, 0, 5, $covered, 'host-loss'))->toBeTrue()
        ->and($service->metadata($member, ...$scope))->toBe([])
        ->and(fn () => $service->download($member, ...[...$scope, $document]))->toThrow(AuthorizationException::class)
        ->and(Storage::disk('local')->exists($row->file_path))->toBeTrue();
});

it('requires evaluated purpose closure before business erasure and leaves physical custody untouched', function (bool $databaseCopy): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $member = app(TenantMembershipService::class)->link($this->tenant->id, $user->id, null);
    $class = EvidenceClassification::Onboarding;
    foreach ([EvidenceAction::Create, EvidenceAction::Retention, EvidenceAction::Metadata, EvidenceAction::Destroy, EvidenceAction::Correct] as $action) {
        personnelTestGrant($member, $class->permission($action), AccessScope::tenant());
    }
    $at = now()->toImmutable();
    $keys = sodium_crypto_sign_keypair();
    $coverageKeys = sodium_crypto_sign_keypair();
    config([
        'personnel-evidence.stream' => (string) Str::uuid7(),
        'personnel-evidence.public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        'personnel-evidence.recovery_public_key' => base64_encode(sodium_crypto_sign_publickey($coverageKeys)),
    ]);
    $published = [];
    $journal = Mockery::mock(PersonnelPrivacyJournal::class);
    $journal->shouldReceive('append')->andReturnUsing(function (string $scope, PrivacyDecision $decision) use ($keys, &$published): string {
        $published[] = $decision;

        return base64_encode(sodium_crypto_sign_detached($decision->receipt($scope), sodium_crypto_sign_secretkey($keys)));
    });
    app()->instance(PersonnelPrivacyJournal::class, $journal);
    $approval = new RetentionApproval(RetentionRule::RedundantMaterial, RetentionRule::VERSION, 'GDPR Art. 6(1)(b)',
        (string) Str::uuid7(), $at, $at->addDay());
    $service = app(PersonnelEvidenceService::class);
    $recovery = app(PrivacyRecovery::class);
    $scope = [$this->tenant->id, $this->employee->id];
    $file = UploadedFile::fake()->createWithContent('draft.pdf', "%PDF-1.4\n% synthetic draft");
    $id = $service->create($member, ...[...$scope, $class, $file, 'Synthetic personal title', [$approval]]);
    $path = DB::table('employee_documents')->where('id', $id)->value('file_path');
    $purpose = DB::table('personnel_evidence_purposes')->where('document_id', $id)->value('id');
    $reviewReference = (string) Str::uuid7();
    $beforeBytes = Storage::disk('local')->get($path);
    $snapshot = personnelTestDatabaseSnapshot($databaseCopy);

    try {
        expect(fn () => $service->erase($member, ...[...$scope, $id, $reviewReference]))->toThrow(DomainException::class)
            ->and(fn () => $service->closePurpose($member, ...[...$scope, $id, $purpose, $reviewReference]))->toThrow(DomainException::class);
        $minimize = $service->minimize($member, ...[...$scope, $id, $purpose, $reviewReference]);
        expect($recovery->acknowledge($minimize->sequence))->toBeTrue()
            ->and($service->metadata($member, ...$scope)[0]['title'])->toBeNull();
        $purposeEnded = $service->recordPurposeEvent($member, ...[...$scope, $id, $purpose, (string) Str::uuid7(), $at]);
        expect($purposeEnded)->toBeInstanceOf(PrivacyDecision::class)
            ->and($service->metadata($member, ...$scope))->toBe([])
            ->and($recovery->acknowledge($purposeEnded->sequence))->toBeTrue();
        $closed = $service->closePurpose($member, ...[...$scope, $id, $purpose, $reviewReference]);
        expect(fn () => $service->erase($member, ...[...$scope, $id, $reviewReference]))->toThrow(DomainException::class)
            ->and($recovery->acknowledge($closed->sequence))->toBeTrue();
        $erased = $service->erase($member, ...[...$scope, $id, $reviewReference]);
        expect($recovery->acknowledge($erased->sequence))->toBeTrue()
            ->and($service->metadata($member, ...$scope))->toBe([])
            ->and(DB::table('employee_documents')->where('id', $id)->value('file_path'))->toBeNull()
            ->and(Storage::disk('local')->exists($path))->toBeTrue();

        personnelTestSelectSnapshot($snapshot);
        Storage::disk('local')->put($path, $beforeBytes);
        expect(DB::scalar('SELECT current_database()'))->toBe($snapshot['copy_database'])
            ->and(DB::scalar('SELECT current_schema()'))->toBe($snapshot['copy_schema'])
            ->and(DB::table('employee_documents')->where('id', $id)->value('content_unlinked_at'))->toBeNull()
            ->and(DB::table('personnel_privacy_decisions')->count())->toBe(0);
        $this->artisan('personnel-evidence:recover', ['--quarantine' => true])->assertSuccessful();
        expect(fn () => $service->metadata($member, ...$scope))->toThrow(AuthorizationException::class);
        $stream = config('personnel-evidence.stream');
        $recoverySet = (string) Str::uuid7();
        $unsigned = new PrivacyInterval($stream, $recoverySet, 0, 4, $published, '');
        $signature = base64_encode(sodium_crypto_sign_detached($unsigned->checkpoint(), sodium_crypto_sign_secretkey($keys)));
        $signed = new PrivacyInterval($stream, $recoverySet, 0, 4, $published, $signature);
        $artifact = tempnam(sys_get_temp_dir(), 'personnel-restore-');
        try {
            file_put_contents($artifact, personnelCoverInterval($signed, $coverageKeys)->serialized());
            $this->artisan('personnel-evidence:recover', [
                '--recovery-set' => $recoverySet, '--snapshot-sequence' => '0', '--latest-sequence' => '4', '--interval' => $artifact,
                '--failure-class' => 'host-loss',
            ])->assertSuccessful();
        } finally {
            unlink($artifact);
        }
        expect($service->metadata($member, ...$scope))->toBe([])
            ->and(DB::table('employee_documents')->where('id', $id)->value('title_enc'))->toBeNull()
            ->and(DB::table('employee_documents')->where('id', $id)->value('file_name_enc'))->toBeNull()
            ->and(Storage::disk('local')->get($path))->toBe($beforeBytes);
    } finally {
        personnelTestReleaseSnapshot($snapshot);
    }
})->with(['database snapshot' => [true], 'pre-provisioned database' => [false]]);

function personnelCoverInterval(PrivacyInterval $interval, string $keys): PrivacyInterval
{
    $evidence = (string) Str::uuid7();
    $coverage = new PrivacyInterval(
        $interval->stream, $interval->recoverySet, $interval->snapshotSequence, $interval->latestSequence,
        $interval->entries, $interval->signature, $evidence, 'host-loss',
    );

    return new PrivacyInterval(
        $interval->stream, $interval->recoverySet, $interval->snapshotSequence, $interval->latestSequence, $interval->entries, $interval->signature,
        $evidence, 'host-loss', base64_encode(sodium_crypto_sign_detached($coverage->coverageStatement(), sodium_crypto_sign_secretkey($keys))),
    );
}

/** @return array{entries: ArrayObject<int, PrivacyDecision>, signing_key: string} */
function personnelTestConfigureJournal(): array
{
    $keys = sodium_crypto_sign_keypair();
    config([
        'personnel-evidence.stream' => (string) Str::uuid7(),
        'personnel-evidence.public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
    ]);
    $journal = Mockery::mock(PersonnelPrivacyJournal::class);
    $entries = new ArrayObject;
    $secret = sodium_crypto_sign_secretkey($keys);
    $journal->shouldReceive('append')->andReturnUsing(function (string $stream, PrivacyDecision $decision) use ($entries, $secret): string {
        $entries->append($decision);

        return base64_encode(sodium_crypto_sign_detached($decision->receipt($stream), $secret));
    });
    app()->instance(PersonnelPrivacyJournal::class, $journal);

    return ['entries' => $entries, 'signing_key' => $secret];
}

/** @return array{database: string, schema: string, copy_database: string, copy_schema: string} */
function personnelTestDatabaseSnapshot(bool $preferDatabase): array
{
    $configuration = config('database.connections.pgsql');
    $source = $configuration['database'];
    $schema = $configuration['search_path'];
    if (app()->environment() !== 'testing' || ! is_string($source) || ! is_string($schema)
        || preg_match('/\A[a-zA-Z0-9_]+\z/', $source) !== 1
        || preg_match('/\Apersonnel_evidence_[a-f0-9]{16}\z/', $schema) !== 1) {
        throw new LogicException('The personnel snapshot test requires an isolated PostgreSQL configuration.');
    }
    $copy = 'personnel_restore_copy_'.bin2hex(random_bytes(8));
    if ($preferDatabase && DB::scalar('SELECT rolcreatedb OR rolsuper FROM pg_roles WHERE rolname = current_user') === true) {
        config(['database.connections.personnel_restore_control' => [...$configuration, 'database' => 'postgres', 'search_path' => 'public']]);
        DB::purge('pgsql');
        DB::connection('personnel_restore_control')->statement(sprintf('CREATE DATABASE "%s" TEMPLATE "%s"', $copy, $source));

        return ['database' => $source, 'schema' => $schema, 'copy_database' => $copy, 'copy_schema' => $schema];
    }

    // A pre-provisioned role can still snapshot application rows in its own
    // database. PostgreSQL derives the columns from the installed schema.
    DB::transaction(function () use ($copy, $schema): void {
        DB::statement('CREATE SCHEMA "'.$copy.'"');
        $tables = DB::table('pg_tables')->where('schemaname', $schema)->orderBy('tablename')->pluck('tablename');
        foreach ($tables as $table) {
            $name = personnelTestPgIdentifier($table);
            $original = '"'.$schema.'".'.$name;
            $target = '"'.$copy.'".'.$name;
            DB::statement('CREATE TABLE '.$target.' (LIKE '.$original.' INCLUDING ALL)');
            $columns = DB::table('information_schema.columns')->where('table_schema', $schema)->where('table_name', $table)
                ->where('is_generated', 'NEVER')->orderBy('ordinal_position')->pluck('column_name')->map(personnelTestPgIdentifier(...))->implode(', ');
            DB::statement('INSERT INTO '.$target.' ('.$columns.') OVERRIDING SYSTEM VALUE SELECT '.$columns.' FROM '.$original);
        }
    });

    return ['database' => $source, 'schema' => $schema, 'copy_database' => $source, 'copy_schema' => $copy];
}

function personnelTestPgIdentifier(mixed $name): string
{
    if (! is_string($name) || preg_match('/\A[a-z][a-z_0-9]{0,62}\z/', $name) !== 1) {
        throw new LogicException('Unexpected identifier in the isolated PostgreSQL snapshot.');
    }

    return '"'.$name.'"';
}

/** @param array{database: string, schema: string, copy_database: string, copy_schema: string} $snapshot */
function personnelTestSelectSnapshot(array $snapshot): void
{
    DB::purge('pgsql');
    config([
        'database.connections.pgsql.database' => $snapshot['copy_database'],
        'database.connections.pgsql.search_path' => $snapshot['copy_schema'],
    ]);
}

/** @param array{database: string, schema: string, copy_database: string, copy_schema: string} $snapshot */
function personnelTestReleaseSnapshot(array $snapshot): void
{
    DB::purge('pgsql');
    config([
        'database.connections.pgsql.database' => $snapshot['database'],
        'database.connections.pgsql.search_path' => $snapshot['schema'],
    ]);
    if ($snapshot['copy_database'] !== $snapshot['database']) {
        DB::connection('personnel_restore_control')->statement('DROP DATABASE '.personnelTestPgIdentifier($snapshot['copy_database']));
        DB::purge('personnel_restore_control');
    } else {
        DB::statement('DROP SCHEMA '.personnelTestPgIdentifier($snapshot['copy_schema']).' CASCADE');
    }
}

function personnelTestGrant(TenantMembership $member, string $permission, AccessScope $scope): void
{
    DB::transaction(fn () => app(AccessAssignmentRepository::class)->issue(
        $member,
        null,
        AccessAssignmentInput::permission($permission, [$scope], now()->toImmutable()->subMinute(), null),
        [],
    ));
}
