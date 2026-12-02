<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use App\Models\Tenant;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Persistent endpoint authority for server callers that already own the approval decision. */
final readonly class WorkEndpointRegistry
{
    private const KEYS = 'work_endpoint_keys';

    private const APPROVALS = 'work_endpoint_approvals';

    public function __construct(private WorkEndpointProofProfile $profile) {}

    public function register(AttestedWorkEndpointKey $key): string
    {
        if ($key->validUntil <= time() || $this->profile->publicKey($key->publicKey) === null) {
            throw new LogicException('Registration requires a current attested Work key.');
        }
        $digest = hash('sha256', $key->publicKey);

        return DB::transaction(function () use ($key, $digest): string {
            DB::table(self::KEYS)->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'key_digest' => $digest,
                'public_key' => $key->publicKey,
                'certificate_serials' => json_encode($key->certificateSerials, JSON_THROW_ON_ERROR),
                'attested_until' => Carbon::createFromTimestampUTC($key->validUntil),
            ]);
            $registered = DB::table(self::KEYS)->where('key_digest', $digest)->value('id');
            if (! is_string($registered)) {
                throw new LogicException('The attested key could not be registered.');
            }

            return $registered;
        });
    }

    public function approve(string $endpoint, Tenant $tenant, string $action, AccessScope $scope): bool
    {
        if (! Str::isUuid($endpoint) || ! AccessPermissionCatalog::applies($action, $scope->type)) {
            return false;
        }

        return DB::transaction(function () use ($endpoint, $tenant, $action, $scope): bool {
            $key = DB::table(self::KEYS)->where('id', $endpoint)->whereNull('revoked_at')
                ->whereRaw('attested_until > clock_timestamp()')->lockForUpdate()->first(['id']);
            if ($key === null) {
                return false;
            }
            DB::table(self::APPROVALS)->insertOrIgnore([
                'endpoint_id' => $endpoint,
                'tenant_id' => $tenant->id,
                'action' => $action,
                'scope_key' => $scope->key(),
                'approved_at' => DB::raw('clock_timestamp()'),
            ]);

            return true;
        });
    }

    public function revoke(string $endpoint): bool
    {
        return Str::isUuid($endpoint) && DB::table(self::KEYS)->where('id', $endpoint)->whereNull('revoked_at')
            ->update(['revoked_at' => DB::raw('clock_timestamp()')]) === 1;
    }

    public function approvedPublicKey(string $endpoint, int $tenant, string $action, AccessScope $scope, AndroidAttestationRevocations $status): ?string
    {
        if (DB::transactionLevel() === 0 || ! Str::isUuid($endpoint)) {
            return null;
        }
        // Hold endpoint authority through the protected operation and serialize it against revocation.
        $key = DB::table(self::KEYS)->where('id', $endpoint)->whereNull('revoked_at')
            ->whereRaw('attested_until > clock_timestamp()')->sharedLock()
            ->first(['public_key', 'certificate_serials']);
        if ($key === null || ! is_string($key->public_key) || ! is_string($key->certificate_serials)) {
            return null;
        }
        $serials = json_decode($key->certificate_serials, true);
        if (! is_array($serials) || ! array_is_list($serials) || count($serials) < 3 || count($serials) > 8) {
            return null;
        }
        foreach ($serials as $serial) {
            if (! is_string($serial) || in_array($serial, $status->deniedSerials, true)) {
                return null;
            }
        }
        $approved = DB::table(self::APPROVALS)->where([
            'endpoint_id' => $endpoint, 'tenant_id' => $tenant, 'action' => $action, 'scope_key' => $scope->key(),
        ])->exists();

        return $approved && $status->current() ? $key->public_key : null;
    }
}
