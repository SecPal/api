<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Enums\TenantMembershipState;
use App\Models\AccessAssignment;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\EmploymentService;
use App\Services\EstablishmentService;
use App\Services\TenantMembershipService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('requires independent recipient discovery authority', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $actor = accessRecipientMembership($tenant, $user);
    foreach ([AccessPermissionCatalog::READ, AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE] as $permission) {
        grantRecipientTestRight($actor, $permission, AccessScope::tenant());
    }

    $this->getJson('/v1/access-administration/recipients')->assertUnauthorized();
    $token = $this->postJson('/v1/auth/token', [
        'email' => $user->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');

    $this->withToken($token)->getJson('/v1/access-administration/recipients')->assertForbidden()
        ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');
});

it('projects only authorized active and planned recipients, including first-grant and external recipients', function (): void {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->create();
    $actor = accessRecipientMembership($tenant, $admin);
    foreach ([AccessPermissionCatalog::DISCOVER_RECIPIENTS, AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'reports.view'] as $permission) {
        grantRecipientTestRight($actor, $permission, AccessScope::tenant());
    }
    $first = employmentAccessRecipient($tenant, 'First Grant', planned: false);
    $planned = employmentAccessRecipient($tenant, 'Future Grant', planned: true);
    $external = externalAccessRecipient($tenant, 'External Auditor');
    $emailName = externalAccessRecipient($tenant, 'private-address@example.test');
    $ended = accessRecipientMembership($tenant, User::factory()->create(['name' => 'Ended Member']));
    $foreign = externalAccessRecipient(Tenant::factory()->create(), 'Foreign Private Label');
    $unaffiliated = User::factory()->create(['name' => 'Unaffiliated Identity']);
    $path = '/v1/access-administration/recipients';
    $token = $this->postJson('/v1/auth/token', ['email' => $admin->emailForDisplay(), 'password' => 'password'])
        ->assertCreated()->json('token');
    $this->withToken($token);

    expect($first->state)->toBe(TenantMembershipState::Active)
        ->and($planned->state)->toBe(TenantMembershipState::Planned)
        ->and($external->employee_id)->toBeNull()
        ->and(AccessAssignment::query()->whereIn('membership_id', [$first->id, $planned->id])->count())->toBe(0);
    $this->getJson("$path?search=FIRST")->assertOk()
        ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
        ->assertExactJson([
            'active_membership_id' => $actor->id,
            'data' => [['membership_id' => $first->id, 'display_name' => 'First Grant', 'status' => 'active']],
            'next_cursor' => null,
        ]);
    $this->getJson("$path?search={$planned->id}")->assertOk()->assertJsonPath('data.0.status', 'planned');
    $this->getJson("$path?search={$external->id}")->assertOk()->assertJsonPath('data.0.display_name', 'External Auditor');
    $this->getJson("$path?search={$emailName->id}")->assertOk()->assertJsonPath('data.0.display_name', null)
        ->assertDontSee('private-address@example.test');
    foreach ([$ended->id, $foreign->id, $unaffiliated->id, (string) Str::uuid7(), 'private-address', 'Foreign Private'] as $hidden) {
        $this->getJson($path.'?'.http_build_query(['search' => $hidden]))->assertOk()
            ->assertExactJson(['active_membership_id' => $actor->id, 'data' => [], 'next_cursor' => null]);
    }
    $this->postJson("/v1/memberships/{$first->id}/access-assignments", grantRecipientHttpPayload())->assertCreated()
        ->assertJsonPath('grant.right.name', 'reports.view');
    $this->postJson("/v1/memberships/{$external->id}/access-assignments", grantRecipientHttpPayload())->assertCreated();
    $this->postJson("/v1/memberships/{$ended->id}/access-assignments", grantRecipientHttpPayload())->assertNotFound()
        ->assertExactJson(['message' => 'Resource not found', 'code' => 'NOT_FOUND']);
    $this->postJson("/v1/memberships/{$foreign->id}/access-assignments", grantRecipientHttpPayload())->assertNotFound()
        ->assertExactJson(['message' => 'Resource not found', 'code' => 'NOT_FOUND']);
});

it('uses only explicit recipient targets for restricted discovery and independently authorizes grants and reads', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $actor = accessRecipientMembership($tenant, $user);
    $allowed = employmentAccessRecipient($tenant, 'Same Label', planned: true);
    $hidden = externalAccessRecipient($tenant, 'Same Label');
    $foreign = externalAccessRecipient(Tenant::factory()->create(), 'Same Label');
    $permission = AccessPermissionCatalog::DISCOVER_RECIPIENTS;
    grantRecipientTestRight($actor, 'reports.view', AccessScope::tenant());
    grantRecipientTestRight($actor, $permission, AccessScope::make(AccessScopeType::RecipientMembership, $allowed->id));
    expect(fn () => DB::transaction(fn () => grantRecipientTestRight(
        $actor, $permission, AccessScope::make(AccessScopeType::RecipientMembership, $foreign->id),
    )))->toThrow(QueryException::class, 'access_targets_recipient_membership_foreign');
    $token = $this->postJson('/v1/auth/token', ['email' => $user->emailForDisplay(), 'password' => 'password'])
        ->assertCreated()->json('token');
    $this->withToken($token);

    $path = '/v1/access-administration/recipients';
    $this->getJson("$path?search=Same%20Label")->assertOk()->assertExactJson([
        'active_membership_id' => $actor->id,
        'data' => [['membership_id' => $allowed->id, 'display_name' => 'Same Label', 'status' => 'planned']],
        'next_cursor' => null,
    ]);
    $this->getJson("$path?search={$hidden->id}")->assertOk()->assertJsonPath('data', []);
    $this->getJson("/v1/memberships/{$allowed->id}/access-assignments")->assertForbidden();
    $this->postJson("/v1/memberships/{$allowed->id}/access-assignments", grantRecipientHttpPayload())->assertForbidden();
});

