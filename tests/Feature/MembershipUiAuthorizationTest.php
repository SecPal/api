<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\TenantMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

it('exposes no UI authorization without a selected credential membership', function (): void {
    $path = '/v1/auth/membership-context/ui-authorization';
    $this->getJson($path)->assertUnauthorized();

    $user = User::factory()->create();
    $credential = $this->postJson('/v1/auth/token', [
        'email' => $user->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');

    $this->withToken($credential)->getJson($path)->assertOk()
        ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
        ->assertExactJson(['authorization' => null]);
});

it('matches constrained Customer and Site collections and conceals unreadable resources', function (): void {
    $this->travelTo(now()->startOfSecond());
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $actor = User::factory()->create();
    $site = Site::factory()->forTenant($tenant->id)->create();
    $otherSite = Site::factory()->forTenant($tenant->id)->create();
    $foreignCustomer = Customer::factory()->forTenant($foreign->id)->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    $at = now()->toImmutable();
    $assignments = app(AccessAssignmentRepository::class);
    foreach ([
        ['customers.read', AccessScope::customer($site->customer_id), $at->addSeconds(8)],
        ['customers.update', AccessScope::customer($site->customer_id), null],
        ['sites.read', AccessScope::site($site->id), null],
        ['sites.update', AccessScope::site($site->id), null],
    ] as [$permission, $scope, $until]) {
        $assignments->issue($membership, null, AccessAssignmentInput::permission($permission, [$scope], $at->subDay(), $until), []);
    }
    $token = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($token);
    $path = '/v1/auth/membership-context/ui-authorization';
    $this->getJson($path)->assertOk()->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
        ->assertJsonPath('authorization.context.membership_id', $membership->id)
        ->assertJsonPath('authorization.context.expires_at', $at->addSeconds(8)->format('Y-m-d\TH:i:s\Z'))
        ->assertJsonPath('authorization.collections', [
            'customers' => 'scoped', 'sites' => 'scoped', 'employees' => 'none',
            'establishments' => 'none', 'activity_logs' => 'none',
        ])
        ->assertJsonPath('authorization.targetless_actions', [])
        ->assertJsonPath('authorization.administration.read', 'none')
        ->assertDontSee($site->customer_id)->assertDontSee($otherSite->id);
    $this->getJson('/v1/customers')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $site->customer_id);
    $this->getJson('/v1/sites')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $site->id);
    $this->getJson("$path/customer/{$site->customer_id}")->assertOk()
        ->assertJsonPath('authorization.actions', []);
    $this->getJson("$path/site/{$site->id}")->assertOk()
        ->assertJsonPath('authorization.actions', ['sites.update']);
    $this->getJson("$path/site/{$otherSite->id}")->assertOk()
        ->assertExactJson(['authorization' => null]);
    $this->getJson("$path/customer/{$foreignCustomer->id}")->assertOk()
        ->assertExactJson(['authorization' => null]);
    $this->getJson("/v1/memberships/{$membership->id}/access-assignments")->assertForbidden();

    $this->travelTo($at->addSeconds(8));
    $this->getJson($path)->assertOk()
        ->assertJsonPath('authorization.collections.customers', 'none')
        ->assertJsonPath('authorization.collections.sites', 'scoped');
    $this->getJson('/v1/customers')->assertForbidden();
});

