<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class WorkEndpointProofChallenges
{
    private const TABLE = 'work_endpoint_proof_challenges';

    private const CLAIM_CONNECTION = 'work-endpoint-proof-claim';

    public function __construct(private WorkEndpointProofProfile $profile) {}

    public function issue(WorkEndpointProofBinding $binding): string
    {
        return $this->issueFor($binding->digest());
    }

    public function issueEnrollment(string $buildDigest): string
    {
        return $this->issueFor($this->enrollmentBinding($buildDigest));
    }

    public function canEnroll(string $nonce, string $buildDigest): bool
    {
        return DB::transactionLevel() === 0 && $this->profile->decode($nonce, 32, 32) !== null
            && $this->available(DB::connection(), $this->enrollmentBinding($buildDigest), $nonce)->exists();
    }

    public function consumeEnrollment(string $nonce, string $buildDigest): bool
    {
        return DB::transactionLevel() === 0 && $this->profile->decode($nonce, 32, 32) !== null
            && $this->claim(DB::connection(), $this->enrollmentBinding($buildDigest), $nonce);
    }

    private function enrollmentBinding(string $buildDigest): string
    {
        return hash('sha256', "SecPal work endpoint enrollment v1\0".$buildDigest);
    }

    private function issueFor(string $bindingHash): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('A Work proof must be issued in its own committed operation.');
        }

        $nonce = sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        DB::table(self::TABLE)->insert([
            'nonce_hash' => hash('sha256', $nonce),
            'binding_hash' => $bindingHash,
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
        if (! hash_equals($binding->endpointKeyDigest, hash('sha256', $attestedPublicKey))
            || ! $this->profile->verifies($nonce, $signature, $attestedPublicKey)) {
            return false;
        }

        $primary = DB::connection();
        if ($primary->transactionLevel() === 0) {
            return $this->claim($primary, $binding->digest(), $nonce);
        }

        // The account and endpoint fences stay held while proof consumption commits separately.
        $configuration = $primary->getConfig();
        if (! is_array($configuration)) {
            return false;
        }
        try {
            $claim = DB::connectUsing(self::CLAIM_CONNECTION, $configuration);

            return $this->claim($claim, $binding->digest(), $nonce);
        } finally {
            DB::purge(self::CLAIM_CONNECTION);
        }
    }

    private function claim(ConnectionInterface $connection, string $bindingHash, string $nonce): bool
    {
        return $this->available($connection, $bindingHash, $nonce)
            ->update(['consumed_at' => DB::raw('clock_timestamp()')]) === 1;
    }

    private function available(ConnectionInterface $connection, string $bindingHash, string $nonce): \Illuminate\Database\Query\Builder
    {
        return $connection->table(self::TABLE)
            ->where('nonce_hash', hash('sha256', $nonce))
            ->where('binding_hash', $bindingHash)
            ->whereRaw('expires_at > clock_timestamp()')
            ->whereNull('consumed_at');
    }

    public function pruneExpired(): int
    {
        return DB::table(self::TABLE)
            ->whereRaw('expires_at <= statement_timestamp()')
            ->delete();
    }
}
