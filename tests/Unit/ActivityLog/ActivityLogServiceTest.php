<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Activity;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

test('global password reset records a security event without a Tenant activity', function (): void {
    $user = User::factory()->create();
    Log::spy();

    DB::transaction(fn () => app(ActivityLogService::class)->logPasswordReset($user));

    Log::shouldHaveReceived('info')->with('User reset password and revoked active sessions', [
        'event' => 'password_reset', 'user_id' => $user->id,
    ])->once();
    expect(Activity::query()->where('log_name', 'authentication')->exists())->toBeFalse();
});

test('global self-service MFA records only permitted audit fields', function (): void {
    $user = User::factory()->create();
    Log::spy();

    DB::transaction(fn () => app(ActivityLogService::class)->logUserMfaEvent(
        $user, 'mfa_enabled', 'Enabled multi-factor authentication',
        ['method' => 'totp', 'recovery_codes_remaining' => 10, 'code' => 'synthetic-credential'],
    ));

    Log::shouldHaveReceived('info')->with('Enabled multi-factor authentication', [
        'event' => 'mfa_enabled', 'user_id' => $user->id, 'method' => 'totp', 'recovery_codes_remaining' => 10,
    ])->once();
    expect(Activity::query()->where('log_name', 'authentication')->exists())->toBeFalse();
});

test('privileged MFA reset retains its checked Tenant and actor attribution', function (): void {
    $actor = User::factory()->create();
    $target = User::factory()->create();
    $tenant = Tenant::factory()->create();
    $membership = createTenantTestMembership($tenant, $actor, ['users.reset_mfa']);

    DB::transaction(fn () => app(ActivityLogService::class)->logPrivilegedMfaReset(
        $membership, $actor, $target, 'Lost authenticator device', ['had_pending_enrollment' => false],
    ));

    $activity = Activity::query()->where('event', 'mfa_reset_by_privileged_user')->sole();
    expect($activity->log_name)->toBe('authentication')
        ->and($activity->tenant_id)->toBe($tenant->id)
        ->and($activity->causer_id)->toBe($actor->id)
        ->and($activity->subject_id)->toBe($target->id)
        ->and($activity->properties['reason'])->toBe('Lost authenticator device')
        ->and($activity->properties['had_pending_enrollment'])->toBeFalse();
});