it('requires additional suspended visibility and never lifts suspension by granting access', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $actor = accessRecipientMembership($tenant, $user);
    $recipient = externalAccessRecipient($tenant, 'Suspended');
    app(TenantMembershipService::class)->setSuspended($tenant->id, $recipient->user_id ?? throw new LogicException, true);
    foreach ([AccessPermissionCatalog::DISCOVER_RECIPIENTS, AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'reports.view'] as $permission) {
        grantRecipientTestRight($actor, $permission, AccessScope::tenant());
    }
    $token = $this->postJson('/v1/auth/token', ['email' => $user->emailForDisplay(), 'password' => 'password'])
        ->assertCreated()->json('token');
    $this->withToken($token);

    $path = "/v1/access-administration/recipients?search={$recipient->id}";
    $this->getJson($path)->assertOk()->assertJsonPath('data', []);
    grantRecipientTestRight($actor, AccessPermissionCatalog::READ, AccessScope::make(AccessScopeType::RecipientMembership, $recipient->id));
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.status', 'suspended');
    $this->postJson("/v1/memberships/{$recipient->id}/access-assignments", grantRecipientHttpPayload())->assertCreated();
    expect($recipient->refresh()->state)->toBe(TenantMembershipState::Suspended);
});

it('bounds pagination to eligible authorized recipients and returns no totals', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $actor = accessRecipientMembership($tenant, $user);
    grantRecipientTestRight($actor, AccessPermissionCatalog::DISCOVER_RECIPIENTS, AccessScope::tenant());
    foreach (range(1, 26) as $number) {
        externalAccessRecipient($tenant, "Paged Recipient $number");
    }
    externalAccessRecipient(Tenant::factory()->create(), 'Paged Recipient Foreign');
    $token = $this->postJson('/v1/auth/token', ['email' => $user->emailForDisplay(), 'password' => 'password'])
        ->assertCreated()->json('token');
    $this->withToken($token);

    $path = '/v1/access-administration/recipients?search=Paged%20Recipient';
    $first = $this->getJson($path)->assertOk()->assertJsonCount(25, 'data')->assertJsonMissingPath('total');
    $cursor = $first->json('data.24.membership_id');
    expect($first->json('next_cursor'))->toBe($cursor);
    $this->getJson("$path&after=$cursor")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('next_cursor', null)->assertDontSee('Foreign');
    $this->getJson("$path&after=no-cursor")->assertUnprocessable();
});

