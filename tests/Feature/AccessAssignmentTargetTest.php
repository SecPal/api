<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Contracts\TenantMembershipGrantBasis;
use App\Models\Activity;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\TenantMembership;
use App\Models\User;
use App\Policies\ActivityPolicy;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessAssignmentSchema;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessGrantBasis;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScope;
use App\Services\CustomerSiteSchema;
use App\Services\EmploymentSchema;
use App\Services\EmploymentService;
use App\Services\EstablishmentSchema;
use App\Services\EstablishmentService;
use App\Services\TenantMembershipSchema;
use App\Services\TenantMembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

uses()->group('serial');

beforeEach(function (): void {
    $this->schema = 'access_assignment_'.bin2hex(random_bytes(8));
    $this->originalSearchPath = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$this->schema);
    config(['database.connections.pgsql.search_path' => $this->schema]);
    DB::purge();
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(DB::scalar('SELECT current_schema()'))->toBe($this->schema)
        ->and(Schema::hasTable('access_assignments'))->toBeFalse();

    $this->kekPath = storage_path(TEST_KEK_BASE_PATH.'/'.$this->schema.'.key');
    TenantKey::setKekPath($this->kekPath);
    TenantKey::generateKek();
    $this->tenant = Tenant::factory()->create();
    $this->other = Tenant::factory()->create();
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->secondUser = User::factory()->create(['tenant_id' => $this->other->id]);
    $this->employee = Employee::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => null]);
    $this->secondEmployee = Employee::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => null]);

    // The target definitions consume the retained Tenant, Employee and User
    // tables in the isolated PostgreSQL schema.
    DB::statement('DROP TABLE sites, customer_establishments, customers, establishments CASCADE');
    app(EstablishmentSchema::class)->apply();
    app(CustomerSiteSchema::class)->apply();
    app(EmploymentSchema::class)->apply();
    app(TenantMembershipSchema::class)->apply();
    app(AccessAssignmentSchema::class)->apply();
    $this->app->bind(TenantMembershipGrantBasis::class, AccessGrantBasis::class);

    $this->at = CarbonImmutable::parse('2027-02-01T07:30:00.123456Z');
    $this->travelTo($this->at);
    $this->address = ['street' => 'Hafenstraße', 'house_number' => '12', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE'];
    $this->branch = app(EstablishmentService::class)->create($this->tenant->id, 'Harbour', 'HB', $this->address)->establishment_id;
    $this->foreignBranch = app(EstablishmentService::class)->create($this->other->id, 'Foreign', 'FR', $this->address)->establishment_id;
    $this->membership = app(TenantMembershipService::class)->link($this->tenant->id, $this->user->id, null);
    $this->recipient = app(TenantMembershipService::class)->link($this->tenant->id, $this->secondUser->id, null);
});

afterEach(function (): void {
    if (isset($this->kekPath) && is_file($this->kekPath)) {
        unlink($this->kekPath);
    }
    TenantKey::setKekPath(null);
    DB::purge();
    config(['database.connections.pgsql.search_path' => $this->originalSearchPath]);
    DB::statement('DROP SCHEMA '.$this->schema.' CASCADE');
});

function accessFixtureAssignment(TenantMembership $membership, string $right, CarbonImmutable $from, ?CarbonImmutable $until): string
{
    $id = (string) Str::uuid7();
    DB::table('access_assignments')->insert([
        'id' => $id, 'tenant_id' => $membership->tenant_id, 'membership_id' => $membership->id,
        'permission' => $right, 'valid_from' => $from->format('Y-m-d H:i:s.uP'),
        'valid_until' => $until?->format('Y-m-d H:i:s.uP'),
    ]);

    return $id;
}

function accessFixtureTarget(TenantMembership $membership, string $assignmentId, AccessScope $scope): void
{
    $column = $scope->type->column();
    DB::table('access_assignment_targets')->insert([
        'tenant_id' => $membership->tenant_id, 'assignment_id' => $assignmentId, 'scope' => $scope->type->value,
        ...($column === null ? [] : [$column => $scope->id]),
    ]);
}

/** @param list<string> $permissions */
function accessFixtureAuthority(TenantMembership $actor, array $permissions, AccessScope $scope, CarbonImmutable $from, ?CarbonImmutable $until): void
{
    foreach ($permissions as $right) {
        accessFixtureTarget($actor, accessFixtureAssignment($actor, $right, $from, $until), $scope);
    }
}

/**
 * @param  array<string, string>  $address
 * @return array{customer: string, site: string}
 */
