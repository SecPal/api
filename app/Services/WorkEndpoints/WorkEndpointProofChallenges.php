<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class WorkEndpointProofChallenges
{
    private const TABLE = 'work_endpoint_proof_challenges';

    public function __construct(private WorkEndpointProofProfile $profile) {}

    public function issue(WorkEndpointProofBinding $binding): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('A Work proof must be issued in its own committed operation.');
        }

        $nonce = sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        DB::table(self::TABLE)->insert([
            'nonce_hash' => hash('sha256', $nonce),
            'binding_hash' => $binding->digest(),
            'expires_at' => DB::raw("clock_timestamp() + interval '120 seconds'"),
        ]);

        return $nonce;
    }

    public function consume(
        WorkEndpointProofBinding $binding,
        string $nonce,
        string $signature,
        string $attestedPublicKey,
    ): bool {
        // A later failure in the protected operation must not refund its proof.
        if (DB::transactionLevel() !== 0
            || ! hash_equals($binding->endpointKeyDigest, hash('sha256', $attestedPublicKey))
            || ! $this->profile->verifies($nonce, $signature, $attestedPublicKey)) {
            return false;
        }

        return DB::table(self::TABLE)
            ->where('nonce_hash', hash('sha256', $nonce))
            ->where('binding_hash', $binding->digest())
            ->whereRaw('expires_at > clock_timestamp()')
            ->whereNull('consumed_at')
            ->update(['consumed_at' => DB::raw('clock_timestamp()')]) === 1;
    }

    public function pruneExpired(): int
    {
        return DB::table(self::TABLE)
            ->whereRaw('expires_at <= statement_timestamp()')
            ->delete();
    }
}
