<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\GlobalIdentityKeyException;
use App\Http\Requests\ConsumeTenantInvitationRequest;
use App\Http\Requests\StoreTenantInvitationRequest;
use App\Services\Invitations\TenantInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class TenantInvitationController extends Controller
{
    public function __construct(private readonly TenantInvitationService $invitations) {}

    public function store(StoreTenantInvitationRequest $request): JsonResponse
    {
        /** @var array{email: string, employee_id?: string, grants: list<array{right: array{kind: string, name: string}, scopes: list<array{kind: string, target_id?: string}>, valid_from: string, valid_until: ?string}>} $input */
        $input = $request->validated();
        try {
            $this->invitations->delegateFromRequest(
                $request, $input['email'], $input['grants'], isset($input['employee_id']) ? strtolower($input['employee_id']) : null,
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['grants' => ['The planned access grant is invalid.']]);
        } catch (GlobalIdentityKeyException) {
            return response()->json(['message' => 'Unable to process request.'], 500, ['Cache-Control' => 'no-store']);
        }

        return response()->json(['message' => 'Request accepted.'], 202, ['Cache-Control' => 'no-store']);
    }

    public function accept(ConsumeTenantInvitationRequest $request, string $operationId): Response|JsonResponse
    {
        if (! $this->invitations->accept(
            $operationId, $request->invitationToken(), $request, $request->registration(), $request->employeeProof(),
        )) {
            return response()->json([
                'message' => 'This operation is unavailable.',
                'code' => 'IDENTITY_OPERATION_UNAVAILABLE',
            ], 409, ['Cache-Control' => 'no-store']);
        }

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
