<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PersonnelEvidenceRequest;
use App\Models\TenantMembership;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Services\PersonnelEvidence\BwrEvidence;
use App\Services\PersonnelEvidence\BwrEvidenceKind;
use App\Services\PersonnelEvidence\EmploymentEndBasis;
use App\Services\PersonnelEvidence\EmploymentEndDecision;
use App\Services\PersonnelEvidence\EvidenceClassification;
use App\Services\PersonnelEvidence\EvidenceHoldAuthority;
use App\Services\PersonnelEvidence\EvidenceObservation;
use App\Services\PersonnelEvidence\EvidenceSignature;
use App\Services\PersonnelEvidence\PersonnelEmploymentEnd;
use App\Services\PersonnelEvidence\PersonnelEvidenceService;
use App\Services\PersonnelEvidence\RetentionApproval;
use App\Services\PersonnelEvidence\RetentionRule;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use LogicException;

/** @phpstan-import-type EvidenceCollectionInput from PersonnelEvidenceRequest */
final class PersonnelEvidenceController extends Controller
{
    public function __construct(
        private readonly CredentialMembershipService $credentials,
        private readonly PersonnelEvidenceService $evidence,
        private readonly PersonnelEmploymentEnd $employmentEnd,
        private readonly BwrEvidence $bwr,
    ) {}

    public function index(Request $request, string $employee): JsonResponse|Response
    {
        return $this->within($request, fn (TenantMembership $actor) => response()->json(
            $this->evidence->metadata($actor, $actor->tenant_id, strtolower($employee)),
        ));
    }

    public function create(PersonnelEvidenceRequest $request, string $employee): JsonResponse|Response
    {
        return $this->write($request, strtolower($employee), null);
    }

    public function correct(PersonnelEvidenceRequest $request, string $employee, string $evidence): JsonResponse|Response
    {
        return $this->write($request, strtolower($employee), strtolower($evidence));
    }

    public function content(Request $request, string $employee, string $evidence): JsonResponse|Response
    {
        return $this->within($request, fn (TenantMembership $actor) => response(
            $this->evidence->read($actor, $actor->tenant_id, strtolower($employee), strtolower($evidence)),
            200, ['Content-Type' => 'application/octet-stream'],
        ));
    }

    public function download(Request $request, string $employee, string $evidence): JsonResponse|Response
    {
        return $this->within($request, fn (TenantMembership $actor) => response(
            $this->evidence->download($actor, $actor->tenant_id, strtolower($employee), strtolower($evidence)),
            200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment'],
        ));
    }

    public function release(Request $request, string $employee, string $evidence): JsonResponse|Response
    {
        return $this->within($request, function (TenantMembership $actor) use ($employee, $evidence): Response {
            $this->evidence->release($actor, $actor->tenant_id, strtolower($employee), strtolower($evidence));

            return response()->noContent();
        });
    }

    public function observe(PersonnelEvidenceRequest $request, string $employee, string $evidence): JsonResponse|Response
    {
        /** @var array{observation: string, reference: string, observed_at: string, signature_form?: string} $data */
        $data = $request->validated();

        return $this->within($request, fn (TenantMembership $actor) => $this->reference($this->evidence->observe(
            $actor, $actor->tenant_id, strtolower($employee), strtolower($evidence),
            EvidenceObservation::from($data['observation']), strtolower($data['reference']), CarbonImmutable::parse($data['observed_at']),
            isset($data['signature_form']) ? EvidenceSignature::from($data['signature_form']) : null,
        )));
    }

    public function hold(PersonnelEvidenceRequest $request, string $employee, string $evidence): JsonResponse|Response
    {
        /** @var array{authority: string, authority_reference: string, reason: string, review_due_at: string} $data */
        $data = $request->validated();

        return $this->within($request, fn (TenantMembership $actor) => $this->reference($this->evidence->hold(
            $actor, $actor->tenant_id, strtolower($employee), strtolower($evidence),
            EvidenceHoldAuthority::from($data['authority']), strtolower($data['authority_reference']), $data['reason'],
            CarbonImmutable::parse($data['review_due_at']),
        )->purposeId, 202));
    }