function accessFixtureSite(int $tenant, string $branch, string $name, array $address): array
{
    $customer = (string) Str::uuid7();
    $site = (string) Str::uuid7();
    $json = json_encode($address, JSON_THROW_ON_ERROR);
    DB::table('customers')->insert([
        'id' => $customer, 'tenant_id' => $tenant, 'customer_number' => $customer, 'name' => $name, 'billing_address' => $json,
    ]);
    DB::table('customer_establishments')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'customer_id' => $customer, 'establishment_id' => $branch,
    ]);
    DB::table('sites')->insert([
        'id' => $site, 'tenant_id' => $tenant, 'customer_id' => $customer, 'establishment_id' => $branch,
        'site_number' => $site, 'name' => $name, 'address' => $json,
    ]);

    return ['customer' => $customer, 'site' => $site];
}

it('enforces a concrete same-tenant scope and the exact assignment ownership', function (): void {
    $membership = $this->membership;
    $assignment = accessFixtureAssignment($membership, 'employees.read', $this->at, null);
    $target = ['tenant_id' => $membership->tenant_id, 'assignment_id' => $assignment];

    expect(fn () => DB::table('access_assignment_targets')->insert([
        ...$target, 'scope' => 'establishment', 'establishment_id' => $this->foreignBranch,
    ]))->toThrow(QueryException::class, '23503');
    expect(fn () => DB::table('access_assignment_targets')->insert([
        ...$target, 'tenant_id' => $this->other->id, 'scope' => 'establishment', 'establishment_id' => $this->foreignBranch,
    ]))->toThrow(QueryException::class, '23503');
    expect(fn () => DB::table('access_assignment_targets')->insert([
        ...$target, 'scope' => 'tenant', 'establishment_id' => $this->branch,
    ]))->toThrow(QueryException::class, '23514');
    expect(fn () => DB::table('access_assignment_targets')->insert([
        ...$target, 'scope' => 'site',
    ]))->toThrow(QueryException::class, '23514');
    DB::table('access_assignment_targets')->insert([
        ...$target, 'scope' => 'establishment', 'establishment_id' => $this->branch,
    ]);
    expect(DB::table('access_assignment_targets')->count())->toBe(1);
});

it('authorizes an explicit external membership only in its applicable interval and scope', function (): void {
    $membership = $this->membership;
    $assignments = app(AccessAssignmentService::class);
    $target = AccessScope::establishment($this->branch);
    $ends = $this->at->addHour();
    expect($assignments->allows($membership, 'employees.read', $target))->toBeFalse();

    $grant = accessFixtureAssignment($membership, 'employees.read', $this->at, $ends);
    expect($assignments->allows($membership, 'employees.read', $target))->toBeFalse();
    DB::table('access_assignment_targets')->insert([
        'tenant_id' => $membership->tenant_id, 'assignment_id' => $grant,
        'scope' => 'establishment', 'establishment_id' => $this->branch,
    ]);
    expect($assignments->allows($membership, 'employees.read', $target))->toBeTrue()
        ->and($assignments->allows($membership, 'employees.read', AccessScope::tenant()))->toBeFalse()
        ->and($assignments->allows($membership, 'employees.read', AccessScope::establishment($this->foreignBranch)))->toBeFalse()
        ->and($membership->fresh()->employee_id)->toBeNull();

    $this->travelTo($ends);
    expect($assignments->allows($membership, 'employees.read', $target))->toBeFalse()
        ->and($membership->fresh()->state->value)->toBe('ended');
});

it('bounds scope and time for each delegated permission and audits the expiry exactly once', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $service = app(AccessAssignmentService::class);
    $target = AccessScope::establishment($this->branch);
    $at = $this->at;
    $ceiling = $at->addHours(2);
    $until = $at->addHour();
    accessFixtureAuthority($actor, ['memberships.invite', 'employees.read'], AccessScope::tenant(), $at, $ceiling);
    $input = AccessAssignmentInput::permission('employees.read', [$target], $at, $until);
    expect(fn () => $service->grant($actor, $recipient, $input))->toThrow(AuthorizationException::class);

    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE], $target, $at, $ceiling);
    expect(fn () => $service->grant($actor, $recipient, AccessAssignmentInput::permission(
        'employees.read', [AccessScope::tenant()], $at, $until,
    )))->toThrow(AuthorizationException::class);
    expect(fn () => $service->grant($actor, $recipient, AccessAssignmentInput::permission(
        'employees.read', [$target], $at, $ceiling->addMicrosecond(),
    )))->toThrow(AuthorizationException::class);
    expect(fn () => $service->grant($actor, $recipient, AccessAssignmentInput::permission(
        'employees.read', [AccessScope::establishment($this->foreignBranch)], $at, $until,
    )))->toThrow(AuthorizationException::class);

    $assignment = $service->grant($actor, $recipient, $input);
    expect($recipient->fresh()->state->value)->toBe('active')
        ->and($service->allows($recipient, 'employees.read', $target))->toBeTrue()
        ->and($service->allows($recipient, 'employees.read', AccessScope::tenant()))->toBeFalse()
        ->and($assignment->granted_by_membership_id)->toBe($actor->id);
    $this->travelTo($until);
    expect($service->recordDueExpiries())->toBe(1)
        ->and($service->recordDueExpiries())->toBe(0)
        ->and($recipient->fresh()->state->value)->toBe('ended');
    $entries = DB::table('activity_log')->where('tenant_id', $actor->tenant_id)
        ->where('subject_id', $assignment->id)->orderBy('id')->get();
    expect($entries->pluck('event')->all())->toBe(['access_assignment.granted', 'access_assignment.expired'])
        ->and(json_decode($entries->first()->properties, true, 512, JSON_THROW_ON_ERROR))->toBe([
            'membership_id' => $recipient->id, 'actor_membership_id' => $actor->id,
        ]);
});

