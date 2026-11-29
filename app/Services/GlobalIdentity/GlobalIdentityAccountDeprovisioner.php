<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\GlobalIdentity;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Removes account credentials as part of the authoritative account teardown. */
final readonly class GlobalIdentityAccountDeprovisioner
{
    public function __construct(private IdentityLifecycle $identity) {}

    public function revokeCredentials(User $user): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Identity teardown requires the membership transaction.');
        }

        $userId = $user->id;
        $this->identity->revokeForDeletedAccount($userId);
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $userId)->delete();
        $user->twoFactorAuth()->delete();
        $user->passkeyCredentials()->delete();
        DB::table('push_device_registrations')->where('user_id', $userId)->delete();
    }
}
