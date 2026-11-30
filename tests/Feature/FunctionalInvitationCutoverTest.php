<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\GlobalIdentityOperation;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScope;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\EmploymentService;
use App\Services\EstablishmentService;
use App\Services\GlobalIdentity\GlobalIdentityAccounts;
use App\Services\GlobalIdentity\GlobalIdentityOperationService;
use App\Services\PersonnelEvidence\EvidenceClassification;
use App\Services\TenantMembershipService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\GlobalIdentityTestFixture;

uses()->group('serial');

beforeEach(function (): void {
    $this->schema = 'invitation_cutover_'.bin2hex(random_bytes(8));
    $this->originalSearchPath = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$this->schema);
    config(['database.connections.pgsql.search_path' => $this->schema.',public']);
    DB::purge();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    GlobalIdentityTestFixture::prepare();
    Queue::fake();
    $this->tenant = Tenant::factory()->create();
    $this->issuer = User::factory()->create();
    $this->employee = Employee::withoutEvents(function (): Employee {
        $employee = new Employee;
        $employee->forceFill([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $this->tenant->id,
            'employee_number' => 'INVITATION-EMPLOYEE',
            'first_name' => 'Erika',
            'last_name' => 'Müller',
            'date_of_birth' => '1990-04-15',
            'contract_type' => 'part_time',
        ])->saveOrFail();

        return $employee;
    });
    $membership = app(TenantMembershipService::class)->link($this->tenant->id, $this->issuer->id, null);
    $this->from = now()->toImmutable()->subHour()->utc()->startOfSecond();
    foreach ([
        'memberships.invite',
        'memberships.link_employee',
        'customers.read',
        AccessPermissionCatalog::ASSIGN_PERMISSION,
        AccessPermissionCatalog::ASSIGN_SCOPE,
    ] as $permission) {
        DB::transaction(fn () => app(AccessAssignmentRepository::class)->issue(
            $membership, null, AccessAssignmentInput::permission($permission, [AccessScope::tenant()], $this->from, null), [],
        ));
    }
    $this->issuerToken = $this->postJson('/v1/auth/token', [
        'email' => $this->issuer->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');
    $this->proof = ['first_name' => 'Erika', 'last_name' => 'Mueller', 'date_of_birth' => '1990-04-15'];
    $this->grant = [
        'right' => ['kind' => 'permission', 'name' => 'customers.read'],
        'scopes' => [['kind' => 'tenant']],
        'valid_from' => $this->from->format('Y-m-d\TH:i:s\Z'),
        'valid_until' => null,
    ];
});

afterEach(function (): void {
    DB::purge();
    config(['database.connections.pgsql.search_path' => $this->originalSearchPath]);
    DB::statement('DROP SCHEMA '.$this->schema.' CASCADE');
});

it('durably retires an eligible Employee invitation after incorrect proof before creating an account', function (): void {
    $email = 'new-invited-employee@secpal.dev';
    Auth::forgetGuards();
    $this->withToken($this->issuerToken)->postJson('/v1/invitations', [
        'email' => $email,
        'employee_id' => $this->employee->id,
        'grants' => [$this->grant],
    ])->assertAccepted()->assertExactJson(['message' => 'Request accepted.']);

    $invitation = TenantInvitation::query()->sole();
    $operation = GlobalIdentityOperation::query()->findOrFail($invitation->id);
    $token = app(GlobalIdentityOperationService::class)->openToken($operation);
    $path = "/v1/auth/invitations/{$operation->id}/register";
    $registration = [
        'token' => $token,
        'name' => 'Synthetic New User',
        'password' => 'Synthetic-invitation-registration-2026!',
    ];
    Auth::forgetGuards();
    $this->withoutToken();
    $this->postJson($path, [...$registration, 'employee_proof' => ['first_name' => 'Erika']])->assertUnprocessable();
    $this->postJson($path, [...$registration, 'employee_proof' => $this->proof, 0 => 'unexpected'])
        ->assertUnprocessable()->assertJsonValidationErrors('payload');
    expect($operation->fresh()->token_hash)->not->toBeNull();
    $wrongProof = [...$this->proof, 'date_of_birth' => '1990-04-16'];
    $this->postJson($path, [...$registration, 'employee_proof' => $wrongProof])
        ->assertConflict()->assertExactJson([
            'message' => 'This operation is unavailable.',
            'code' => 'IDENTITY_OPERATION_UNAVAILABLE',
        ]);

    $observer = DB::build(config('database.connections.pgsql'));
    try {
        $stored = $observer->table('global_identity_operations')->where('id', $operation->id)->first();
        expect($stored->terminal_reason)->toBe('revoked')
            ->and($stored->token_hash)->toBeNull()
            ->and($stored->delivery_token_enc)->toBeNull()
            ->and($observer->table('tenant_invitations')->where('id', $invitation->id)->value('revoked_at'))->not->toBeNull();
    } finally {
        $observer->disconnect();
    }
    $this->postJson($path, [...$registration, 'employee_proof' => $this->proof])->assertConflict();
    expect(app(GlobalIdentityAccounts::class)->find($email))->toBeNull()
        ->and($this->employee->fresh()->last_name)->toBe('Müller');
    $this->assertDatabaseCount('tenant_memberships', 1);
    $this->assertDatabaseCount('access_assignments', 5);
});

it('binds existing accounts to the exact Employee and preserves already verified links', function (): void {
    $intended = User::factory()->create(['name' => 'Unrelated Global Display Name']);
    $unrelated = User::factory()->create();
    $issue = function (?Employee $employee, array $grant) use ($intended): GlobalIdentityOperation {
        Auth::forgetGuards();
        $this->withToken($this->issuerToken)->postJson('/v1/invitations', [
            'email' => $intended->emailForDisplay(),
            ...($employee === null ? [] : ['employee_id' => $employee->id]),
            'grants' => [$grant],
        ])->assertAccepted()->assertExactJson(['message' => 'Request accepted.']);

        return GlobalIdentityOperation::query()->where('user_id', $intended->id)->latest('id')->firstOrFail();
    };
    $credential = function (User $user): string {
        Auth::forgetGuards();

        return $this->withoutToken()->postJson('/v1/auth/token', [
            'email' => $user->emailForDisplay(),
            'password' => 'password',
        ])->assertCreated()->json('token');
    };
    $accept = function (GlobalIdentityOperation $operation, string $credential, ?array $proof) {
        Auth::forgetGuards();

        return $this->withToken($credential)->postJson("/v1/auth/invitations/{$operation->id}/accept", [
            'token' => app(GlobalIdentityOperationService::class)->openToken($operation),
            ...($proof === null ? [] : ['employee_proof' => $proof]),
        ]);
    };
    $intendedCredential = $credential($intended);
    $otherCredential = $credential($unrelated);
    $operation = $issue($this->employee, $this->grant);
    $accept($operation, $otherCredential, [...$this->proof, 'date_of_birth' => '1990-04-16'])->assertConflict();
    expect($operation->fresh()->terminal_reason)->toBeNull();

    Employee::withoutEvents(fn () => $this->employee->update(['date_of_birth' => null]));
    $accept($operation, $intendedCredential, $this->proof)->assertConflict();
    expect($operation->fresh()->terminal_reason)->toBeNull();
    Employee::withoutEvents(fn () => $this->employee->update(['date_of_birth' => '1990-04-15']));

    $accept($operation, $intendedCredential, $this->proof)->assertNoContent();
    $membership = TenantMembership::query()->where('user_id', $intended->id)->sole();
    $verifiedAt = $membership->employee_link_verified_at;
    expect($membership->employee_id)->toBe($this->employee->id)
        ->and($verifiedAt)->not->toBeNull()
        ->and($intended->fresh()->name)->toBe('Unrelated Global Display Name')
        ->and($intended->fresh()->password)->toBe($intended->password);

    $nextGrant = [...$this->grant, 'valid_from' => $this->from->addMinute()->format('Y-m-d\TH:i:s\Z')];
    $accept($issue($this->employee, $nextGrant), $intendedCredential, null)->assertNoContent();
    expect($membership->fresh()->employee_link_verified_at->equalTo($verifiedAt))->toBeTrue();
    $accept($issue(null, [...$nextGrant, 'valid_from' => $this->from->addMinutes(2)->format('Y-m-d\TH:i:s\Z')]), $intendedCredential, null)
        ->assertNoContent();
    expect($membership->fresh()->employee_id)->toBe($this->employee->id);
});

it('serializes acceptance with two database sessions and rolls back account and access on interruption', function (): void {
    $email = 'interrupted-invitation@secpal.dev';
    Auth::forgetGuards();
    $this->withToken($this->issuerToken)->postJson('/v1/invitations', [
        'email' => $email,
        'employee_id' => $this->employee->id,
        'grants' => [$this->grant],
    ])->assertAccepted();
    $operation = GlobalIdentityOperation::query()->sole();
    $path = "/v1/auth/invitations/{$operation->id}/register";
    $payload = [
        'token' => app(GlobalIdentityOperationService::class)->openToken($operation),
        'name' => 'New Colleague',
        'password' => 'Synthetic-invitation-registration-2026!',
        'employee_proof' => $this->proof,
    ];
    Auth::forgetGuards();
    $this->withoutToken();
    $this->postJson($path, [...$payload, 'password' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('password');
    expect($operation->fresh()->terminal_reason)->toBeNull()
        ->and(app(GlobalIdentityAccounts::class)->find($email))->toBeNull();

    $interrupt = true;
    TenantInvitation::saving(static function (TenantInvitation $invitation) use (&$interrupt): void {
        if ($interrupt && $invitation->accepted_at !== null) {
            throw new RuntimeException('Synthetic interruption before acceptance commit.');
        }
    });
    $this->postJson($path, $payload)->assertInternalServerError();
    expect($operation->fresh()->terminal_reason)->toBeNull()
        ->and(app(GlobalIdentityAccounts::class)->find($email))->toBeNull();
    $this->assertDatabaseCount('tenant_memberships', 1);
    $this->assertDatabaseCount('access_assignments', 5);

    $interrupt = false;
    $observer = DB::build(config('database.connections.pgsql'));
    $observed = false;
    DB::listen(static function (QueryExecuted $query) use ($observer, $operation, &$observed): void {
        if ($observed || $query->connection === $observer
            || ! str_contains($query->sql, '"global_identity_operations"')
            || ! str_contains($query->sql, 'for update')
            || ! in_array($operation->id, $query->bindings, true)) {
            return;
        }
        $observed = true;
        expect(fn () => $observer->table('global_identity_operations')->where('id', $operation->id)->lock('for update nowait')->first())
            ->toThrow(QueryException::class, '55P03');
    });
    try {
        $this->postJson($path, $payload)->assertNoContent();
        expect($observed)->toBeTrue();
    } finally {
        $observer->disconnect();
    }
    $this->postJson($path, $payload)->assertConflict();
    $account = app(GlobalIdentityAccounts::class)->find($email);
    expect($account)->toBeInstanceOf(User::class)
        ->and($operation->fresh()->terminal_reason)->toBe('consumed');
    $this->assertDatabaseHas('tenant_memberships', [
        'user_id' => $account->id,
        'tenant_id' => $this->tenant->id,
        'employee_id' => $this->employee->id,
    ]);
    $this->assertDatabaseCount('access_assignments', 6);
});

it('preserves an existing account and its independent Tenant grants after rejected Employee proof', function (): void {
    $account = User::factory()->create();
    $otherTenant = Tenant::factory()->create();
    $otherMembership = app(TenantMembershipService::class)->link($otherTenant->id, $account->id, null);
    $otherGrant = DB::transaction(fn () => app(AccessAssignmentRepository::class)->issue(
        $otherMembership, null, AccessAssignmentInput::permission('customers.read', [AccessScope::tenant()], $this->from, null), [],
    ));
    $credential = app(App\Services\MembershipContext\CredentialMembershipService::class)->issueToken($account, 'Existing independent account')['token'];
    $expectedMembership = $otherMembership->fresh()->getAttributes();
    $expectedGrant = $otherGrant->fresh()->getAttributes();
    Auth::forgetGuards();
    $this->withToken($this->issuerToken)->postJson('/v1/invitations', [
        'email' => $account->emailForDisplay(),
        'employee_id' => $this->employee->id,
        'grants' => [$this->grant],
    ])->assertAccepted();
    $operation = GlobalIdentityOperation::query()->sole();
    $token = app(GlobalIdentityOperationService::class)->openToken($operation);
    $uri = "/v1/auth/invitations/{$operation->id}/accept";
    Auth::forgetGuards();
    $this->withToken($credential)->postJson($uri, [
        'token' => str_repeat('a', 43),
        'employee_proof' => [...$this->proof, 'last_name' => 'Zebra'],
    ])->assertConflict();
    expect($operation->fresh()->terminal_reason)->toBeNull();
    $this->postJson($uri, [
        'token' => $token,
        'employee_proof' => [...$this->proof, 'last_name' => 'Zebra'],
    ])->assertConflict()->assertExactJson([
        'message' => 'This operation is unavailable.',
        'code' => 'IDENTITY_OPERATION_UNAVAILABLE',
    ]);
    expect($operation->fresh()->terminal_reason)->toBe('revoked')
        ->and($otherMembership->fresh()->getAttributes())->toBe($expectedMembership)
        ->and($otherGrant->fresh()->getAttributes())->toBe($expectedGrant)
        ->and($account->fresh()->password)->toBe($account->password)
        ->and($this->employee->fresh()->last_name)->toBe('Müller');
    $this->assertDatabaseMissing('tenant_memberships', ['tenant_id' => $this->tenant->id, 'user_id' => $account->id]);
    Auth::forgetGuards();
    $this->getJson('/v1/auth/membership-context')->assertOk();
});

it('requires separate linkage authority and revalidates delegation before comparing proof', function (): void {
    $id = $this->employee->id;
    $email = 'delegation-invitation@secpal.dev';
    $issuer = TenantMembership::query()->where('user_id', $this->issuer->id)->sole();
    $change = fn (string $code, bool $revoked) => app(TenantMembershipService::class)->change(
        $this->tenant->id,
        $this->issuer->id,
        static fn (TenantMembership $member) => DB::table('access_assignments')
            ->where('membership_id', $member->id)->where('permission', $code)
            ->update(['revoked_at' => $revoked ? now() : null]),
    );
    $body = ['email' => $email, 'employee_id' => $id, 'grants' => [$this->grant]];
    $change('memberships.link_employee', true);
    Auth::forgetGuards();
    $this->withToken($this->issuerToken)->postJson('/v1/invitations', $body)->assertForbidden();
    $this->assertDatabaseCount('tenant_invitations', 0);
    DB::transaction(fn () => app(AccessAssignmentRepository::class)->issue(
        $issuer, null, AccessAssignmentInput::permission('memberships.link_employee', [AccessScope::tenant()], $this->from, null), [],
    ));
    Auth::forgetGuards();
    $this->postJson('/v1/invitations', $body)->assertAccepted();
    $operation = GlobalIdentityOperation::query()->sole();
    expect(app(AccessAssignmentService::class)->allows($issuer, 'memberships.link_employee', AccessScope::tenant()))->toBeTrue();
    $change(AccessPermissionCatalog::ASSIGN_SCOPE, true);
    Auth::forgetGuards();
    $this->withoutToken()->postJson("/v1/auth/invitations/{$operation->id}/register", [
        'token' => app(GlobalIdentityOperationService::class)->openToken($operation),
        'name' => 'Synthetic New User',
        'password' => 'Synthetic-invitation-registration-2026!',
        'employee_proof' => [...$this->proof, 'date_of_birth' => '1990-04-16'],
    ])->assertConflict();
    expect($operation->fresh()->terminal_reason)->toBeNull()
        ->and(app(GlobalIdentityAccounts::class)->find($email))->toBeNull();
});

it('uses employment as a membership basis without turning proof into permissions', function (): void {
    $tenantId = $this->tenant->id;
    $employee = $this->employee;
    $employee->update(['status' => Employee::STATUS_PRE_CONTRACT]);
    $evidence = EmployeeDocument::factory()->contract()->create([
        'employee_id' => $employee->id,
        'uploaded_by' => null,
        'evidence_class' => EvidenceClassification::Agreement->value,
    ]);
    $establishment = app(EstablishmentService::class)->create($tenantId, 'Invitation Branch', null, [
        'street' => 'Hafenstraße', 'house_number' => '7', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
    ]);
    $from = now()->toImmutable();
    DB::transaction(function () use ($tenantId, $employee, $evidence, $establishment, $from): void {
        app(EmploymentService::class)->start($tenantId, $employee->id, $from, null, $evidence->id, ['contract_type' => 'part_time']);
        app(EmployeeEstablishmentAssignmentService::class)->schedule($tenantId, $employee->id, $establishment->establishment_id, $from, null);
    });

    $email = 'employment-basis-invitation@secpal.dev';
    Auth::forgetGuards();
    $this->withToken($this->issuerToken)->postJson('/v1/invitations', [
        'email' => $email,
        'employee_id' => $employee->id,
        'grants' => [],
    ])->assertAccepted();
    $operation = GlobalIdentityOperation::query()->sole();
    Auth::forgetGuards();
    $this->withoutToken()->postJson("/v1/auth/invitations/{$operation->id}/register", [
        'token' => app(GlobalIdentityOperationService::class)->openToken($operation),
        'name' => 'New Colleague',
        'password' => 'Synthetic-invitation-registration-2026!',
        'employee_proof' => $this->proof,
    ])->assertNoContent();
    $user = app(GlobalIdentityAccounts::class)->find($email);
    expect($user)->toBeInstanceOf(User::class);
    $membership = TenantMembership::query()->where('user_id', $user->id)->sole();
    expect($membership->state->value)->toBe('active')
        ->and($membership->employee_id)->toBe($employee->id)
        ->and(app(AccessAssignmentService::class)->allows($membership, 'employee.profile.read', AccessScope::linkedEmployee($employee->id)))->toBeFalse()
        ->and(app(AccessAssignmentService::class)->allows($membership, 'customers.read', AccessScope::tenant()))->toBeFalse();
    $this->assertDatabaseMissing('access_assignments', ['membership_id' => $membership->id]);
    $credential = app(App\Services\MembershipContext\CredentialMembershipService::class)->issueToken($user, 'Employee onboarding')['token'];
    Auth::forgetGuards();
    $this->withToken($credential)->getJson('/v1/onboarding/steps')->assertForbidden();
    DB::transaction(fn () => app(AccessAssignmentRepository::class)->issue(
        $membership, null, AccessAssignmentInput::permission('onboarding.self.read', [AccessScope::linkedEmployee($employee->id)], $this->from, null), [],
    ));
    Auth::forgetGuards();
    $this->getJson('/v1/onboarding/steps')->assertOk()->assertJsonPath('data.employee_id', $employee->id);
});

it('rejects cross-Tenant records and duplicate Employee associations while ordinary registration remains available', function (): void {
    $otherTenant = Tenant::factory()->create();
    $foreign = Employee::withoutEvents(static function () use ($otherTenant): Employee {
        $employee = new Employee;
        $employee->forceFill([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $otherTenant->id,
            'employee_number' => 'FOREIGN-EMPLOYEE',
            'first_name' => 'Erika',
            'last_name' => 'Müller',
            'date_of_birth' => '1990-04-15',
            'contract_type' => 'part_time',
        ])->saveOrFail();

        return $employee;
    });
    $issue = function (string $email, ?string $employeeId) {
        Auth::forgetGuards();

        return $this->withToken($this->issuerToken)->postJson('/v1/invitations', [
            'email' => $email,
            ...($employeeId === null ? [] : ['employee_id' => $employeeId]),
            'grants' => [$this->grant],
        ]);
    };
    $register = function (GlobalIdentityOperation $operation, ?array $proof) {
        Auth::forgetGuards();

        return $this->withoutToken()->postJson("/v1/auth/invitations/{$operation->id}/register", [
            'token' => app(GlobalIdentityOperationService::class)->openToken($operation),
            'name' => 'New Colleague',
            'password' => 'Synthetic-invitation-registration-2026!',
            ...($proof === null ? [] : ['employee_proof' => $proof]),
        ]);
    };
    $issue('foreign-employee-invite@secpal.dev', $foreign->id)->assertForbidden();
    $this->assertDatabaseCount('tenant_invitations', 0);
    $issue('binding-winner@secpal.dev', $this->employee->id)->assertAccepted();
    $winner = GlobalIdentityOperation::query()->sole();
    $issue('binding-contender@secpal.dev', $this->employee->id)->assertAccepted();
    $contender = GlobalIdentityOperation::query()->whereKeyNot($winner->id)->sole();
    $register($winner, $this->proof)->assertNoContent();
    $register($contender, $this->proof)->assertConflict();
    expect($contender->fresh()->terminal_reason)->toBeNull()
        ->and(app(GlobalIdentityAccounts::class)->find('binding-contender@secpal.dev'))->toBeNull()
        ->and(TenantMembership::query()->where('employee_id', $this->employee->id)->count())->toBe(1);

    $email = 'ordinary-only-invite@secpal.dev';
    $issue($email, null)->assertAccepted();
    $ordinary = GlobalIdentityOperation::query()->whereNotIn('id', [$winner->id, $contender->id])->sole();
    $register($ordinary, null)->assertNoContent();
    $ordinaryAccount = app(GlobalIdentityAccounts::class)->find($email);
    expect($ordinaryAccount)->toBeInstanceOf(User::class)
        ->and(TenantMembership::query()->where('user_id', $ordinaryAccount->id)->sole()->employee_id)->toBeNull();
});