it('refuses role amplification while consuming only the rights approved at assignment time', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $service = app(AccessAssignmentService::class);
    $tenant = $actor->tenant_id;
    $scope = AccessScope::tenant();
    $role = (string) Str::uuid7();
    DB::table('access_roles')->insert(['id' => $role, 'tenant_id' => $tenant, 'name' => 'Synthetic review package']);
    $rights = DB::table('access_role_permissions');
    $entry = ['tenant_id' => $tenant, 'role_id' => $role];
    $input = AccessAssignmentInput::role($role, [$scope], $this->at, null);
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_ROLE, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $this->at, null);
    expect(fn () => $service->grant($actor, $recipient, $input))->toThrow(AuthorizationException::class);

    $rights->insert([[...$entry, 'permission' => 'employees.read'], [...$entry, 'permission' => 'employees.read_salary']]);
    expect(fn () => $service->grant($actor, $recipient, $input))->toThrow(AuthorizationException::class);
    $rights->clone()->where($entry)->where('permission', 'employees.read_salary')->delete();
    $assignment = $service->grant($actor, $recipient, $input);
    $rights->insert([...$entry, 'permission' => 'employees.read_salary']);
    expect($assignment->role_permission_ceiling)->toBe(['employees.read'])
        ->and($service->allows($recipient, 'employees.read', $scope))->toBeTrue()
        ->and($service->allows($recipient, 'employees.read_salary', $scope))->toBeFalse();
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'access-role-change']);
    $observer->beginTransaction();
    try {
        $observer->table('access_role_permissions')->where($entry)->where('permission', 'employees.read')->delete();
        expect(fn () => $service->allows($recipient, 'employees.read', $scope))
            ->toThrow(DeadlockException::class, 'must be retried');
        $observer->commit();
        expect(app(TenantMembershipService::class)->reconcileDue())->toBe(1)
            ->and($recipient->fresh()->state->value)->toBe('ended')
            ->and($service->allows($recipient, 'employees.read', $scope))->toBeFalse();
    } finally {
        if ($observer->transactionLevel() > 0) {
            $observer->rollBack();
        }
        $observer->disconnect();
    }
});

it('keeps multiple typed targets on one assignment and rejects a target deleted by another session', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $service = app(AccessAssignmentService::class);
    $first = accessFixtureSite($actor->tenant_id, $this->branch, 'First customer', $this->address);
    $second = accessFixtureSite($actor->tenant_id, $this->branch, 'Second customer', $this->address);
    $foreign = accessFixtureSite($this->other->id, $this->foreignBranch, 'Foreign customer', $this->address);
    $targets = [AccessScope::site($first['site']), AccessScope::site($second['site'])];
    accessFixtureAuthority($actor, [
        AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'sites.read', 'customers.read',
    ], AccessScope::tenant(), $this->at, null);
    expect(fn () => $service->grant($actor, $recipient, AccessAssignmentInput::permission('sites.read',
        [...$targets, AccessScope::site($foreign['site'])], $this->at, null)))->toThrow(AuthorizationException::class);
    $assignment = $service->grant($actor, $recipient, AccessAssignmentInput::permission('sites.read', $targets, $this->at, null));
    expect(DB::table('access_assignment_targets')->where('assignment_id', $assignment->id)->count())->toBe(2)
        ->and($service->allows($recipient, 'sites.read', $targets[0]))->toBeTrue()
        ->and($service->allows($recipient, 'sites.read', $targets[1]))->toBeTrue()
        ->and($service->allows($recipient, 'sites.read', AccessScope::tenant()))->toBeFalse();

    $customer = AccessScope::customer($first['customer']);
    $service->grant($actor, $recipient, AccessAssignmentInput::permission('customers.read', [$customer], $this->at, null));
    expect($service->allows($recipient, 'customers.read', $customer))->toBeTrue()
        ->and($service->allows($recipient, 'customers.read', AccessScope::customer($second['customer'])))->toBeFalse();

    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'access-site-deletion']);
    $observer->beginTransaction();
    try {
        $observer->table('sites')->where('id', $first['site'])->update(['deleted_at' => $this->at->toDateTimeString()]);
        expect(fn () => $service->allows($recipient, 'sites.read', $targets[0]))
            ->toThrow(DeadlockException::class, 'must be retried');
        $observer->commit();
        expect($service->allows($recipient, 'sites.read', $targets[0]))->toBeFalse()
            ->and($service->allows($recipient, 'sites.read', $targets[1]))->toBeFalse()
            ->and($service->allows($recipient, 'customers.read', $customer))->toBeTrue();
    } finally {
        if ($observer->transactionLevel() > 0) {
            $observer->rollBack();
        }
        $observer->disconnect();
    }
});

