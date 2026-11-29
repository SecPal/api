<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DuplicateResourceException;
use App\Http\Controllers\Controller;
use App\Http\Requests\IndexEmployeeComplianceAlertsRequest;
use App\Http\Requests\IndexEmployeeRequest;
use App\Http\Requests\StoreEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;
use App\Http\Resources\EmployeeResource;
use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Policies\EmployeePolicy;
use App\Services\Access\AccessScope;
use App\Services\EmployeeComplianceService;
use App\Services\MembershipContext\MembershipRequestAuthorization;
use App\Services\TenantDekReader;
use App\Services\TenantKekRegistry;
use App\Services\TenantMembershipService;
use App\Support\LikePattern;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeePolicy $policy, private readonly TenantDekReader $keys) {}

    public function index(IndexEmployeeRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $tenantId = \App\Http\Middleware\BindActiveMembership::get($request)->tenant_id;
        $employees = $this->buildEmployeeIndexQuery($request, $actor, $tenantId)
            ->with('tenantMembership')->orderBy('id')->paginate($request->integer('per_page', 15));

        return $this->keys->withinTenant($tenantId, function () use ($employees, $actor, $request): JsonResponse {
            $employees->through(fn (Employee $employee): EmployeeResource => $this->resource($actor, $employee));

            return EmployeeResource::collection($employees)->response($request);
        });
    }

    public function complianceAlerts(IndexEmployeeComplianceAlertsRequest $request, EmployeeComplianceService $complianceService): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $tenantId = \App\Http\Middleware\BindActiveMembership::get($request)->tenant_id;

        return $this->keys->withinTenant($tenantId, function () use ($request, $complianceService, $actor, $tenantId): JsonResponse {
            /** @var string|null $status */
            $status = $request->input('compliance_status');
            $employees = $this->buildEmployeeIndexQuery($request, $actor, $tenantId)
                ->whereIn('status', [Employee::STATUS_PRE_CONTRACT, Employee::STATUS_ACTIVE, Employee::STATUS_ON_LEAVE])
                ->with('tenantMembership')->orderBy('id')->get()
                ->filter(fn (Employee $employee): bool => $complianceService->hasAlerts($employee, $status))->values();

            $perPage = $request->integer('per_page', 15);
            $page = LengthAwarePaginator::resolveCurrentPage();
            $result = new LengthAwarePaginator(
                $employees->forPage($page, $perPage)->values()->map(fn (Employee $employee): EmployeeResource => $this->resource($actor, $employee)),
                $employees->count(), $perPage, $page, ['path' => $request->url(), 'query' => $request->query()],
            );

            return EmployeeResource::collection($result)->response($request);
        });
    }

    /** @return Builder<Employee> */
    private function buildEmployeeIndexQuery(IndexEmployeeRequest $request, User $actor, int $tenantId): Builder
    {
        $query = $this->policy->visible($actor);
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('establishment_id')) {
            $this->policy->inEstablishments($query, [$request->string('establishment_id')->toString()]);
        }
        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $pattern = '%'.LikePattern::escape($search).'%';
            $emailIndex = str_contains($search, '@') ? Employee::emailBlindIndex($tenantId, $search) : null;
            $query->where(static function (Builder $matches) use ($pattern, $emailIndex): void {
                $matches->where('employee_number', 'like', $pattern)
                    ->when($emailIndex !== null, static fn (Builder $employees) => $employees->orWhere('email_idx', $emailIndex));
            });
        }

        return $query;
    }

    /**
     * Store a newly created employee.
     *
     * POST /v1/employees
     *
     * Membership invitations are handled separately.
     */
    public function store(StoreEmployeeRequest $request, MembershipRequestAuthorization $authorization): JsonResponse
    {
        return $authorization->runUser($request, 'employees.create', AccessScope::tenant(),
            function (TenantMembership $actor) use ($request): JsonResponse {
                $tenantId = $actor->tenant_id;
                $data = $request->validated();
                try {
                    $employee = app(TenantKekRegistry::class)->withLease(function () use ($tenantId, $data): Employee {
                        Tenant::query()->select('id')->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                        $addresses = $data['addresses'] ?? [];
                        unset($data['addresses']);
                        $status = is_string($data['status']) ? $data['status'] : Employee::STATUS_APPLICANT;
                        $employee = Employee::create([
                            'tenant_id' => $tenantId,
                            'employee_number' => $this->generateEmployeeNumber($tenantId),
                            'onboarding_steps' => $status === Employee::STATUS_PRE_CONTRACT ? Employee::getDefaultOnboardingSteps() : null,
                            'onboarding_workflow_status' => Employee::defaultWorkflowStatusForLifecycleStatus($status),
                            ...$data,
                        ]);
                        /** @var array<int, array<string, mixed>> $normalizedAddresses */
                        $normalizedAddresses = is_array($addresses) ? $addresses : [];
                        $this->syncEmployeeAddresses($employee, $normalizedAddresses);

                        return $employee->refresh()->load('addresses');
                    });
                } catch (QueryException $failure) {
                    throw DuplicateResourceException::fromQueryException($failure) ?? $failure;
                }

                return response()->json(['data' => new EmployeeResource($employee)], Response::HTTP_CREATED);
            },
        );
    }

    public function show(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        return $this->employeeResponse($request, $employee);
    }

    /**
     * Update the specified employee.
     *
     * PATCH /api/v1/employees/{employee}
     */
    public function update(UpdateEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        DB::transaction(function () use ($employee, $validated): void {
            $addressesProvided = false;
            $addressPayload = null;
            if (array_key_exists('addresses', $validated)) {
                $addressesProvided = true;
                $addressPayload = $validated['addresses'];
                unset($validated['addresses']);
            }

            if ($validated !== []) {
                $employee->update($validated);
            }

            if ($addressesProvided && $addressPayload !== null) {
                /** @var array<int, array<string, mixed>> $normalizedPayload */
                $normalizedPayload = is_array($addressPayload) ? $addressPayload : [];
                $this->syncEmployeeAddresses($employee, $normalizedPayload);
            }
        });

        return $this->employeeResponse($request, $employee->refresh());
    }

    public function destroy(Request $request, Employee $employee, TenantMembershipService $memberships): Response
    {
        $this->authorize('delete', $employee);
        /** @var User $actor */
        $actor = $request->user();

        $memberships->changeEmployment($employee->tenant_id, $employee->id, fn () => $employee->deleteOrFail(),
            decisionActorId: $actor->id);

        return response()->noContent();
    }

    private function employeeResponse(Request $request, Employee $employee): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $employee->load(['tenantMembership', 'addresses']);
        if ($this->policy->allows($actor, $employee, 'employee_qualification.read')) {
            $employee->load('employeeQualifications.qualification');
        }

        return $this->keys->withinTenant($employee->tenant_id, fn (): JsonResponse => response()->json(['data' => $this->resource($actor, $employee)]));
    }

    private function resource(User $actor, Employee $employee): EmployeeResource
    {
        return new EmployeeResource($employee, $this->policy->allows($actor, $employee, 'employees.read_sensitive'));
    }

    /**
     * @param  array<int, array<string, mixed>>  $addressRows
     */
    private function syncEmployeeAddresses(Employee $employee, array $addressRows): void
    {
        $employee->addresses()->delete();

        foreach ($addressRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            EmployeeAddress::query()->create([
                'employee_id' => $employee->id,
                'tenant_id' => $employee->tenant_id,
                'street' => $this->nullableRequestString($row['street'] ?? null),
                'house_number' => $this->nullableRequestString($row['house_number'] ?? null),
                'postal_code' => $this->nullableRequestString($row['postal_code'] ?? null),
                'city' => $this->nullableRequestString($row['city'] ?? null),
                'supplement' => $this->nullableRequestString($row['supplement'] ?? null),
                'country' => $this->nullableRequestString($row['country'] ?? null),
                'resided_from' => $this->nullableRequestDate($row['resided_from'] ?? null),
                'resided_until' => $this->nullableRequestDate($row['resided_until'] ?? null),
            ]);
        }
    }

    private function nullableRequestString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    private function nullableRequestDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) ? $value : null;
    }

    /**
     * Generate unique employee number for tenant.
     *
     * Format: EMP-YYYY-####
     */
    private function generateEmployeeNumber(int $tenantId): string
    {
        $year = now()->year;
        $prefix = "EMP-{$year}-";

        // Get the latest employee number for this tenant and year
        $latestEmployee = Employee::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('employee_number', 'like', "{$prefix}%")
            ->orderBy('employee_number', 'desc')
            ->lockForUpdate()
            ->first();

        if ($latestEmployee) {
            // Extract the sequence number and increment
            $lastNumber = (int) substr($latestEmployee->employee_number, -4);
            $nextNumber = $lastNumber + 1;
        } else {
            // First employee for this year
            $nextNumber = 1;
        }

        return $prefix.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }
}
