<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Models\User;
use App\Services\MembershipContext\MembershipPreference;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

final class CredentialMembershipRepository
{
    public function preference(string $userId): MembershipPreference
    {
        $value = DB::table('users')->where('id', $userId)->value('membership_preference');

        return is_string($value) ? MembershipPreference::from($value) : throw new AuthenticationException;
    }

    public function setPreference(string $userId, MembershipPreference $preference): void
    {
        DB::table('users')->where('id', $userId)->update(['membership_preference' => $preference->value]);
    }

    public function bindSession(string $sessionId, string $userId, ?string $membershipId, ?string $previousGeneration = null): void
    {
        $changed = DB::table('sessions')->where('id', $sessionId)->where('user_id', $userId)
            ->where('membership_generation', $previousGeneration)->update([
                'membership_id' => $membershipId,
                'membership_generation' => (string) Str::uuid7(),
                'membership_expires_at' => now()->addMinutes($this->sessionLifetime())->timestamp,
            ]);
        if ($changed !== 1) {
            throw new AuthenticationException;
        }
    }

    public function bindToken(PersonalAccessToken $token, ?string $membershipId): void
    {
        $token->forceFill([
            'membership_id' => $membershipId,
            'membership_generation' => (string) Str::uuid7(),
        ])->saveOrFail();
    }

    /** @return array{generation: string, membership_id: ?string} */
    public function session(string $sessionId, string $userId): array
    {
        $row = $this->activeSessions($userId)->where('id', $sessionId)->lockForUpdate()->first(['membership_generation', 'membership_id']);
        $binding = $this->binding($row?->membership_generation, $row?->membership_id);
        DB::table('sessions')->where('id', $sessionId)->update([
            'membership_expires_at' => now()->addMinutes($this->sessionLifetime())->timestamp,
        ]);

        return $binding;
    }

    /** @return array{generation: string, membership_id: ?string} */
    public function sessionGeneration(string $userId, string $generation): array
    {
        $row = $this->activeSessions($userId)->where('membership_generation', $generation)
            ->lockForUpdate()->first(['membership_generation', 'membership_id']);

        return $this->binding($row?->membership_generation, $row?->membership_id);
    }

    /** @return array{generation: string, membership_id: ?string} */
    public function tokenGeneration(User $user, string $generation): array
    {
        $token = $user->tokens()->where('membership_generation', $generation)->first();
        if (! $token instanceof PersonalAccessToken) {
            throw new AuthenticationException;
        }

        return $this->tokenBinding($this->token($user, $token));
    }

    public function token(User $user, PersonalAccessToken $presented): PersonalAccessToken
    {
        $token = $user->tokens()->lockForUpdate()->find($presented->getKey());
        if (! $token instanceof PersonalAccessToken || ! hash_equals($token->token, $presented->token)
            || $token->abilities === null || ! $token->can(User::API_ACCESS_ABILITY)
            || $this->tokenExpiry($token)?->lte(now()) === true) {
            throw new AuthenticationException;
        }

        return $token;
    }

    public function tokenExpiry(PersonalAccessToken $token): ?CarbonImmutable
    {
        $ttl = config('sanctum.expiration');
        if (($ttl !== null && (! is_numeric($ttl) || (int) $ttl < 0)) || $token->created_at === null) {
            throw new AuthenticationException;
        }
        $explicit = $token->expires_at?->toImmutable();
        if ($ttl === null || (int) $ttl === 0) {
            return $explicit;
        }

        $configured = $token->created_at->toImmutable()->addMinutes((int) $ttl);

        return $explicit !== null && $explicit < $configured ? $explicit : $configured;
    }

    /** @return array{generation: string, membership_id: ?string} */
    public function tokenBinding(PersonalAccessToken $token): array
    {
        return $this->binding($token->getAttribute('membership_generation'), $token->getAttribute('membership_id'));
    }

    /** @return array{generation: string, membership_id: ?string} */
    private function binding(mixed $generation, mixed $membershipId): array
    {
        if (! is_string($generation) || ($membershipId !== null && ! is_string($membershipId))) {
            throw new AuthenticationException;
        }

        return ['generation' => $generation, 'membership_id' => $membershipId];
    }

    private function activeSessions(string $userId): \Illuminate\Database\Query\Builder
    {
        return DB::table('sessions')->where('user_id', $userId)
            ->where('last_activity', '>=', now()->subMinutes($this->sessionLifetime())->timestamp)
            ->where('membership_expires_at', '>', now()->timestamp);
    }

    private function sessionLifetime(): int
    {
        $lifetime = config('session.lifetime');
        if (! is_numeric($lifetime) || (int) $lifetime < 1) {
            throw new AuthenticationException;
        }

        return (int) $lifetime;
    }
}