it('binds self-service to the specific linked Employee and never derives rights from employment', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $tenant = $actor->tenant_id;
    $service = app(AccessAssignmentService::class);
    $memberships = app(TenantMembershipService::class);
    $target = AccessScope::linkedEmployee($this->employee->id);
    $right = 'onboarding.self.read';
    $input = AccessAssignmentInput::permission($right, [$target], $this->at, null);
    accessFixtureAuthority($actor, [
        AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE,
        AccessPermissionCatalog::delegationCeiling($right),
    ], AccessScope::tenant(), $this->at, null);
    expect(fn () => $service->grant($actor, $recipient, $input))->toThrow(AuthorizationException::class);
    $recipient = $memberships->link($tenant, $this->secondUser->id, $this->employee->id);
    $evidence = EmployeeDocument::factory()->contract()->create(['employee_id' => $this->employee->id, 'uploaded_by' => null]);
    app(EmploymentService::class)->start($tenant, $this->employee->id, $this->at, null, $evidence->id, ['contract_type' => 'full_time']);
    expect($recipient->fresh()->state->value)->toBe('active')
        ->and($service->allows($recipient, $right, $target))->toBeFalse()
        ->and($service->allows($recipient, 'employees.read', AccessScope::tenant()))->toBeFalse();

    $service->grant($actor, $recipient, $input);
    expect($service->allows($recipient, $right, $target))->toBeTrue()
        ->and($service->allows($recipient, $right, AccessScope::linkedEmployee($this->secondEmployee->id)))->toBeFalse();
    $recipient = $memberships->link($tenant, $this->secondUser->id, $this->secondEmployee->id);
    expect($recipient->state->value)->toBe('ended')
        ->and($service->allows($recipient, $right, $target))->toBeFalse()
        ->and($service->allows($recipient, $right, AccessScope::linkedEmployee($this->secondEmployee->id)))->toBeFalse();
});

it('requires active delegation authority and records explicitly revoked tenant-wide access once', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $scope = AccessScope::tenant();
    $memberships = app(TenantMembershipService::class);
    $service = app(AccessAssignmentService::class);
    $input = AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null);
    expect($service->allows($recipient, 'employees.read', $scope))->toBeFalse();
    accessFixtureAuthority($actor, [
        AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, AccessPermissionCatalog::REVOKE,
        'employees.read',
    ], $scope, $this->at, null);
    $memberships->setSuspended($actor->tenant_id, $this->user->id, true);
    expect(fn () => $service->grant($actor, $recipient, $input))->toThrow(AuthorizationException::class);
    $memberships->setSuspended($actor->tenant_id, $this->user->id, false);
    $assignment = $service->grant($actor, $recipient, $input);
    expect($recipient->fresh()->employee_id)->toBeNull()
        ->and($service->allows($recipient, 'employees.read', $scope))->toBeTrue()
        ->and($service->revoke($actor, $recipient, $assignment->id))->toBeTrue()
        ->and($service->revoke($actor, $recipient, $assignment->id))->toBeFalse()
        ->and($service->allows($recipient, 'employees.read', $scope))->toBeFalse()
        ->and($recipient->fresh()->state->value)->toBe('ended');
    expect(DB::table('activity_log')->where('subject_id', $assignment->id)
        ->where('event', 'access_assignment.revoked')->count())->toBe(1);
});

