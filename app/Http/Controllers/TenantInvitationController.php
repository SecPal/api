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
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class TenantInvitationController extends Controller
{
    public function __construct(private readonly TenantInvitationService $invitations) {}

    public function store(StoreTenantInvitationRequest $request): JsonResponse
    {
        $grants = $request->grants();
        try {
            $invitation = $this->invitations->delegateFromRequest($request, $request->recipient(), $grants);
        } catch (GlobalIdentityKeyException) {
            return $this->unavailable();
        }

        return response()->json(['message' => 'Request accepted.', 'invitation_id' => $invitation->id], 202, ['Cache-Control' => 'no-store']);
    }

    public function consume(ConsumeTenantInvitationRequest $request, string $invitation): Response|JsonResponse
    {
        if (! $this->invitations->accept($invitation, $request->invitationToken(), $request, $request->registration())) {
            return $this->unavailable();
        }

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, string $invitation): Response
    {
        $this->invitations->revokeFromRequest($request, $invitation);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['message' => 'Invitation is unavailable.'], 409, ['Cache-Control' => 'no-store']);
    }
}
