<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\TenantMembership;
use App\Services\Access\AccessRecipientSelection;
use App\Services\MembershipContext\CredentialMembershipService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class AccessRecipientController extends Controller
{
    public function __construct(private readonly CredentialMembershipService $credentials, private readonly AccessRecipientSelection $recipients) {}

    public function index(Request $request): JsonResponse
    {
        try {
            [$user, $credential] = $this->credentials->requestCredential($request);
            $response = $this->credentials->withCurrent($user, $credential, static fn (): bool => true,
                function (TenantMembership $actor) use ($request): JsonResponse {
                    $query = Validator::make($request->query(), [
                        'search' => ['sometimes', 'required', 'string', 'max:100'],
                        'after' => ['sometimes', 'required', 'uuid'],
                    ])->validate();
                    $search = is_string($query['search'] ?? null) ? $query['search'] : null;
                    $after = is_string($query['after'] ?? null) ? strtolower($query['after']) : null;

                    return response()->json([
                        'active_membership_id' => $actor->id,
                        ...$this->recipients->page($actor, $search, $after),
                    ]);
                });
        } catch (AuthorizationException) {
            $response = response()->json(['message' => 'Insufficient permissions', 'code' => 'FORBIDDEN'], 403);
        }

        return $response->header('Cache-Control', 'private, no-store');
    }
}