it('checks a committed Establishment closure independently of the grant clock sample', function (): void {
    $member = $this->membership;
    $target = AccessScope::establishment($this->branch);
    $at = CarbonImmutable::parse(DB::scalar('SELECT clock_timestamp()'));
    $this->travelTo($at);
    accessFixtureTarget($member, accessFixtureAssignment($member, 'employees.read', $at->subDay(), null), $target);
    $service = app(AccessAssignmentService::class);
    expect($service->allows($member, 'employees.read', $target))->toBeTrue();

    app(EstablishmentService::class)->close($member->tenant_id, $this->branch);
    expect(app(TenantMembershipService::class)->reconcileDue())->toBe(1)
        ->and($member->fresh()->state->value)->toBe('ended')
        ->and($service->allows($member, 'employees.read', $target))->toBeFalse();
});

it('supports explicit time-limited external access without a local personnel record', function (string $right, string $kind): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $scope = AccessScope::tenant();
    $domain = accessFixtureSite($actor->tenant_id, $this->branch, 'Synthetic external assignment', $this->address);
    $target = match ($kind) {
        'establishment' => AccessScope::establishment($this->branch),
        'customer' => AccessScope::customer($domain['customer']),
        'site' => AccessScope::site($domain['site']),
    };
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, $right],
        $scope, $this->at, null);
    $service = app(AccessAssignmentService::class);
    $until = $this->at->addDay();
    $service->grant($actor, $recipient, AccessAssignmentInput::permission($right, [$target], $this->at, $until));
    expect($recipient->fresh()->employee_id)->toBeNull()
        ->and($service->allows($recipient, $right, $target))->toBeTrue()
        ->and($service->allows($recipient, $right, $scope))->toBeFalse();

    $this->travelTo($until);
    expect($service->allows($recipient, $right, $target))->toBeFalse();
})->with([
    'external HR' => ['employees.read_sensitive', 'establishment'],
    'external auditor' => ['site_documents.read', 'site'],
    'external tax adviser' => ['contracts.read', 'customer'],
]);

it('persists mixed target types with their own foreign keys', function (): void {
    $actor = $this->membership;
    $domain = accessFixtureSite($actor->tenant_id, $this->branch, 'Synthetic mixed targets', $this->address);
    $targets = [AccessScope::customer($domain['customer']), AccessScope::site($domain['site'])];
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'sites.read'],
        AccessScope::tenant(), $this->at, null);
    $assignment = app(AccessAssignmentService::class)->grant($actor, $this->recipient,
        AccessAssignmentInput::permission('sites.read', $targets, $this->at, null));
    $rows = DB::table('access_assignment_targets')->where('assignment_id', $assignment->id)->orderBy('id')->get();
    expect($rows->pluck('customer_id')->all())->toBe([$domain['customer'], null])
        ->and($rows->pluck('site_id')->all())->toBe([null, $domain['site']]);
});

it('suppresses unrelated request audit context for assignment events', function (): void {
    $actor = $this->membership;
    $scope = AccessScope::tenant();
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $this->at, null);
    request()->merge(['organizational_unit_id' => (string) Str::uuid7()]);
    $assignment = app(AccessAssignmentService::class)->grant($actor, $this->recipient,
        AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null));
    expect(DB::table('activity_log')->where('subject_id', $assignment->id)->sole()->organizational_unit_id)->toBeNull();
});

it('checks the current clock after locking concrete scope rows', function (): void {
    $member = $this->membership;
    $domain = accessFixtureSite($member->tenant_id, $this->branch, 'Synthetic expiry target', $this->address);
    $target = AccessScope::site($domain['site']);
    $until = $this->at->addHour();
    accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    accessFixtureAuthority($member, ['sites.read'], $target, $this->at, $until);
    $this->travelTo($until->subMicrosecond());
    $reads = 0;
    DB::listen(function (QueryExecuted $event) use (&$reads, $until): void {
        if (str_contains($event->sql, 'from "sites"') && str_ends_with($event->sql, 'for share nowait') && ++$reads === 2) {
            $this->travelTo($until);
        }
    });
    expect(app(AccessAssignmentService::class)->allows($member, 'sites.read', $target))->toBeFalse()
        ->and($reads)->toBeGreaterThanOrEqual(2)
        ->and($member->fresh()->state->value)->toBe('active');
});

it('preserves natural expiry when revocation is requested after the deadline', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $scope = AccessScope::tenant();
    accessFixtureAuthority($actor, [
        AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE,
        AccessPermissionCatalog::REVOKE, 'employees.read',
    ], $scope, $this->at, null);
    $service = app(AccessAssignmentService::class);
    $until = $this->at->addHour();
    $assignment = $service->grant($actor, $recipient, AccessAssignmentInput::permission('employees.read', [$scope], $this->at, $until));
    $this->travelTo($until);
    expect($service->revoke($actor, $recipient, $assignment->id))->toBeFalse()
        ->and($service->recordDueExpiries())->toBe(0)
        ->and($assignment->fresh()->expiry_recorded_at?->equalTo($until))->toBeTrue()
        ->and($assignment->fresh()->revoked_at)->toBeNull();
    expect(DB::table('activity_log')->where('subject_id', $assignment->id)->orderBy('id')->pluck('event')->all())
        ->toBe(['access_assignment.granted', 'access_assignment.expired']);
});