it('exposes a revoke action only for a visible assignment covered by separate authority', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $actor = accessRecipientMembership($tenant, $user);
    $recipient = externalAccessRecipient($tenant, 'Visible Member');
    $allowed = AccessScope::customer(Customer::factory()->forTenant($tenant->id)->create()->id);
    $other = AccessScope::customer(Customer::factory()->forTenant($tenant->id)->create()->id);
    grantRecipientTestRight($recipient, 'customers.read', $allowed);
    grantRecipientTestRight($recipient, 'customers.read', $other);
    grantRecipientTestRight($actor, AccessPermissionCatalog::READ, AccessScope::tenant());
    grantRecipientTestRight($actor, AccessPermissionCatalog::REVOKE, $allowed);
    $token = $this->postJson('/v1/auth/token', ['email' => $user->emailForDisplay(), 'password' => 'password'])
        ->assertCreated()->json('token');
    $this->withToken($token);

    $path = "/v1/memberships/{$recipient->id}/access-assignments";
    $data = $this->getJson($path)->assertOk()->json('data');
    $byTarget = collect($data)->filter(fn (array $assignment): bool => $assignment['grant']['right']['name'] === 'customers.read')
        ->keyBy('grant.scopes.0.target_id');
    expect($byTarget->get($allowed->id)['revocable'] ?? null)->toBeTrue()
        ->and($byTarget->get($other->id)['revocable'] ?? null)->toBeFalse();
    $this->deleteJson($path.'/'.$byTarget->get($other->id)['id'])->assertForbidden();
    $this->deleteJson($path.'/'.$byTarget->get($allowed->id)['id'])->assertNoContent();
});

it('rejects a stale selection after the recipient ends', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $actor = accessRecipientMembership($tenant, $user);
    $recipient = externalAccessRecipient($tenant, 'To Be Revoked');
    foreach ([AccessPermissionCatalog::DISCOVER_RECIPIENTS, AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, AccessPermissionCatalog::REVOKE, 'reports.view'] as $permission) {
        grantRecipientTestRight($actor, $permission, AccessScope::tenant());
    }
    $token = $this->postJson('/v1/auth/token', ['email' => $user->emailForDisplay(), 'password' => 'password'])
        ->assertCreated()->json('token');
    $this->withToken($token);
    $path = "/v1/access-administration/recipients?search={$recipient->id}";
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.membership_id', $recipient->id);
    $grantPath = "/v1/memberships/{$recipient->id}/access-assignments";
    $basis = AccessAssignment::query()->where('membership_id', $recipient->id)->sole();

    expect(AccessAssignment::query()->where('membership_id', $recipient->id)->count())->toBe(1);
    $this->deleteJson("$grantPath/{$basis->id}")->assertNoContent();
    $this->getJson($path)->assertOk()->assertJsonPath('data', []);
    $this->postJson($grantPath, grantRecipientHttpPayload())->assertNotFound();
});

function accessRecipientMembership(Tenant $tenant, User $user): TenantMembership
{
    return app(TenantMembershipService::class)->link($tenant->id, $user->id, null);
}

function grantRecipientTestRight(TenantMembership $membership, string $permission, AccessScope $scope, bool $planned = false): void
{
    $now = now()->toImmutable();
    app(TenantMembershipService::class)->change($membership->tenant_id, $membership->user_id ?? throw new LogicException,
        fn (TenantMembership $current) => app(AccessAssignmentRepository::class)->issue(
            $current, null, AccessAssignmentInput::permission($permission, [$scope], $planned ? $now->addDay() : $now->subMinute(), null), [],
        ),
    );
}

function externalAccessRecipient(Tenant $tenant, string $name): TenantMembership
{
    $member = accessRecipientMembership($tenant, User::factory()->create(['name' => $name]));
    grantRecipientTestRight($member, 'reports.view', AccessScope::tenant());

    return $member->refresh();
}

function employmentAccessRecipient(Tenant $tenant, string $name, bool $planned): TenantMembership
{
    $user = User::factory()->create(['name' => $name]);
    $employee = Employee::factory()->for($tenant)->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $user->id, $employee->id);
    $establishment = app(EstablishmentService::class)->create($tenant->id, 'Qualification', Str::random(8), [
        'street' => 'Example Street', 'house_number' => '7', 'city' => 'Berlin', 'postal_code' => '10115', 'country' => 'DE',
    ]);
    $start = $planned ? now()->toImmutable()->addDay()->startOfDay() : $establishment->effective_at;
    DB::transaction(static function () use ($tenant, $employee, $establishment, $start): void {
        $document = EmployeeDocument::factory()->contract()->for($employee)->create();
        app(EmploymentService::class)->start($tenant->id, $employee->id, $start, null, $document->id, [
            'contract_type' => 'full_time', 'position' => 'Qualification', 'weekly_hours' => 38,
        ]);
        app(EmployeeEstablishmentAssignmentService::class)->schedule($tenant->id, $employee->id, $establishment->establishment_id, $start, null);
    });

    return $membership->refresh();
}

/** @return array<string, mixed> */
function grantRecipientHttpPayload(): array
{
    return [
        'right' => ['kind' => 'permission', 'name' => 'reports.view'],
        'scopes' => [['kind' => 'tenant']],
        'valid_from' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'valid_until' => now()->utc()->addWeek()->format('Y-m-d\TH:i:s\Z'),
    ];
}
