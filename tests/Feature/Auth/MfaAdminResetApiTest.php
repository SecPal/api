<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Models\Activity;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\TenantMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laragear\TwoFactor\Models\TwoFactorAuthentication;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();
});

afterEach(function (): void {
    TwoFactorAuthentication::generateRecoveryCodesUsing();
    Cache::flush();
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

/** @return array{tenant: Tenant, otherTenant: Tenant, admin: User, targetUser: User, crossTenantUser: User} */
function createMfaAdminResetContext(): array
{
    $tenant = Tenant::factory()->create();
    $otherTenant = Tenant::factory()->create();
    $admin = User::factory()->create();
    $targetUser = User::factory()->create();
    $crossTenantUser = User::factory()->create();

    grantMfaTestPermission($admin, $tenant, 'users.reset_mfa');
    grantMfaTestPermission($targetUser, $tenant, 'establishments.read');
    grantMfaTestPermission($crossTenantUser, $otherTenant, 'establishments.read');

    return compact('tenant', 'otherTenant', 'admin', 'targetUser', 'crossTenantUser');
}

function grantMfaTestPermission(User $user, Tenant $tenant, string $permission): void
{
    $membership = app(TenantMembershipService::class)->link($tenant->id, $user->id, null);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        $permission, [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);
}

function enableUserMfa(User $user): void
{
    $user->createTwoFactorAuth();
    expect($user->confirmTwoFactorAuth($user->makeTwoFactorCode()))->toBeTrue();
}

test('privileged user can reset MFA for a same-tenant user and the action is audited', function () {
    ['admin' => $admin, 'targetUser' => $targetUser] = createMfaAdminResetContext();

    enableUserMfa($targetUser);

    $this->withToken($this->postJson('/v1/auth/token', [
        'email' => $admin->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token'));

    $response = $this->deleteJson("/v1/users/{$targetUser->id}/mfa", [
        'reason' => 'Lost authenticator device',
    ]);

    $response->assertOk()
        ->assertJson([
            'message' => 'Two-factor authentication has been reset for the user.',
            'data' => [
                'enabled' => false,
                'method' => null,
                'recovery_codes_remaining' => 0,
            ],
        ]);

    $targetUser->refresh();

    expect($targetUser->hasTwoFactorEnabled())->toBeFalse()
        ->and($targetUser->hasPendingTwoFactorEnrollment())->toBeFalse();

    $activity = Activity::query()
        ->where('description', 'Privileged user reset multi-factor authentication')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity?->causer_id)->toBe($admin->id)
        ->and($activity?->subject_id)->toBe($targetUser->id)
        ->and($activity?->properties['event'])->toBe('mfa_reset_by_privileged_user')
        ->and($activity?->properties['reason'])->toBe('Lost authenticator device')
        ->and($activity?->properties['previous_status']['enabled'])->toBeTrue();
});

test('privileged MFA reset requires the dedicated permission', function () {
    ['tenant' => $tenant, 'targetUser' => $targetUser] = createMfaAdminResetContext();

    $unprivilegedUser = User::factory()->create();
    grantMfaTestPermission($unprivilegedUser, $tenant, 'establishments.read');
    enableUserMfa($targetUser);

    $this->withToken($this->postJson('/v1/auth/token', [
        'email' => $unprivilegedUser->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token'))
        ->deleteJson("/v1/users/{$targetUser->id}/mfa", [
            'reason' => 'Support request',
        ])
        ->assertForbidden();
});

test('privileged MFA reset is blocked for cross-tenant targets', function () {
    ['admin' => $admin, 'crossTenantUser' => $crossTenantUser] = createMfaAdminResetContext();

    $this->withToken($this->postJson('/v1/auth/token', [
        'email' => $admin->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token'))
        ->deleteJson("/v1/users/{$crossTenantUser->id}/mfa", [
            'reason' => 'Support request',
        ])
        ->assertNotFound();
});

test('a privileged user cannot use the MFA reset path on their own account', function () {
    ['admin' => $admin] = createMfaAdminResetContext();

    $this->withToken($this->postJson('/v1/auth/token', [
        'email' => $admin->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token'))
        ->deleteJson("/v1/users/{$admin->id}/mfa", [
            'reason' => 'Trying to bypass self-service flow',
        ])
        ->assertForbidden();
});

test('tenant support cannot reset an identity independently authorized in another tenant', function () {
    ['admin' => $admin, 'targetUser' => $targetUser, 'otherTenant' => $otherTenant] = createMfaAdminResetContext();
    grantMfaTestPermission($targetUser, $otherTenant, 'establishments.read');
    enableUserMfa($targetUser);

    $this->withToken($this->postJson('/v1/auth/token', [
        'email' => $admin->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token'))
        ->deleteJson("/v1/users/{$targetUser->id}/mfa", ['reason' => 'Support request'])
        ->assertNotFound();

    expect($targetUser->fresh()->hasTwoFactorEnabled())->toBeTrue();
});