it('does not recognize a stored permission with an inapplicable scope as a membership basis', function (): void {
    $member = $this->membership;
    $tenant = AccessScope::tenant();
    $site = AccessScope::site(accessFixtureSite($member->tenant_id, $this->branch, 'Synthetic invalid scope', $this->address)['site']);
    $grant = accessFixtureAssignment($member, 'memberships.invite', $this->at, null);
    accessFixtureTarget($member, $grant, $tenant);
    accessFixtureTarget($member, $grant, $site);
    accessFixtureAuthority($member, ['employees.read'], $site, $this->at, null);
    $service = app(AccessAssignmentService::class);
    expect($service->allows($member, 'memberships.invite', $tenant))->toBeFalse()
        ->and($service->allows($member, 'employees.read', $site))->toBeFalse()
        ->and($member->fresh()->state->value)->toBe('ended');
});

it('rejects persistence outside the membership transaction before inserting any row', function (): void {
    $input = AccessAssignmentInput::permission('employees.read', [AccessScope::establishment($this->foreignBranch)], $this->at, null);
    expect(fn () => app(AccessAssignmentRepository::class)->issue($this->recipient, null, $input, []))
        ->toThrow(LogicException::class, 'requires a transaction');
    expect(DB::table('access_assignments')->count())->toBe(0);
});

it('uses retryable nonblocking acquisition when an enclosing action holds one account or a peer holds the audit lock', function (string $lock): void {
    [$recipient, $actor] = $this->membership->user_id < $this->recipient->user_id
        ? [$this->membership, $this->recipient]
        : [$this->recipient, $this->membership];
    $scope = AccessScope::tenant();
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $this->at, null);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'access-contention-'.$lock]);
    DB::statement("SET lock_timeout TO '200ms'");
    $observer->beginTransaction();
    if ($lock === 'lower account') {
        $observer->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['global-identity-operation:'.$recipient->user_id]);
    } else {
        $observer->select('SELECT pg_advisory_xact_lock(?)', [$actor->tenant_id]);
    }
    $service = app(AccessAssignmentService::class);
    $input = AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null);
    try {
        $operation = $lock === 'lower account' ? fn () => DB::transaction(function () use ($service, $actor, $scope, $recipient, $input): void {
            expect($service->allows($actor, 'employees.read', $scope))->toBeTrue();
            $service->grant($actor, $recipient, $input);
        }) : fn () => $service->grant($actor, $recipient, $input);
        expect($operation)->toThrow(DeadlockException::class, 'must be retried');
        expect(DB::table('access_assignments')->where('membership_id', $recipient->id)->count())->toBe(0);
    } finally {
        $observer->rollBack();
        $observer->disconnect();
        DB::statement('RESET lock_timeout');
    }
    expect($service->grant($actor, $recipient, $input)->membership_id)->toBe($recipient->id);
})->with(['lower account', 'audit lock']);

it('rejects a resource or role amendment from a snapshot older than the assignment', function (bool $roleChange): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $tenant = $actor->tenant_id;
    $role = (string) Str::uuid7();
    $site = accessFixtureSite($tenant, $this->branch, 'Synthetic snapshot target', $this->address)['site'];
    $scope = AccessScope::site($site);
    DB::table('access_roles')->insert(['id' => $role, 'tenant_id' => $tenant, 'name' => 'Synthetic snapshot role']);
    $assignmentRights = ['tenant_id' => $tenant, 'role_id' => $role, 'permission' => 'sites.read'];
    DB::table('access_role_permissions')->insert($assignmentRights);
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_ROLE, AccessPermissionCatalog::ASSIGN_SCOPE, 'sites.read'],
        AccessScope::tenant(), $this->at, null);
    $service = app(AccessAssignmentService::class);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'access-stale-basis-snapshot']);
    $amend = fn (): int => $roleChange
        ? $observer->table('access_role_permissions')->where($assignmentRights)->delete()
        : $observer->table('sites')->where('id', $site)->update(['deleted_at' => $this->at->toDateTimeString()]);
    $observer->beginTransaction();
    try {
        $observer->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        expect($observer->table('access_assignments')->where('membership_id', $recipient->id)->count())->toBe(0);
        $service->grant($actor, $recipient, AccessAssignmentInput::role($role, [$scope], $this->at, null));
        expect($recipient->fresh()->state->value)->toBe('active');
        expect($amend)->toThrow(QueryException::class, '40001');
        $observer->rollBack();
        expect($amend())->toBe(1)
            ->and(app(TenantMembershipService::class)->reconcileDue())->toBe(1)
            ->and($recipient->fresh()->state->value)->toBe('ended')
            ->and($service->allows($recipient, 'sites.read', $scope))->toBeFalse();
    } finally {
        if ($observer->transactionLevel() > 0) {
            $observer->rollBack();
        }
        $observer->disconnect();
    }
})->with(['target deletion' => false, 'role amendment' => true]);

