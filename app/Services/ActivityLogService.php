<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Models\Activity;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use SensitiveParameter;

final class ActivityLogService
{
    public function logPasswordReset(User $user): void
    {
        $this->logUserMfaEvent($user, 'password_reset', 'User reset password and revoked active sessions');
    }

    /** @param array<string, mixed> $properties */
    public function logUserMfaEvent(User $user, string $event, string $description, array $properties = []): void
    {
        $fields = [
            'event' => $event,
            'user_id' => $user->id,
            ...array_intersect_key($properties, ['method' => true, 'verification_method' => true, 'recovery_codes_remaining' => true]),
        ];
        DB::afterCommit(static fn () => Log::info($description, $fields));
    }

    /** @param array<string, mixed> $properties */
    public function logPrivilegedMfaReset(
        TenantMembership $membership,
        User $actor,
        User $target,
        #[SensitiveParameter] string $reason,
        array $properties,
    ): void {
        Activity::acquireHashChainLock($membership->tenant_id, wait: false);
        $activity = activity('authentication')->causedBy($actor)->performedOn($target)
            ->event('mfa_reset_by_privileged_user')
            ->withProperties([
                'event' => 'mfa_reset_by_privileged_user',
                'reason' => $reason,
                ...$properties,
            ])->tap(static function (Activity $activity) use ($membership): void {
                $activity->tenant_id = $membership->tenant_id;
                $activity->causer_employee_id = $membership->employee_id;
            })->log('Privileged user reset multi-factor authentication');

        if ($activity === null) {
            throw new LogicException('The privileged MFA reset audit could not be persisted.');
        }
    }
}
