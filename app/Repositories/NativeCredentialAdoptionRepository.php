<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Models\NativeCredentialAdoption;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

final class NativeCredentialAdoptionRepository
{
    public function state(PersonalAccessToken $token): NativeCredentialAdoption
    {
        $state = NativeCredentialAdoption::query()->lockForUpdate()->find($token->id);
        if ($state === null) {
            $state = new NativeCredentialAdoption;
            $state->credential_id = $token->id;
            $state->revision = (string) Str::uuid();
            $state->saveOrFail();
        }

        return $state;
    }

    public function owner(int $credentialId, string $verifier): User
    {
        $user = new User;
        $ownerId = DB::table('native_credential_adoptions as adoption')
            ->join('personal_access_tokens as credential', 'credential.id', '=', 'adoption.credential_id')
            ->where('credential.tokenable_type', $user->getMorphClass())
            ->where(static function (Builder $proof) use ($credentialId, $verifier): void {
                $proof->where(static fn (Builder $candidate): Builder => $candidate
                    ->where('adoption.candidate_id', $credentialId)->where('adoption.candidate_verifier', $verifier))
                    ->orWhere(static fn (Builder $current): Builder => $current
                        ->where('credential.id', $credentialId)->where('credential.token', $verifier));
            })->value('credential.tokenable_id');

        return is_string($ownerId) ? User::query()->find($ownerId) ?? throw new AuthenticationException
            : throw new AuthenticationException;
    }

    public function byProofId(int $credentialId): NativeCredentialAdoption
    {
        return NativeCredentialAdoption::query()->where('credential_id', $credentialId)
            ->orWhere('candidate_id', $credentialId)->lockForUpdate()->first() ?? throw new AuthenticationException;
    }

    public function reserveCredentialId(): int
    {
        $id = DB::scalar("SELECT nextval(pg_get_serial_sequence('personal_access_tokens', 'id'))");

        return is_int($id) && $id > 0 ? $id : throw new \LogicException('Unable to reserve a native credential ID.');
    }

    public function withdraw(NativeCredentialAdoption $state): void
    {
        $state->forceFill([
            ...self::emptyPreparation(),
            'withdrawn_revision' => $state->revision,
            'revision' => (string) Str::uuid(),
        ])->saveOrFail();
    }

    public function confirm(NativeCredentialAdoption $state, PersonalAccessToken $successor, string $generation): void
    {
        $state->forceFill([
            ...self::emptyPreparation(),
            'credential_id' => $successor->id,
            'confirmed_revision' => $state->revision,
            'confirmed_generation' => $generation,
            'withdrawn_revision' => null,
            'revision' => (string) Str::uuid(),
        ])->saveOrFail();
    }

    public function expirePreparations(): void
    {
        NativeCredentialAdoption::query()->where('prepare_expires_at', '<=', now())->update([
            ...self::emptyPreparation(),
            'withdrawn_revision' => DB::raw('revision'),
            'revision' => DB::raw('gen_random_uuid()'),
        ]);
    }

    /** @return array<string, null> */
    private static function emptyPreparation(): array
    {
        return array_fill_keys([
            'candidate_id', 'candidate_verifier', 'predecessor_generation', 'target_id', 'target_generation',
            'prepare_expires_at', 'credential_expires_at',
        ], null);
    }
}