it('rejects an audit append from an older transaction snapshot and preserves the current chain', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $scope = AccessScope::tenant();
    $input = AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null);
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $this->at, null);
    $service = app(AccessAssignmentService::class);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'access-current-audit']);
    $default = DB::getDefaultConnection();
    $peerHash = null;
    try {
        expect(function () use ($service, $actor, $recipient, $input, $observer, $default, &$peerHash): void {
            DB::transaction(function () use ($service, $actor, $recipient, $input, $observer, $default, &$peerHash): void {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                DB::table('activity_log')->count();
                DB::setDefaultConnection($observer->getName());
                try {
                    $peerHash = activity('employee_changes')->performedOn($this->employee)->causedByAnonymous()
                        ->log('Synthetic event in the other session')?->fresh()->event_hash;
                } finally {
                    DB::setDefaultConnection($default);
                }
                $service->grant($actor, $recipient, $input);
            });
        })->toThrow(LogicException::class, 'requires READ COMMITTED');
        expect($peerHash)->toBeString()
            ->and(DB::table('access_assignments')->where('membership_id', $recipient->id)->count())->toBe(0)
            ->and($recipient->fresh()->state->value)->toBe('ended');

        $assignment = $service->grant($actor, $recipient, $input);
        expect(DB::table('activity_log')->where('subject_id', $assignment->id)->sole()->previous_hash)->toBe($peerHash);
    } finally {
        $observer->disconnect();
    }
});

it('does not skip invalidation when an older snapshot still sees a dirty membership', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $tenant = $actor->tenant_id;
    $role = (string) Str::uuid7();
    $scope = AccessScope::tenant();
    $entry = ['tenant_id' => $tenant, 'role_id' => $role];
    DB::table('access_roles')->insert(['id' => $role, 'tenant_id' => $tenant, 'name' => 'Synthetic projection role']);
    DB::table('access_role_permissions')->insert([...$entry, 'permission' => 'employees.read']);
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_ROLE, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $this->at, null);
    app(AccessAssignmentService::class)->grant($actor, $recipient, AccessAssignmentInput::role($role, [$scope], $this->at, null));
    DB::table('access_role_permissions')->insert([...$entry, 'permission' => 'employees.update']);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'access-stale-projection']);
    $amend = fn (): int => $observer->table('access_role_permissions')->where($entry)->where('permission', 'employees.read')->delete();
    $observer->beginTransaction();
    try {
        $observer->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        expect($observer->table('tenant_memberships')->where('id', $recipient->id)->sole()->basis_dirty)->toBeTrue();
        $memberships = app(TenantMembershipService::class);
        expect($memberships->reconcile($tenant, $recipient->user_id)->basis_dirty)->toBeFalse();
        expect($amend)->toThrow(QueryException::class, '40001');
        $observer->rollBack();
        expect($amend())->toBe(1)
            ->and($memberships->reconcileDue())->toBe(1)
            ->and($recipient->fresh()->state->value)->toBe('ended');
    } finally {
        if ($observer->transactionLevel() > 0) {
            $observer->rollBack();
        }
        $observer->disconnect();
    }
});

it('locks the reconciled membership before appending to the tenant audit chain', function (): void {
    $actor = $this->membership;
    $recipient = $this->recipient;
    $scope = AccessScope::tenant();
    $service = app(AccessAssignmentService::class);
    accessFixtureAuthority($actor, [
        AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE,
        AccessPermissionCatalog::REVOKE, 'employees.read',
    ], $scope, $this->at, null);
    $assignment = $service->grant($actor, $recipient, AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null));
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'access-audit-order']);
    $probes = 0;
    DB::listen(function (QueryExecuted $event) use ($observer, $recipient, &$probes): void {
        if ($event->sql !== 'SELECT pg_try_advisory_xact_lock(?)' || $event->connection === $observer || ++$probes !== 1) {
            return;
        }
        expect(fn () => $observer->table('tenant_memberships')->where('id', $recipient->id)->lock('for no key update nowait')->first())
            ->toThrow(QueryException::class, '55P03');
    });
    try {
        expect($service->revoke($actor, $recipient, $assignment->id))->toBeTrue()
            ->and($probes)->toBe(1)
            ->and($recipient->fresh()->state->value)->toBe('ended');
    } finally {
        $observer->disconnect();
    }
});