it('follows credential switching and removes revoked actions while retaining unrelated authority', function (): void {
    $user = User::factory()->create();
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    $customer = Customer::factory()->forTenant($second->id)->create();
    $memberships = app(TenantMembershipService::class);
    $initial = $memberships->link($first->id, $user->id, null);
    $selected = $memberships->link($second->id, $user->id, null);
    $assignments = app(AccessAssignmentRepository::class);
    $from = now()->toImmutable()->subDay();
    $assignments->issue($initial, null, AccessAssignmentInput::permission(
        'reports.view', [AccessScope::tenant()], $from, null,
    ), []);
    $invitation = $assignments->issue($selected, null, AccessAssignmentInput::permission(
        'memberships.invite', [AccessScope::tenant()], $from, null,
    ), []);
    foreach (['customers.read', 'customers.create', 'customers.update'] as $permission) {
        $assignments->issue($selected, null, AccessAssignmentInput::permission(
            $permission, [AccessScope::tenant()], $from, null,
        ), []);
    }
    $administration = $assignments->issue($selected, null, AccessAssignmentInput::permission(
        'access_assignments.read', [AccessScope::customer($customer->id)], $from, null,
    ), []);

    $path = '/v1/auth/membership-context/ui-authorization';
    $token = $this->postJson('/v1/auth/token', [
        'email' => $user->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->assertJsonPath('membership_context.preference', 'ask')->json('token');
    $this->withToken($token)->getJson($path)->assertOk()->assertExactJson(['authorization' => null]);

    $switch = function (string $token, string $membership): string {
        $path = '/v1/auth/token/membership-context';
        Auth::forgetGuards();
        $revision = $this->withToken($token)->getJson('/v1/auth/membership-context')->assertOk()
            ->headers->get('SecPal-Adoption-Revision');
        Auth::forgetGuards();
        $candidate = $this->putJson($path, ['membership_id' => $membership, 'revision' => $revision])
            ->assertOk()->json('token');
        Auth::forgetGuards();
        $this->withToken($candidate)->postJson($path.'/adoptions/'.$revision.'/confirm')->assertNoContent();

        return $candidate;
    };
    $firstToken = $switch($token, $initial->id);
    Auth::forgetGuards();
    $this->withToken($firstToken)->getJson("$path?membership_id={$selected->id}")->assertOk()
        ->assertJsonPath('authorization.context.membership_id', $initial->id)
        ->assertJsonPath('authorization.collections.customers', 'none')
        ->assertJsonPath('authorization.targetless_actions', []);
    $secondToken = $switch($firstToken, $selected->id);

    Auth::forgetGuards();
    $this->withToken($firstToken)->getJson($path)->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($secondToken)->getJson($path)->assertOk()
        ->assertJsonPath('authorization.context.membership_id', $selected->id)
        ->assertJsonPath('authorization.collections.customers', 'tenant')
        ->assertJsonPath('authorization.targetless_actions', ['customers.create', 'memberships.invite'])
        ->assertJsonPath('authorization.administration.read', 'scoped')
        ->assertJsonPath('authorization.administration.assign_permission', 'none');
    $this->postJson('/v1/invitations', [
        'email' => 'invitee@secpal.dev',
        'grants' => [[
            'right' => ['kind' => 'permission', 'name' => 'customers.read'],
            'scopes' => [['kind' => 'tenant']],
            'valid_from' => now()->format('Y-m-d\TH:i:s\Z'),
            'valid_until' => null,
        ]],
    ])->assertForbidden();
    $this->getJson("$path/customer/{$customer->id}")->assertOk()
        ->assertJsonPath('authorization.actions', ['customers.transactional_edit']);
    $this->getJson("/v1/memberships/{$selected->id}/access-assignments")->assertOk();

    $memberships->change($second->id, $user->id, function () use ($assignments, $administration, $invitation): void {
        $assignments->revoke($administration, now()->toImmutable());
        $assignments->revoke($invitation, now()->toImmutable());
    });
    $this->getJson($path)->assertOk()
        ->assertJsonPath('authorization.collections.customers', 'tenant')
        ->assertJsonPath('authorization.targetless_actions', ['customers.create'])
        ->assertJsonPath('authorization.administration.read', 'none');
    $this->getJson("/v1/memberships/{$selected->id}/access-assignments")->assertForbidden();
});

it('clips the hint lifetime to the configured credential expiration', function (): void {
    config(['sanctum.expiration' => 1]);
    $this->travelTo(now()->startOfSecond());
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $at = now()->toImmutable();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        'customers.read', [AccessScope::tenant()], $at->subDay(), null,
    ), []);

    $token = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');
    $this->travelTo($at->addSeconds(50));
    $this->withToken($token)->getJson('/v1/auth/membership-context/ui-authorization')->assertOk()
        ->assertJsonPath('authorization.context.expires_at', $at->addMinute()->format('Y-m-d\TH:i:s\Z'));
    $this->travelTo($at->addMinute());
    Auth::forgetGuards();
    $this->getJson('/v1/auth/membership-context/ui-authorization')->assertUnauthorized();
});