    public function releaseHold(PersonnelEvidenceRequest $request, string $employee, string $evidence, string $hold): JsonResponse|Response
    {
        /** @var string $reference */
        $reference = $request->validated('release_reference');

        return $this->within($request, function (TenantMembership $actor) use ($employee, $evidence, $hold, $reference): Response {
            $this->evidence->releaseHold($actor, $actor->tenant_id, strtolower($employee), strtolower($evidence), strtolower($hold), strtolower($reference));

            return response()->noContent(202);
        });
    }

    public function purposes(Request $request, string $employee, string $evidence): JsonResponse|Response
    {
        return $this->within($request, fn (TenantMembership $actor) => response()->json(
            $this->evidence->purposeReferences($actor, $actor->tenant_id, strtolower($employee), strtolower($evidence)),
        ));
    }

    public function purposeDecision(PersonnelEvidenceRequest $request, string $employee, string $evidence, string $purpose): JsonResponse|Response
    {
        /**
         * @var array{action: 'record_event', event_reference: string, verified_at?: string}
         *                                                                                   |array{action: 'renew_review', review_reference: string, review_due_at: string}
         *                                                                                   |array{action: 'close'|'minimize', review_reference: string}
         *                                                                                   |array{action: 'review_corrected_end', end_approval_id: string, review_reference: string, review_due_at: string} $data
         */
        $data = $request->validated();

        return $this->within($request, function (TenantMembership $actor) use ($employee, $evidence, $purpose, $data): Response {
            $target = [$actor, $actor->tenant_id, strtolower($employee), strtolower($evidence), strtolower($purpose)];
            if ($data['action'] === 'renew_review') {
                $this->evidence->renewPurposeReview(...[
                    ...$target, strtolower($data['review_reference']), CarbonImmutable::parse($data['review_due_at']),
                ]);

                return response()->noContent();
            }

            $decision = match ($data['action']) {
                'record_event' => $this->evidence->recordPurposeEvent(...[
                    ...$target, strtolower($data['event_reference']),
                    isset($data['verified_at']) ? CarbonImmutable::parse($data['verified_at']) : null,
                ]),
                'close' => $this->evidence->closePurpose(...[...$target, strtolower($data['review_reference'])]),
                'minimize' => $this->evidence->minimize(...[...$target, strtolower($data['review_reference'])]),
                'review_corrected_end' => $this->evidence->reviewCorrectedPurpose(...[
                    ...$target, strtolower($data['end_approval_id']), strtolower($data['review_reference']), CarbonImmutable::parse($data['review_due_at']),
                ]),
            };

            return response()->noContent($decision === null ? 204 : 202);
        });
    }

    public function erase(PersonnelEvidenceRequest $request, string $employee, string $evidence): JsonResponse|Response
    {
        /** @var string $reference */
        $reference = $request->validated('review_reference');

        return $this->within($request, function (TenantMembership $actor) use ($employee, $evidence, $reference): Response {
            $this->evidence->erase($actor, $actor->tenant_id, strtolower($employee), strtolower($evidence), strtolower($reference));

            return response()->noContent(202);
        });
    }

    public function reviewEndBoundary(PersonnelEvidenceRequest $request, string $employee, string $period): JsonResponse|Response
    {
        /** @var array{basis: string, evidence_id: string, authority_reference: string, effective_at: string} $data */
        $data = $request->validated();

        return $this->within($request, fn (TenantMembership $actor) => $this->reference($this->employmentEnd->reviewBoundary(
            $actor, $actor->tenant_id, strtolower($period), strtolower($data['evidence_id']), EmploymentEndBasis::from($data['basis']),
            CarbonImmutable::parse($data['effective_at']), strtolower($data['authority_reference']), strtolower($employee),
        )));
    }

