<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use App\Contracts\WorkEndpointAuthority;
use App\Models\TenantMembership;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\MembershipContext\AuthorizationGeneration;
use App\Services\MembershipContext\CredentialMembershipService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

final readonly class NativeWorkEndpointAuthority implements WorkEndpointAuthority
{
    public function __construct(
        private CredentialMembershipService $credentials,
        private AccessAssignmentService $access,
        private WorkEndpointRegistry $registry,
        private WorkEndpointProofChallenges $challenges,
        private AndroidAttestationStatus $status,
        private AndroidWorkAttestation $attestation,
    ) {}

    /**
     * The intended request, action and scope must be selected by the protected route owner.
     * A challenge can be issued only outside the protected operation.
     */
    public function challenge(Request $request, int $tenantId, string $action, AccessScope $scope): ?string
    {
        $status = $this->fetchStatus($request);
        if ($status === null) {
            return null;
        }
        $approval = $this->approval($request, $tenantId, $action, $scope, $status);

        return $approval === null ? null : $this->challenges->issue($approval['binding']);
    }

    public function prepare(Request $request, string $action, AccessScope $scope): ?Closure
    {
        $nonce = $this->singleHeader($request, 'SecPal-Work-Challenge');
        $signature = $this->singleHeader($request, 'SecPal-Work-Proof');
        if ($nonce === null || strlen($nonce) !== 43 || $signature === null || strlen($signature) > 96) {
            return null;
        }
        $status = $this->fetchStatus($request);
        if ($status === null) {
            return null;
        }

        return function (int $tenantId) use ($request, $action, $scope, $status, $nonce, $signature): bool {
            if (DB::transactionLevel() === 0) {
                return false;
            }
            $approval = $this->approval($request, $tenantId, $action, $scope, $status);

            return $approval !== null && $this->challenges->consume($approval['binding'], $nonce, $signature, $approval['key']);
        };
    }

    private function fetchStatus(Request $request): ?AndroidAttestationRevocations
    {
        $endpoint = $this->singleHeader($request, 'SecPal-Work-Endpoint');

        return DB::transactionLevel() === 0 && $this->attestation->isConfigured()
            && $endpoint !== null && Str::isUuid($endpoint)
            ? $this->status->fetch()
            : null;
    }

    /** @return array{binding: WorkEndpointProofBinding, key: string}|null */
    private function approval(Request $request, int $tenantId, string $action, AccessScope $scope, AndroidAttestationRevocations $status): ?array
    {
        $audience = config('app.url');
        $endpoint = $this->singleHeader($request, 'SecPal-Work-Endpoint');
        if (! $this->attestation->isConfigured()
            || ! is_string($audience) || ! preg_match('#\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?/?\z#', $audience)
            || $endpoint === null || ! Str::isUuid($endpoint)) {
            return null;
        }

        try {
            [$user, $credential] = $this->credentials->requestCredential($request);
            if (! $credential instanceof PersonalAccessToken) {
                return null;
            }
            $requestDigest = hash('sha256', serialize([
                $request->getMethod(),
                $request->getRequestUri(),
                $request->headers->all('Content-Type'),
                $request->headers->all('If-Match'),
                hash('sha256', $request->getContent()),
            ]));

            return $this->credentials->withCurrent(
                $user,
                $credential,
                fn (TenantMembership $member): bool => $member->tenant_id === $tenantId
                    && $this->access->allows($member, $action, $scope),
                function (TenantMembership $member, AuthorizationGeneration $generation) use ($tenantId, $action, $scope, $status, $endpoint, $audience, $requestDigest): ?array {
                    $key = $this->registry->approvedPublicKey($endpoint, $tenantId, $action, $scope, $status);
                    if ($key === null) {
                        return null;
                    }

                    return [
                        'binding' => new WorkEndpointProofBinding(
                            $tenantId, $member->id, $generation, hash('sha256', $key),
                            rtrim($audience, '/'), $action, $scope, $requestDigest,
                        ),
                        'key' => $key,
                    ];
                },
            );
        } catch (AuthenticationException|AuthorizationException) {
            return null;
        }
    }

    private function singleHeader(Request $request, string $name): ?string
    {
        $values = $request->headers->all($name);

        return count($values) === 1 ? $values[0] : null;
    }
}