it('attributes human events to the checked actor and preserves privileged visibility', function (): void {
    $actor = $this->membership;
    $scope = AccessScope::tenant();
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $this->at, null);
    $reader = User::factory()->create(['tenant_id' => $actor->tenant_id]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($actor->tenant_id);
    $reader->givePermissionTo(Permission::findOrCreate('activity_log.read', 'sanctum'));
    $assignment = app(AccessAssignmentService::class)->grant($actor, $this->recipient,
        AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null));
    $audit = Activity::query()->where('subject_id', $assignment->id)->sole();
    expect($audit->causer_id)->toBe($actor->user_id)
        ->and($audit->causer_type)->toBe(User::class)
        ->and(app(ActivityPolicy::class)->view($reader, $audit))->toBeFalse();
});

it('rechecks delegation and natural expiry after loading revocation targets', function (bool $actorExpires): void {
    $actor = $this->membership;
    $scope = AccessScope::tenant();
    $until = $this->at->addHour();
    $service = app(AccessAssignmentService::class);
    accessFixtureAuthority($actor, [
        AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read',
    ], $scope, $this->at, null);
    accessFixtureAuthority($actor, [AccessPermissionCatalog::REVOKE], $scope, $this->at, $actorExpires ? $until : null);
    $assignment = $service->grant($actor, $this->recipient,
        AccessAssignmentInput::permission('employees.read', [$scope], $this->at, $actorExpires ? null : $until));
    $this->travelTo($until->subMicrosecond());
    $matchingReads = 0;
    DB::listen(function (QueryExecuted $event) use (&$matchingReads, $assignment, $until): void {
        if (str_contains($event->sql, 'from "access_assignment_targets"')
            && in_array($assignment->id, $event->bindings, true) && ++$matchingReads === 1) {
            $this->travelTo($until);
        }
    });
    $revoke = fn (): bool => $service->revoke($actor, $this->recipient, $assignment->id);
    if ($actorExpires) {
        expect($revoke)->toThrow(AuthorizationException::class);
    } else {
        expect($revoke())->toBeFalse()->and($assignment->fresh()->expiry_recorded_at?->equalTo($until))->toBeTrue();
    }
    expect($matchingReads)->toBeGreaterThanOrEqual(1)->and($assignment->fresh()->revoked_at)->toBeNull();
})->with(['revoke authority expires' => true, 'assignment expires' => false]);

it('allows retention deletion of an unlinked Employee without losing assignment audit history', function (): void {
    $actor = $this->membership;
    $tenant = $actor->tenant_id;
    $scope = AccessScope::tenant();
    $memberships = app(TenantMembershipService::class);
    $recipient = $memberships->link($tenant, $this->recipient->user_id, $this->employee->id);
    accessFixtureAuthority($actor, [
        AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE,
        AccessPermissionCatalog::delegationCeiling('employee.profile.read'), AccessPermissionCatalog::REVOKE,
    ], $scope, $this->at, null);
    $target = AccessScope::linkedEmployee($this->employee->id);
    $service = app(AccessAssignmentService::class);
    $assignment = $service->grant($actor, $recipient, AccessAssignmentInput::permission('employee.profile.read', [$target], $this->at, null));
    $memberships->link($tenant, $recipient->user_id, null);
    expect($service->revoke($actor, $recipient, $assignment->id))->toBeTrue();

    expect($this->employee->forceDelete())->toBeTrue()
        ->and($assignment->fresh()->revoked_at)->not->toBeNull()
        ->and(DB::table('access_assignment_targets')->where('assignment_id', $assignment->id)->sole()->employee_id)->toBeNull()
        ->and($service->allows($recipient, 'employee.profile.read', $target))->toBeFalse()
        ->and(DB::table('activity_log')->where('subject_id', $assignment->id)->where('event', 'access_assignment.revoked')->count())->toBe(1);
});

it('rejects a creation right on a Site that already exists', function (): void {
    $actor = $this->membership;
    $site = AccessScope::site(accessFixtureSite($actor->tenant_id, $this->branch, 'Synthetic create target', $this->address)['site']);
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'sites.create'],
        AccessScope::tenant(), $this->at, null);
    $service = app(AccessAssignmentService::class);
    expect(fn () => $service->grant($actor, $this->recipient, AccessAssignmentInput::permission('sites.create', [$site], $this->at, null)))
        ->toThrow(AuthorizationException::class);
    accessFixtureAuthority($this->recipient, ['sites.create'], $site, $this->at, null);
    expect($service->allows($this->recipient, 'sites.create', $site))->toBeFalse()
        ->and($this->recipient->fresh()->state->value)->toBe('ended');
});