    public function decideEnd(PersonnelEvidenceRequest $request, string $employee, string $period): JsonResponse|Response
    {
        /**
         * @var array{
         *     basis: string, evidence_id: string, authority_reference: string, effective_at: string,
         *     reason: string, boundary_id: string, observations?: list<string>,
         *     replaces_approval_id?: string, coverage_establishment_id?: string
         * } $data
         */
        $data = $request->validated();
        $decision = new EmploymentEndDecision(
            EmploymentEndBasis::from($data['basis']), strtolower($data['evidence_id']), strtolower($data['authority_reference']),
            $data['reason'], CarbonImmutable::parse($data['effective_at']), array_map(strtolower(...), $data['observations'] ?? []),
            isset($data['replaces_approval_id']) ? strtolower($data['replaces_approval_id']) : null,
            isset($data['coverage_establishment_id']) ? strtolower($data['coverage_establishment_id']) : null,
            strtolower($data['boundary_id']),
        );

        return $this->within($request, function (TenantMembership $actor) use ($employee, $period, $decision): JsonResponse {
            $result = $this->employmentEnd->apply($actor, $actor->tenant_id, strtolower($period), $decision, strtolower($employee));

            return $this->reference($result->end_verification ?? throw new LogicException('An approved employment end requires a verification reference.'));
        });
    }

    public function recordBwr(PersonnelEvidenceRequest $request, string $employee): JsonResponse|Response
    {
        /** @var array{kind: string, reference: string, observed_at: string, upload_id?: string, registration_state?: string, bwr_id?: string} $data */
        $data = $request->validated();

        return $this->within($request, fn (TenantMembership $actor) => $this->reference($this->bwr->record(
            $actor, $actor->tenant_id, strtolower($employee), BwrEvidenceKind::from($data['kind']), strtolower($data['reference']),
            CarbonImmutable::parse($data['observed_at']), isset($data['upload_id']) ? strtolower($data['upload_id']) : null,
            $data['registration_state'] ?? null, $data['bwr_id'] ?? null,
        )));
    }

    private function write(PersonnelEvidenceRequest $request, string $employee, ?string $previous): JsonResponse|Response
    {
        /** @var EvidenceCollectionInput $data */
        $data = $request->validated();
        $file = $data['file'];
        $classification = EvidenceClassification::from($data['classification']);
        $approvals = array_map(static fn (array $approval): RetentionApproval => new RetentionApproval(
            RetentionRule::from($approval['rule']), $approval['rule_version'], $approval['legal_basis'], strtolower($approval['applicability_reference']),
            CarbonImmutable::parse($approval['source_reviewed_on']), CarbonImmutable::parse($approval['review_due_at']),
            isset($approval['specific_authority_reference']) ? strtolower($approval['specific_authority_reference']) : null,
            isset($approval['employment_period_id']) ? strtolower($approval['employment_period_id']) : null,
        ), $data['approvals']);

        return $this->within($request, fn (TenantMembership $actor) => $this->reference($previous === null
            ? $this->evidence->create($actor, $actor->tenant_id, $employee, $classification, $file, $data['title'], $approvals)
            : $this->evidence->correct($actor, $actor->tenant_id, $employee, $classification, $file, $data['title'], $approvals, $previous)));
    }

    /** @param Closure(TenantMembership): (JsonResponse|Response) $action */
    private function within(Request $request, Closure $action): JsonResponse|Response
    {
        try {
            [$user, $credential] = $this->credentials->requestCredential($request);
            $response = $this->credentials->withCurrent($user, $credential, static fn (): bool => true, $action);
        } catch (AuthorizationException) {
            $response = response()->json(['message' => 'Personnel evidence is unavailable.'], 403);
        } catch (DomainException) {
            $response = response()->json(['message' => 'The requested personnel evidence change is unavailable.'], 409);
        }

        return $response->header('Cache-Control', 'no-store');
    }

    private function reference(string $id, int $status = 201): JsonResponse
    {
        return response()->json(['id' => $id], $status);
    }
}
