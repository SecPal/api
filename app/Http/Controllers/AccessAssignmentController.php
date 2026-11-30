<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GrantAccessAssignmentRequest;
use App\Models\AccessAssignment;
use App\Models\TenantMembership;
use App\Repositories\AccessAssignmentRepository;
use App\Repositories\TenantMembershipRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessRecipientUnavailable;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Support\ApiTimestamp;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class AccessAssignmentController extends Controller
{
    public function __construct(
        private readonly CredentialMembershipService $credentials,
        private readonly AccessAssignmentService $assignments,
        private readonly AccessAssignmentRepository $records,
        private readonly TenantMembershipRepository $memberships,
    ) {}

    public function index(Request $request, string $membershipId): JsonResponse|Response
    {
        return $this->within($request, $membershipId, fn (TenantMembership $actor, TenantMembership $recipient) => response()->json([
            'data' => array_map(
                fn (array $visible): array => [...$this->projection($visible['assignment']), 'revocable' => $visible['revocable']],
                $this->assignments->visibleTo($actor, $recipient),
            ),
        ]));
    }

    public function store(GrantAccessAssignmentRequest $request, string $membershipId): JsonResponse|Response
    {
        /** @var array{right: array{kind: string, name: string}, scopes: list<array{kind: string, target_id?: string}>, valid_from: string, valid_until: ?string} $data */
        $data = $request->validated();

        return $this->within($request, $membershipId, function (TenantMembership $actor, TenantMembership $recipient) use ($data): JsonResponse {
            try {
                $assignment = $this->assignments->grantForAdministration($actor, $recipient, $data);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['scopes' => ['The access scope or interval is invalid.']]);
            }

            return response()->json($this->projection($assignment), 201);
        });
    }

    public function destroy(Request $request, string $membershipId, string $assignmentId): JsonResponse|Response
    {
        return $this->within($request, $membershipId, function (TenantMembership $actor, TenantMembership $recipient) use ($assignmentId): Response {
            $this->assignments->revoke($actor, $recipient, strtolower($assignmentId));

            return response()->noContent();
        });
    }

    /** @param Closure(TenantMembership, TenantMembership): (JsonResponse|Response) $action */
    private function within(Request $request, string $membershipId, Closure $action): JsonResponse|Response
    {
        try {
            [$user, $credential] = $this->credentials->requestCredential($request);
            $response = $this->credentials->withCurrent($user, $credential, static fn (): bool => true,
                function (TenantMembership $actor) use ($membershipId, $action): JsonResponse|Response {
                    $recipient = Str::isUuid($membershipId)
                        ? $this->memberships->byId($actor->tenant_id, strtolower($membershipId)) : null;
                    if ($recipient === null) {
                        throw (new ModelNotFoundException)->setModel(TenantMembership::class);
                    }

                    return $action($actor, $recipient);
                });
        } catch (ModelNotFoundException|AccessRecipientUnavailable) {
            $response = response()->json(['message' => 'Resource not found', 'code' => 'NOT_FOUND'], 404);
        } catch (AuthorizationException) {
            $response = response()->json(['message' => 'Insufficient permissions', 'code' => 'FORBIDDEN'], 403);
        }

        return $response->header('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> */
    private function projection(AccessAssignment $assignment): array
    {
        $roleId = $assignment->role_id;

        return [
            'id' => $assignment->id,
            'grant' => [
                'right' => $roleId === null
                    ? ['kind' => 'permission', 'name' => $assignment->permission]
                    : ['kind' => 'role', 'name' => $this->records->roleName($assignment->tenant_id, $roleId)],
                'scopes' => array_map(static fn (AccessScope $scope): array => match ($scope->type) {
                    AccessScopeType::Tenant, AccessScopeType::LinkedEmployee => ['kind' => $scope->type->value],
                    default => ['kind' => $scope->type->value, 'target_id' => $scope->id],
                }, $this->records->targets($assignment)),
                'valid_from' => ApiTimestamp::format($assignment->valid_from),
                'valid_until' => ApiTimestamp::nullable($assignment->valid_until),
            ],
            'revoked_at' => ApiTimestamp::nullable($assignment->revoked_at),
        ];
    }
}
