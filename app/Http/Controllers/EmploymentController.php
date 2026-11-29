<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\EmploymentTermsWriteException;
use App\Http\Middleware\BindActiveMembership;
use App\Http\Requests\EmploymentIntervalRequest;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Employment\EmploymentPeriod;
use App\Models\Organization\EmployeeEstablishmentAssignment;
use App\Models\Organization\Establishment;
use App\Models\Organization\EstablishmentVersion;
use App\Models\TenantMembership;
use App\Repositories\EmploymentRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\EmploymentService;
use App\Services\PersonnelEvidence\EvidenceAction;
use App\Services\PersonnelEvidence\EvidenceClassification;
use App\Services\PersonnelEvidence\PersonnelEvidenceAccess;
use App\Services\TenantMembershipService;
use App\Support\ApiTimestamp;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class EmploymentController extends Controller
{
    public function __construct(
        private readonly AccessAssignmentService $access,
        private readonly EmployeeEstablishmentAssignmentService $assignments,
        private readonly EmploymentRepository $periods,
        private readonly EmploymentService $employment,
        private readonly PersonnelEvidenceAccess $evidence,
        private readonly TenantMembershipService $memberships,
    ) {}

    public function index(Request $request, string $employee): JsonResponse
    {
        $actor = BindActiveMembership::get($request);
        $employee = $this->employee($actor, $employee, 'employees.read');

        return response()->json($this->visiblePeriods($actor, $employee)->get()->map($this->period(...))->all());
    }

    public function store(EmploymentIntervalRequest $request, string $employee): JsonResponse
    {
        $actor = BindActiveMembership::get($request);
        $employee = $this->employee($actor, $employee, 'employees.update');
        $data = $request->validatedInterval();
        $establishment = $this->targetEstablishment($actor, $data['establishment_id']);
        $terms = $data['initial_terms'] ?? throw new \LogicException('Initial employment terms are required.');
        $evidence = strtolower($terms['evidence_id']);
        unset($terms['evidence_id']);

        return $this->write($actor, $employee, function () use ($actor, $employee, $data, $establishment, $evidence, $terms): JsonResponse {
            $this->employee($actor, $employee, 'employees.update');
            abort_unless($this->visibleEvidence($actor, $employee, $evidence), 404);
            $period = $this->employment->start(
                $actor->tenant_id, $employee, $data['valid_from'], $data['valid_until'], $evidence, $terms,
            );
            $this->assignments->schedule($actor->tenant_id, $employee, $establishment, $data['valid_from'], $data['valid_until']);

            return response()->json($this->period($period), 201);
        });
    }

    public function applicableTerms(EmploymentIntervalRequest $request, string $employee, string $period): JsonResponse
    {
        $actor = BindActiveMembership::get($request);
        $employee = $this->employee($actor, $employee, 'employees.read');
        $period = $this->visiblePeriods($actor, $employee)->findOrFail($period);
        $at = $request->effectiveAt();
        $terms = $this->employment->termsAt($actor->tenant_id, $period->id, $at);
        if ($terms === null) {
            return response()->json([
                'code' => 'TERMS_NOT_APPLICABLE',
                'message' => 'Employment terms are unavailable at the requested instant.',
            ], 409);
        }
        $this->readAssignment($actor, $employee, $at);
        $conditions = $terms->conditions();

        return response()->json([
            'id' => $terms->id,
            'employment_period_id' => $period->id,
            'effective_from' => ApiTimestamp::format($terms->effective_from),
            'recorded_at' => ApiTimestamp::format($terms->recorded_at),
            'evidence_id' => $this->visibleEvidence($actor, $employee, $terms->evidence_id) ? $terms->evidence_id : null,
            ...$conditions,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function effectiveAssignment(EmploymentIntervalRequest $request, string $employee): JsonResponse
    {
        $actor = BindActiveMembership::get($request);
        $employee = $this->employee($actor, $employee, 'employees.read');
        $record = $this->readAssignment($actor, $employee, $request->effectiveAt());

        return response()->json($this->assignment($record['assignment'], $record['establishment']));
    }

    public function schedule(EmploymentIntervalRequest $request, string $employee): JsonResponse
    {
        $actor = BindActiveMembership::get($request);
        $employee = $this->employee($actor, $employee, 'employees.update');
        $data = $request->validatedInterval();
        $establishment = $this->targetEstablishment($actor, $data['establishment_id']);

        return $this->write($actor, $employee, function () use ($actor, $employee, $data, $establishment): JsonResponse {
            $this->employee($actor, $employee, 'employees.update');
            $replaces = $data['replaces_assignment_id'] ?? null;
            if ($replaces !== null) {
                $previous = EmployeeEstablishmentAssignment::query()->where('tenant_id', $actor->tenant_id)
                    ->where('employee_id', $employee)->findOrFail($replaces);
                abort_unless($this->access->allows($actor, 'employees.update', AccessScope::establishment($previous->establishment_id)), 404);
            }
            $assignment = $this->assignments->schedule(
                $actor->tenant_id, $employee, $establishment, $data['valid_from'], $data['valid_until'], $replaces,
            );
            $record = $this->assignments->at($actor->tenant_id, $employee, $assignment->valid_from);
            if ($record === null) {
                throw new DomainException('The scheduled assignment has no effective Establishment.');
            }

            return response()->json($this->assignment($assignment, $record['establishment']), 201);
        });
    }

    private function employee(TenantMembership $actor, string $id, string $permission): string
    {
        $scopes = $this->access->scopesFor($actor, $permission);
        abort_if($scopes === [], 403);
        $employee = Employee::query()->where('tenant_id', $actor->tenant_id)->findOrFail($id, ['id'])->id;
        if (! array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Tenant)) {
            $assignment = $this->assignments->at($actor->tenant_id, $employee, now());
            abort_if($assignment === null || ! $this->access->allows(
                $actor, $permission, AccessScope::establishment($assignment['assignment']->establishment_id),
            ), 404);
        }

        return $employee;
    }

    /** @return Builder<EmploymentPeriod> */
    private function visiblePeriods(TenantMembership $actor, string $employee): Builder
    {
        $establishments = [];
        foreach ($this->access->scopesFor($actor, 'employees.read') as $scope) {
            if ($scope->type === AccessScopeType::Tenant) {
                return $this->periods->forEmployee($actor->tenant_id, $employee, null);
            }
            if ($scope->type === AccessScopeType::Establishment && $scope->id !== null) {
                $establishments[] = $scope->id;
            }
        }

        return $this->periods->forEmployee($actor->tenant_id, $employee, $establishments);
    }

    private function targetEstablishment(TenantMembership $actor, string $id): string
    {
        $id = strtolower($id);
        abort_unless(Establishment::query()->where('tenant_id', $actor->tenant_id)->whereKey($id)->exists()
            && $this->access->allows($actor, 'employees.update', AccessScope::establishment($id)), 404);

        return $id;
    }

    /** @return array{assignment: EmployeeEstablishmentAssignment, establishment: EstablishmentVersion} */
    private function readAssignment(TenantMembership $actor, string $employee, CarbonImmutable $at): array
    {
        $record = $this->assignments->at($actor->tenant_id, $employee, $at);
        abort_if($record === null, 404);
        abort_unless($this->access->allows($actor, 'employees.read', AccessScope::tenant())
            || $this->access->allows($actor, 'employees.read', AccessScope::establishment($record['assignment']->establishment_id)), 404);

        return $record;
    }

    private function visibleEvidence(TenantMembership $actor, string $employee, string $evidence): bool
    {
        $document = EmployeeDocument::query()->where('tenant_id', $actor->tenant_id)
            ->where('employee_id', $employee)->whereNull('erasure_requested_at')->find($evidence);
        $class = $document?->getAttribute('evidence_class');

        return $document !== null && is_string($class) && ($classification = EvidenceClassification::tryFrom($class)) !== null
            && $this->evidence->allows($actor, $employee, $classification, EvidenceAction::Metadata, $document);
    }

    /** @param Closure(): JsonResponse $operation */
    private function write(TenantMembership $actor, string $employee, Closure $operation): JsonResponse
    {
        try {
            return $this->memberships->changeEmployment($actor->tenant_id, $employee, static function () use ($operation): JsonResponse {
                $response = $operation();
                $constraints = 'establishment_assignments_within_employment, employment_periods_assignment_coverage, employment_periods_initial_terms_foreign';
                DB::statement('SET CONSTRAINTS '.$constraints.' IMMEDIATE');
                DB::statement('SET CONSTRAINTS '.$constraints.' DEFERRED');

                return $response;
            }, decisionActorId: $actor->user_id);
        } catch (DomainException|EmploymentTermsWriteException|QueryException $failure) {
            $state = $failure instanceof EmploymentTermsWriteException ? $failure->sqlState : (string) $failure->getCode();
            if (! $failure instanceof DomainException && ! in_array($state, ['23503', '23514', '23P01'], true)) {
                throw $failure;
            }

            return response()->json([
                'code' => 'TEMPORAL_CONFLICT',
                'message' => 'The requested interval conflicts with existing effective history.',
            ], 409);
        }
    }

    /** @return array{id: string, employee_id: string, valid_from: string, valid_until: ?string} */
    private function period(EmploymentPeriod $record): array
    {
        return [
            'id' => $record->id, 'employee_id' => $record->employee_id,
            'valid_from' => ApiTimestamp::format($record->valid_from),
            'valid_until' => ApiTimestamp::nullable($record->valid_until),
        ];
    }

    /** @return array<string, mixed> */
    private function assignment(EmployeeEstablishmentAssignment $record, EstablishmentVersion $establishment): array
    {
        return [
            'id' => $record->id, 'employee_id' => $record->employee_id,
            'establishment' => [
                'id' => $establishment->establishment_id, 'name' => $establishment->name,
                'code' => $establishment->code, 'address' => $establishment->address,
            ],
            'valid_from' => ApiTimestamp::format($record->valid_from),
            'valid_until' => ApiTimestamp::nullable($record->valid_until),
        ];
    }
}
