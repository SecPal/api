<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use App\Models\NativeCredentialAdoption;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\CredentialMembershipRepository;
use App\Repositories\NativeCredentialAdoptionRepository;
use App\Services\TenantMembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Laravel\Sanctum\PersonalAccessToken;
use SensitiveParameter;

final readonly class NativeMembershipAdoption
{
    public function __construct(
        private TenantMembershipService $memberships,
        private MembershipContextService $contexts,
        private CredentialMembershipService $membershipCredentials,
        private CredentialMembershipRepository $credentials,
        private NativeCredentialAdoptionRepository $adoptions,
    ) {}

    /** @return array{MembershipContext, ?string} */
    public function read(User $user, PersonalAccessToken $presented): array
    {
        return $this->memberships->forAccount($user->id, function () use ($user, $presented): array {
            $context = $this->membershipCredentials->readToken($user, $presented);
            $current = $this->credentials->token($user, $presented);
            $generation = $this->credentials->tokenBinding($current)['generation'];
            $state = $this->adoptions->state($current);
            if ($state->prepare_expires_at !== null && ($state->prepare_expires_at->lte(now())
                || $state->predecessor_generation !== $generation)) {
                $this->adoptions->withdraw($state);
            }

            return [$context, $state->candidate_id === null ? $state->revision : null];
        });
    }

    /** @return array{token: string, prepare_expires_at: string} */
    public function prepare(User $user, PersonalAccessToken $presented, string $revision, string $target): array
    {
        $result = $this->memberships->forAccount($user->id, function () use ($user, $presented, $revision, $target): ?array {
            $current = $this->credentials->token($user, $presented);
            $generation = $this->credentials->tokenBinding($current)['generation'];
            $state = $this->adoptions->state($current);
            if ($state->revision !== $revision || $state->candidate_id !== null) {
                throw new NativeAdoptionConflict;
            }

            try {
                $targetGeneration = $this->targetGeneration($user, $target);
            } catch (MembershipUnavailable) {
                $this->adoptions->withdraw($state);

                return null;
            }
            $current = $this->credentials->token($user, $presented);
            if ($this->credentials->tokenBinding($current)['generation'] !== $generation) {
                throw new AuthenticationException;
            }
            $expiry = $this->credentials->tokenExpiry($current);
            $deadline = self::earlier(now()->toImmutable()->addMinutes(2), $expiry);
            $candidateId = $this->adoptions->reserveCredentialId();
            $secret = $user->generateTokenString();
            $state->forceFill([
                'candidate_id' => $candidateId,
                'candidate_verifier' => hash('sha256', $secret),
                'predecessor_generation' => $generation,
                'target_id' => $target,
                'target_generation' => $targetGeneration,
                'prepare_expires_at' => $deadline,
                'credential_expires_at' => $expiry,
            ])->saveOrFail();

            return [
                'token' => $candidateId.'|'.$secret,
                'prepare_expires_at' => $state->prepare_expires_at?->toIso8601ZuluString() ?? throw new \LogicException,
            ];
        });

        return $result ?? throw new MembershipUnavailable;
    }

    public function confirm(string $revision, #[SensitiveParameter] ?string $bearer): void
    {
        [$id, $verifier] = $this->proof($bearer);
        $user = $this->adoptions->owner($id, $verifier);
        $this->memberships->forAccount($user->id, function () use ($user, $id, $verifier, $revision): void {
            $state = $this->adoptions->byProofId($id);
            $current = $this->currentToken($user, $state);
            if ($state->credential_id === $id && hash_equals($current->token, $verifier)) {
                $binding = $this->credentials->tokenBinding($current);
                if ($state->confirmed_revision !== $revision || $state->confirmed_generation !== $binding['generation']
                    || $binding['membership_id'] === null) {
                    throw new AuthenticationException;
                }
                $this->confirmableTargetGeneration($user, $binding['membership_id']);
                if ($this->credentials->tokenBinding($this->credentials->token($user, $current)) !== $binding) {
                    throw new AuthenticationException;
                }

                return;
            }

            $target = $state->target_id;
            if (! $this->matchesCandidate($state, $id, $revision, $verifier) || $target === null
                || $state->prepare_expires_at?->isFuture() !== true) {
                throw new AuthenticationException;
            }
            $targetGeneration = $this->confirmableTargetGeneration($user, $target);
            $current = $this->credentials->token($user, $current);
            if ($targetGeneration !== $state->target_generation
                || $this->credentials->tokenBinding($current)['generation'] !== $state->predecessor_generation
                || $state->prepare_expires_at->lte(now())) {
                throw new AuthenticationException;
            }

            $successor = $current->replicate(['last_used_at', 'membership_id', 'membership_generation']);
            $successor->forceFill([
                'id' => $id,
                'token' => $verifier,
                'created_at' => $current->created_at,
                'expires_at' => self::earlier($this->credentials->tokenExpiry($current), $state->credential_expires_at),
            ]);
            $this->credentials->bindToken($successor, $target);
            $generation = $this->credentials->tokenBinding($successor)['generation'];
            $this->adoptions->confirm($state, $successor, $generation);
            $current->deleteOrFail();
            $this->membershipCredentials->auditSwitch($user, $target);
        });
    }

    public function cancel(string $revision, #[SensitiveParameter] ?string $bearer): void
    {
        [$id, $verifier] = $this->proof($bearer);
        $user = $this->adoptions->owner($id, $verifier);
        $this->memberships->forAccount($user->id, function () use ($user, $id, $verifier, $revision): void {
            $state = $this->adoptions->byProofId($id);
            if ($this->matchesCandidate($state, $id, $revision, $verifier)) {
                $this->adoptions->withdraw($state);

                return;
            }
            $current = $this->currentToken($user, $state);
            if ($state->credential_id !== $id || ! hash_equals($current->token, $verifier)) {
                throw new AuthenticationException;
            }
            if ($state->confirmed_revision === $revision) {
                $current->deleteOrFail();
            } elseif ($state->revision === $revision) {
                $this->adoptions->withdraw($state);
            } elseif ($state->withdrawn_revision !== $revision) {
                throw new AuthenticationException;
            }
        });
    }

    private function currentToken(User $user, NativeCredentialAdoption $state): PersonalAccessToken
    {
        $token = $user->tokens()->find($state->credential_id);
        if (! $token instanceof PersonalAccessToken) {
            throw new AuthenticationException;
        }

        return $this->credentials->token($user, $token);
    }

    private function targetGeneration(User $user, string $target): int
    {
        $this->contexts->select($user->id, $this->credentials->preference($user->id), $target);

        return TenantMembership::query()->where('user_id', $user->id)->findOrFail($target)->authority_generation;
    }

    private function confirmableTargetGeneration(User $user, string $target): int
    {
        try {
            return $this->targetGeneration($user, $target);
        } catch (MembershipUnavailable) {
            throw new AuthenticationException;
        }
    }

    private function matchesCandidate(NativeCredentialAdoption $state, int $id, string $revision, string $verifier): bool
    {
        return $state->candidate_id === $id && $state->revision === $revision && $state->candidate_verifier !== null
            && hash_equals($state->candidate_verifier, $verifier);
    }

    /** @return array{int, string} */
    private function proof(#[SensitiveParameter] ?string $bearer): array
    {
        [$id, $secret] = array_pad(explode('|', $bearer ?? '', 2), 2, null);
        $credentialId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($credentialId === false || (string) $credentialId !== $id || $secret === null || $secret === '') {
            throw new AuthenticationException;
        }

        return [$credentialId, hash('sha256', $secret)];
    }

    private static function earlier(?CarbonImmutable $first, ?CarbonImmutable $second): ?CarbonImmutable
    {
        return $first !== null && ($second === null || $first < $second) ? $first : $second;
    }
}
