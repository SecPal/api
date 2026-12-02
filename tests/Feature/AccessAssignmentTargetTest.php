<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Contracts\TenantMembershipGrantBasis;
use App\Contracts\WorkEndpointAuthority;
use App\Http\Routes\MembershipContextRoutes;
use App\Models\Activity;
use App\Models\Employee;
use App\Models\EmployeeDocument;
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
use App\Services\EmploymentSchema;
use App\Services\EmploymentService;
use App\Services\EstablishmentService;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Services\MembershipContext\MembershipContextSchema;
use App\Services\MembershipContext\MembershipContextService;
use App\Services\MembershipContext\MembershipPreference;
use App\Services\MembershipContext\MembershipRequestAuthorization;
use App\Services\MembershipContext\MembershipUnavailable;
use App\Services\MembershipContext\NativeMembershipAdoption;
use App\Services\MembershipContext\ProtectedWorkAuthorization;
use App\Services\PersonnelEvidence\PersonnelEvidenceSchema;
use App\Services\TenantMembershipSchema;
use App\Services\TenantMembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\ReviewedEmploymentEnd;

uses()->group('serial');

beforeEach(function (): void {
    $this->schema = 'access_assignment_'.bin2hex(random_bytes(8));
    $this->originalSearchPath = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$this->schema);
    config(['database.connections.pgsql.search_path' => $this->schema]);
    DB::purge();
    // Current identity transitions use the terminal event source on this partial schema.
    expect(migrateBeforeTenantActivation([
        database_path('migrations/2026_12_01_100000_create_global_identity_terminal_event_source.php'),
        database_path('migrations/2026_12_01_220000_create_native_credential_adoptions.php'),
    ]))->toBe(0)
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
    app(EmploymentSchema::class)->apply();
    app(TenantMembershipSchema::class)->apply();
    app(PersonnelEvidenceSchema::class)->apply();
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

it('stores only tenant-bound invitation plans before an operation is accepted', function (): void {
    app(App\Services\Invitations\TenantInvitationSchema::class)->apply();
    $invitation = [
        'id' => (string) Str::uuid7(),
        'tenant_id' => $this->tenant->id,
        'inviter_membership_id' => $this->membership->id,
        'grants' => json_encode([['permission' => 'employees.read']], JSON_THROW_ON_ERROR),
        'created_at' => $this->at,
        'expires_at' => $this->at->addDay(),
    ];
    DB::table('tenant_invitations')->insert($invitation);

    expect(DB::table('tenant_invitations')->where('id', $invitation['id'])->exists())->toBeTrue()
        ->and(DB::table('access_assignments')->exists())->toBeFalse()
        ->and(Schema::hasColumn('tenant_invitations', 'email'))->toBeFalse()
        ->and(Schema::hasColumn('tenant_invitations', 'token'))->toBeFalse();
    expect(fn () => DB::table('tenant_invitations')->where('id', $invitation['id'])->update([
        'grants' => json_encode([['permission' => 'employees.delete']], JSON_THROW_ON_ERROR),
    ]))->toThrow(QueryException::class, 'invitation approval is immutable');
    expect(fn () => DB::table('tenant_invitations')->insert([
        ...$invitation, 'id' => (string) Str::uuid7(), 'tenant_id' => $this->other->id,
    ]))->toThrow(QueryException::class, 'tenant_invitations_inviter_foreign');
});

it('rebuilds identity delivery constraints with migrate fresh in the same isolated schema', function (): void {
    expect(DB::scalar('SELECT current_schema()'))->toBe($this->schema);
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    expect(Schema::hasColumns('global_identity_operations', ['delivery_enqueued', 'delivery_recipient_email_version']))->toBeTrue()
        ->and(DB::scalar(<<<'SQL'
            SELECT count(*) FROM pg_trigger
            WHERE tgrelid = 'global_identity_operations'::regclass AND tgname = 'global_identity_attempt_recipient_binding'
            SQL))->toBe(1);
});

it('provisions a named tenant and one initial invitation only with the exact deployment approval', function (): void {
    $this->artisan('migrate:rollback', [
        '--force' => true,
        '--path' => ['database/migrations/2026_11_29_041800_add_invitation_delivery_state.php'],
    ])->assertSuccessful();
    expect(Schema::hasColumn('global_identity_operations', 'delivery_enqueued'))->toBeFalse()
        ->and(Schema::hasColumn('global_identity_operations', 'delivery_recipient_email_version'))->toBeFalse();
    expect(migrateBeforeTenantActivation())->toBe(0);
    app(App\Services\Invitations\TenantInvitationSchema::class)->apply();
    $approval = (string) Str::uuid7();
    $command = ['--approval' => $approval, '--name' => 'Initial Security Tenant'];
    $initial = Tenant::query()->count();

    $this->artisan('tenant:provision', $command)->assertFailed();
    expect(Tenant::query()->count())->toBe($initial);

    $plan = new App\Services\Invitations\TenantBootstrapPlan(
        $approval,
        'deployment-operator',
        'Initial Security Tenant',
        'initial@example.test',
        $this->at->addHour(),
        [AccessAssignmentInput::permission('memberships.invite', [AccessScope::tenant()], $this->at, null)],
    );
    $authority = new class($plan) implements App\Contracts\TenantBootstrapAuthority
    {
        public function __construct(private App\Services\Invitations\TenantBootstrapPlan $plan) {}

        public function approvedPlan(string $approvalId): App\Services\Invitations\TenantBootstrapPlan
        {
            return $this->plan;
        }
    };
    app()->instance(App\Contracts\TenantBootstrapAuthority::class, $authority);
    $this->artisan('tenant:provision', [...$command, '--name' => 'Different name'])->assertFailed();
    $dispatcher = app(Illuminate\Contracts\Bus\Dispatcher::class);
    $failingPublisher = Mockery::mock($dispatcher);
    $failingPublisher->shouldReceive('dispatch')->with(Mockery::type(App\Jobs\DeliverGlobalIdentityOperation::class))
        ->once()->andReturnUsing(static function (App\Jobs\DeliverGlobalIdentityOperation $job) use ($dispatcher): never {
            $dispatcher->dispatch($job->onConnection('database'));
            throw new RuntimeException('Synthetic interruption after queue insertion');
        });
    app()->instance(Illuminate\Contracts\Bus\Dispatcher::class, $failingPublisher);
    try {
        $this->artisan('tenant:provision', $command)->assertSuccessful();
    } finally {
        app()->instance(Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);
    }
    $this->artisan('tenant:provision', $command)->assertFailed();

    $tenant = Tenant::query()->where('name', $plan->name)->sole();
    $invitation = DB::table('tenant_invitations')->where('tenant_id', $tenant->id)->sole();
    expect(Tenant::query()->count())->toBe($initial + 1)
        ->and($tenant->key()->exists())->toBeTrue()
        ->and($invitation->bootstrap_approval_id)->toBe($approval)
        ->and($invitation->inviter_membership_id)->toBeNull()
        ->and(DB::table('tenant_memberships')->where('tenant_id', $tenant->id)->exists())->toBeFalse()
        ->and(DB::table('access_assignments')->where('tenant_id', $tenant->id)->exists())->toBeFalse()
        ->and(app(App\Services\GlobalIdentity\GlobalIdentityAccounts::class)->find('initial@example.test'))->toBeNull();
    $operation = App\Models\GlobalIdentityOperation::query()->findOrFail($invitation->id);
    expect($operation->recipient_enc)->not->toBeNull();
    expect(DB::table('jobs')->count())->toBe(0);
    $operations = app(App\Services\GlobalIdentity\GlobalIdentityOperationService::class);
    for ($index = 1; $index <= 100; $index++) {
        $id = '00000000-0000-4000-8000-'.sprintf('%012d', $index);
        $operations->create(new App\Services\GlobalIdentity\GlobalIdentityOperationContext(
            App\Services\GlobalIdentity\GlobalIdentityOperationType::Invitation, $id, null, null,
            invitationId: $id, tenantId: $tenant->id,
        ), $this->at->addHour(), 'queued@example.test');
        App\Jobs\DeliverGlobalIdentityOperation::dispatchInvitation($id);
    }
    $this->travel(6)->minutes();
    $this->artisan('identity:expire-operations', ['--dispatch-pending-invitations' => true])->assertSuccessful();
    $this->artisan('identity:expire-operations', ['--dispatch-pending-invitations' => true])->assertSuccessful();
    $jobs = DB::table('jobs')->pluck('payload');
    expect($jobs)->toHaveCount(101)
        ->and($jobs->filter(fn (string $payload): bool => str_contains($payload, $invitation->id)))->toHaveCount(1);
});

it('accepts a delegated invitation for a new external User with only the planned access', function (): void {
    app(App\Services\Invitations\TenantInvitationSchema::class)->apply();
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    $this->app->bind(
        App\Services\GlobalIdentity\GlobalIdentityOperationSubject::class,
        App\Services\Invitations\TenantInvitationOperationSubject::class,
    );
    Illuminate\Support\Facades\Queue::fake();
    $actor = $this->membership;
    $scope = AccessScope::establishment($this->branch);
    $ends = $this->at->addDays(2);
    $grants = [AccessAssignmentInput::permission('employees.read', [$scope], $this->at, $ends)];
    $recipient = 'external-invite@secpal.dev';
    $invitations = app(App\Services\Invitations\TenantInvitationService::class);
    accessFixtureAuthority($actor, ['memberships.invite'], AccessScope::tenant(), $this->at, null);

    expect(fn () => $invitations->delegate($actor, $recipient, $grants, $this->at->addHour()))->toThrow(AuthorizationException::class);
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $this->at, null);
    $invite = $invitations->delegate($actor, $recipient, $grants, $this->at->addHour());
    $accounts = app(App\Services\GlobalIdentity\GlobalIdentityAccounts::class);
    expect($accounts->find($recipient))->toBeNull();
    $operation = App\Models\GlobalIdentityOperation::query()->findOrFail($invite->id);
    $operations = app(App\Services\GlobalIdentity\GlobalIdentityOperationService::class);
    $token = $operations->openToken($operation);
    $claim = $operations->claim($invite->id, 'external-test-transport');
    expect($operations->commitDispatch($claim))->toBeTrue();
    $operations->recordResult($claim, new App\Services\GlobalIdentity\GlobalIdentityDeliveryResult(
        App\Services\GlobalIdentity\GlobalIdentityDeliveryOutcome::Accepted,
    ));
    expect($operation->refresh()->delivery_token_enc)->toBeNull()
        ->and($operation->recipient_enc)->not->toBeNull();
    $password = Illuminate\Support\Facades\Hash::make('synthetic-weak');
    $registration = new App\Services\Invitations\InvitationRegistration('External colleague', $password);
    expect($invitations->accept($invite->id, str_repeat('a', 43), null, $registration))->toBeFalse();
    Illuminate\Support\Facades\Http::assertNothingSent();

    app(TenantMembershipService::class)->change($actor->tenant_id, $this->user->id, static function (TenantMembership $member): void {
        DB::table('access_assignments')->where('membership_id', $member->id)->where('permission', 'employees.read')
            ->update(['revoked_at' => now()]);
    });
    expect($invitations->accept($invite->id, $token, null, $registration))->toBeFalse()
        ->and($accounts->find($recipient))->toBeNull()
        ->and($operation->fresh()->token_hash)->not->toBeNull();
    accessFixtureAuthority($actor, ['employees.read'], $scope, $this->at, null);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'concurrent-invitation-acceptance']);
    $contended = false;
    DB::listen(static function (QueryExecuted $query) use ($observer, $invite, &$contended): void {
        if ($contended || $query->connection === $observer || ! str_contains($query->sql, '"global_identity_operations"')
            || ! str_contains($query->sql, 'for update') || ! in_array($invite->id, $query->bindings, true)) {
            return;
        }
        $contended = true;
        expect(fn () => $observer->table('global_identity_operations')->where('id', $invite->id)->lock('for update nowait')->first())
            ->toThrow(QueryException::class, '55P03');
    });
    try {
        expect($invitations->accept($invite->id, $token, null, $registration))->toBeTrue()
            ->and($contended)->toBeTrue()
            ->and($invitations->accept($invite->id, $token, null, $registration))->toBeFalse();
    } finally {
        $observer->disconnect();
    }
    $user = $accounts->find($recipient);
    expect($user)->toBeInstanceOf(User::class)
        ->and(array_key_exists('tenant_id', $user->getAttributes()))->toBeFalse()
        ->and(Illuminate\Support\Facades\Hash::check($password, $user->password))->toBeTrue()
        ->and(Illuminate\Support\Facades\Hash::check('synthetic-weak', $user->password))->toBeFalse();
    $membership = app(TenantMembershipService::class)->reconcile($actor->tenant_id, $user->id);
    $access = app(AccessAssignmentService::class);
    expect($membership->employee_id)->toBeNull()
        ->and($access->allows($membership, 'employees.read', $scope))->toBeTrue()
        ->and($access->allows($membership, 'employees.read', AccessScope::tenant()))->toBeFalse()
        ->and($access->allows($membership, 'employee.profile.read', AccessScope::linkedEmployee($this->employee->id)))->toBeFalse();
    $this->travelTo($ends);
    expect(app(TenantMembershipService::class)->reconcile($actor->tenant_id, $user->id)->state->value)->toBe('ended');
});

it('keeps invitation HTTP responses neutral and binds acceptance to the actual authenticated account', function (): void {
    config(['app.frontend_url' => 'https://app.secpal.dev']);
    $limiter = Illuminate\Support\Facades\RateLimiter::limiter('tenant-invitations');
    expect($limiter)->not->toBeNull();
    app(App\Services\Invitations\TenantInvitationSchema::class)->apply();
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    app(MembershipContextSchema::class)->apply();
    $this->app->bind(
        App\Services\GlobalIdentity\GlobalIdentityOperationSubject::class,
        App\Services\Invitations\TenantInvitationOperationSubject::class,
    );
    Route::prefix('v1')->middleware('api')
        ->group(App\Http\Routes\TenantInvitationRoutes::register(...));
    Illuminate\Support\Facades\Queue::fake();
    $actor = $this->membership;
    $scope = AccessScope::tenant();
    accessFixtureAuthority($actor, [
        'memberships.invite', AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read',
    ], $scope, $this->at, null);
    $credentials = app(CredentialMembershipService::class);
    $issuer = $credentials->issueToken($this->user, 'issuer')['token'];
    $recipient = $credentials->issueToken($this->secondUser, 'recipient')['token'];
    $grant = [
        'right' => ['kind' => 'permission', 'name' => 'employees.read'],
        'scopes' => [['kind' => 'tenant']],
        'valid_from' => $this->at->addSecond()->format('Y-m-d\TH:i:s\Z'),
        'valid_until' => null,
    ];
    for ($attempt = 0; $attempt < 5; $attempt++) {
        Auth::forgetGuards();
        $this->withToken($recipient)->postJson('/v1/invitations', ['email' => $this->secondUser->emailForDisplay(), 'grants' => [$grant]])
            ->assertForbidden();
    }
    Auth::forgetGuards();
    $this->withToken($issuer)->postJson('/v1/invitations', ['email' => $this->secondUser->emailForDisplay(), 'grants' => [$grant]])
        ->assertAccepted()->assertExactJson(['message' => 'Request accepted.']);
    Auth::forgetGuards();
    $this->withToken($issuer)->postJson('/v1/invitations', ['email' => 'unregistered-invitation@secpal.dev', 'grants' => [$grant]])
        ->assertAccepted()->assertExactJson(['message' => 'Request accepted.']);
    $revokedId = App\Models\GlobalIdentityOperation::query()->whereNull('user_id')->sole()->id;
    $revokedSource = App\Models\GlobalIdentityOperation::query()->findOrFail($revokedId);
    $revokedToken = app(App\Services\GlobalIdentity\GlobalIdentityOperationService::class)->openToken($revokedSource);
    Auth::forgetGuards();
    app(App\Services\Invitations\TenantInvitationService::class)->revoke($actor, $revokedId);
    expect(app(App\Services\Invitations\TenantInvitationService::class)->accept($revokedId, $revokedToken, null, null))->toBeFalse()
        ->and($revokedSource->fresh()->terminal_reason)->toBe('revoked');

    $operation = App\Models\GlobalIdentityOperation::query()->where('user_id', $this->secondUser->id)->sole();
    expect($operation->recipient_enc)->toBeNull();
    $token = app(App\Services\GlobalIdentity\GlobalIdentityOperationService::class)->openToken($operation);
    $address = App\Services\GlobalIdentity\GlobalEmailAddress::parse($this->secondUser->emailForDisplay())->transport();
    $transport = Mockery::mock(App\Services\GlobalIdentity\GlobalIdentityDeliveryTransport::class);
    $transport->shouldReceive('identity')->andReturn('isolated-invitation-transport');
    $transport->shouldReceive('acceptsV1Key')->andReturnFalse();
    $transport->shouldReceive('send')->once()->withArgs(static function (string $recipient, string $message, ?string $key) use ($address, $operation, $token): bool {
        expect(DB::transactionLevel())->toBe(0)
            ->and($recipient)->toBe($address)
            ->and($message)->toContain('https://app.secpal.dev/invitations/accept#operationId='.$operation->id.'&token='.$token)
            ->and($key)->toBeNull();

        return true;
    })->andReturn(new App\Services\GlobalIdentity\GlobalIdentityDeliveryResult(App\Services\GlobalIdentity\GlobalIdentityDeliveryOutcome::Accepted));
    app()->instance(App\Services\GlobalIdentity\GlobalIdentityDeliveryTransport::class, $transport);
    (new App\Jobs\DeliverGlobalIdentityOperation($operation->id))->handle(app(App\Services\GlobalIdentity\GlobalIdentityDeliveryWorker::class));
    expect($operation->refresh()->delivery_state->value)->toBe('delivered')->and($operation->delivery_token_enc)->toBeNull();

    $path = '/v1/auth/invitations/'.$operation->id.'/accept';
    Auth::forgetGuards();
    $this->withToken($recipient)->postJson($path.'?token='.rawurlencode($token))->assertUnprocessable();
    Auth::forgetGuards();
    $watchWrongAccount = true;
    $boundAccountLocked = false;
    $recipientFence = 'global-identity-operation:'.$this->secondUser->id;
    DB::listen(static function (QueryExecuted $query) use ($recipientFence, &$watchWrongAccount, &$boundAccountLocked): void {
        if ($watchWrongAccount && in_array($recipientFence, $query->bindings, true)) {
            $boundAccountLocked = true;
        }
    });
    $this->withToken($issuer)->postJson($path, ['token' => $token])
        ->assertConflict()->assertExactJson(['message' => 'This operation is unavailable.', 'code' => 'IDENTITY_OPERATION_UNAVAILABLE']);
    $watchWrongAccount = false;
    expect($boundAccountLocked)->toBeFalse();
    Auth::forgetGuards();
    $this->withToken($recipient)->postJson($path, ['token' => $token])->assertNoContent();
    Auth::forgetGuards();
    $this->withToken($recipient)->postJson($path, ['token' => $token])
        ->assertConflict()->assertExactJson(['message' => 'This operation is unavailable.', 'code' => 'IDENTITY_OPERATION_UNAVAILABLE']);
    expect(DB::table('access_assignments')->where('membership_id', $this->recipient->id)->count())->toBe(1);

    DB::table('global_identity_working_keys')->where('purpose',
        App\Services\GlobalIdentity\GlobalIdentityWorkingKeyPurpose::InvitationAddressEncryption->value)
        ->update(['state' => App\Models\GlobalIdentityWorkingKey::DECRYPT_ONLY]);
    $invitationCount = DB::table('tenant_invitations')->count();
    foreach ([$this->secondUser->emailForDisplay(), 'invitation-key-unavailable@secpal.dev'] as $address) {
        Auth::forgetGuards();
        $this->withToken($issuer)->postJson('/v1/invitations', ['email' => $address, 'grants' => [$grant]])
            ->assertStatus(500)->assertExactJson(['message' => 'Unable to process request.']);
    }
    expect(DB::table('tenant_invitations')->count())->toBe($invitationCount);
});

it('reissues only current invitation authority through the incident transaction', function (string $scenario): void {
    app(App\Services\Invitations\TenantInvitationSchema::class)->apply();
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    $this->app->bind(
        App\Services\GlobalIdentity\GlobalIdentityOperationSubject::class,
        App\Services\Invitations\TenantInvitationOperationSubject::class,
    );
    Illuminate\Support\Facades\Queue::fake();
    $actor = $this->membership;
    $scope = AccessScope::tenant();
    accessFixtureAuthority($actor, [
        'memberships.invite', AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read',
    ], $scope, $this->at, null);
    $invitations = app(App\Services\Invitations\TenantInvitationService::class);
    $address = 'invite-reissue@secpal.dev';
    $invite = $invitations->delegate($actor, $address, [
        AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null),
    ], $this->at->addHour());
    $operations = app(App\Services\GlobalIdentity\GlobalIdentityOperationService::class);
    $old = App\Models\GlobalIdentityOperation::query()->findOrFail($invite->id);
    $oldToken = $operations->openToken($old);
    $registry = app(App\Services\GlobalIdentity\GlobalIdentityWorkingKeyRegistry::class);
    $purpose = App\Services\GlobalIdentity\GlobalIdentityWorkingKeyPurpose::OperationDeliverySecret;
    $from = $registry->activeReference($purpose);
    $to = new App\Services\GlobalIdentity\GlobalIdentityKeyReference($from->id, $from->version + 1);
    $incident = (string) Str::uuid7();
    $plan = new App\Services\GlobalIdentity\GlobalIdentityRotationPlan(
        $incident, App\Services\GlobalIdentity\GlobalIdentityRotationKind::DeliveryCompromise, $from, $to, $purpose, [$invite->id],
    );
    $authority = Mockery::mock(App\Contracts\GlobalIdentityRotationAuthority::class);
    $authority->shouldReceive('approvedPlan')->with($incident, Mockery::type('string'))->andReturn($plan);
    app()->instance(App\Contracts\GlobalIdentityRotationAuthority::class, $authority);
    $rotation = app(App\Services\GlobalIdentity\GlobalIdentityRotationCoordinator::class);

    expect($rotation->execute($incident, 'start', 10)['phase'])->toBe('revoke');
    if ($scenario === 'approved') {
        expect($invitations->accept($invite->id, $oldToken, null,
            new App\Services\Invitations\InvitationRegistration('Blocked proof', 'Synthetic-Blocked-Password-245!')))->toBeFalse();
        Illuminate\Support\Facades\Http::assertNothingSent();
    }
    expect($rotation->execute($incident, 'advance', 10)['phase'])->toBe('activate')
        ->and($old->refresh()->recipient_enc)->toBeNull();
    $checkpoint = DB::table(App\Models\GlobalIdentityOperation::REISSUES_TABLE)->where('operation_id', $invite->id)->sole();
    $addressPurpose = App\Services\GlobalIdentity\GlobalIdentityWorkingKeyPurpose::InvitationAddressEncryption;
    $addressKey = new App\Services\GlobalIdentity\GlobalIdentityWorkingKeyContext($addressPurpose, $registry->activeReference($addressPurpose));
    $references = app(App\Services\GlobalIdentity\GlobalIdentityKeyReferences::class);
    expect($checkpoint->recipient_enc)->toBeString()->not->toContain($address)
        ->and($references->hasLiveReference($addressKey))->toBeTrue();
    if ($scenario === 'revoked') {
        $invitations->revoke($actor, $invite->id);
        expect(DB::table(App\Models\GlobalIdentityOperation::REISSUES_TABLE)->where('operation_id', $invite->id)->exists())->toBeFalse()
            ->and($references->hasLiveReference($addressKey))->toBeFalse();
    }
    if ($scenario === 'expired') {
        $this->travelTo($this->at->addHour());
        $this->artisan('identity:expire-operations')->assertSuccessful();
        expect(DB::table(App\Models\GlobalIdentityOperation::REISSUES_TABLE)->where('operation_id', $invite->id)->exists())->toBeFalse()
            ->and($references->hasLiveReference($addressKey))->toBeFalse();
    }
    if ($scenario === 'lost delegation') {
        app(TenantMembershipService::class)->change($actor->tenant_id, $this->user->id, static function (TenantMembership $member): void {
            DB::table('access_assignments')->where('membership_id', $member->id)->where('permission', 'employees.read')
                ->update(['revoked_at' => now()]);
        });
    }
    expect($rotation->execute($incident, 'advance', 10)['phase'])->toBe('replace')
        ->and($rotation->execute($incident, 'advance', 10)['phase'])->toBe('verify')
        ->and($invitations->accept($invite->id, $oldToken, null, null))->toBeFalse();
    $replacements = App\Models\GlobalIdentityOperation::query()->where('incident_id', $incident);
    if (in_array($scenario, ['revoked', 'expired', 'lost delegation'], true)) {
        expect($replacements->exists())->toBeFalse();

        return;
    }
    $new = $replacements->sole();
    expect($new->tenant_id)->toBe($actor->tenant_id)
        ->and($operations->openRecipient($new)?->original())->toBe($address);
    $newToken = $operations->openToken($new);
    if ($scenario === 'revoked after replacement') {
        $invitations->revoke($actor, $invite->id);
        expect($new->fresh()->terminal_reason)->toBe('revoked')
            ->and($invitations->accept($new->id, $newToken, null, null))->toBeFalse();

        return;
    }
    expect($newToken)->not->toBe($oldToken)
        ->and($invitations->accept($new->id, $newToken, null,
            new App\Services\Invitations\InvitationRegistration('Reissued invite', 'Synthetic-Reissued-Password-283!')))->toBeTrue();
})->with([
    'approved replacement' => 'approved',
    'revoked during the incident' => 'revoked',
    'expired during the incident' => 'expired',
    'delegation removed before replacement' => 'lost delegation',
    'original handle revoked after replacement' => 'revoked after replacement',
]);

it('binds a known invitee delivery attempt to the same live email version', function (bool $replay): void {
    app(App\Services\Invitations\TenantInvitationSchema::class)->apply();
    $this->app->bind(
        App\Services\GlobalIdentity\GlobalIdentityOperationSubject::class,
        App\Services\Invitations\TenantInvitationOperationSubject::class,
    );
    Illuminate\Support\Facades\Queue::fake();
    $scope = AccessScope::tenant();
    accessFixtureAuthority($this->membership, [
        'memberships.invite', AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read',
    ], $scope, $this->at, null);
    $invite = app(App\Services\Invitations\TenantInvitationService::class)->delegate($this->membership, $this->secondUser->emailForDisplay(), [
        AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null),
    ], $this->at->addHour());
    $operations = app(App\Services\GlobalIdentity\GlobalIdentityOperationService::class);
    $claim = $operations->claim($invite->id, 'invitation-recipient-proof');
    expect($claim)->not->toBeNull();
    expect(fn () => DB::table('global_identity_operations')->where('id', $invite->id)->update([
        'delivery_recipient_email_version' => $claim->delivery_recipient_email_version + 1,
    ]))->toThrow(QueryException::class, 'Global identity attempt recipient is immutable');
    if ($replay) {
        expect($operations->commitDispatch($claim, usesIdempotencyKey: true))->toBeTrue();
        $operations->recordResult($claim, new App\Services\GlobalIdentity\GlobalIdentityDeliveryResult(
            App\Services\GlobalIdentity\GlobalIdentityDeliveryOutcome::Unknown,
        ));
    }
    app(App\Services\GlobalIdentity\IdentityLifecycle::class)->replaceProvenAddress($this->secondUser, 'invitee-new-address@secpal.dev');
    if ($replay) {
        $unknown = $operations->forReconciliation($invite->id);
        expect($unknown)->not->toBeNull()
            ->and($operations->claimReplay($unknown, new App\Services\GlobalIdentity\GlobalIdentityDeliveryResult(
                App\Services\GlobalIdentity\GlobalIdentityDeliveryOutcome::Absent,
            )))->toBeNull()
            ->and($claim->fresh()->terminal_reason)->toBe('superseded');
    } else {
        expect($operations->commitDispatch($claim))->toBeFalse()
            ->and($claim->fresh()->delivery_state->value)->toBe('retryable_failed')
            ->and($claim->fresh()->delivery_enqueued)->toBeFalse();
        $this->travel(2)->minutes();
        $this->artisan('identity:expire-operations', ['--dispatch-pending-invitations' => true])->assertSuccessful();
        Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\DeliverGlobalIdentityOperation::class, 2);
        $fresh = $operations->claim($invite->id, 'invitation-recipient-proof');
        expect($fresh)->not->toBeNull()->and($operations->commitDispatch($fresh))->toBeTrue();
    }
})->with(['before the original transport commitment' => false, 'before an idempotent replay' => true]);

it('revokes the ended credential context and deletes the global User only after the last Tenant basis', function (string $ending): void {
    app(MembershipContextSchema::class)->apply();
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    $memberships = app(TenantMembershipService::class);
    $user = $this->user;
    $first = $this->membership;
    $later = $memberships->link($this->other->id, $user->id, null);
    $earlierEnd = $this->at->addHour();
    $laterEnd = $this->at->addHours(2);
    accessFixtureAuthority($first, ['employees.read'], AccessScope::tenant(), $this->at, $earlierEnd);
    accessFixtureAuthority($later, ['employees.read'], AccessScope::tenant(), $this->at, $laterEnd);
    expect($memberships->reconcile($first->tenant_id, $user->id)->state->value)->toBe('active')
        ->and($memberships->reconcile($later->tenant_id, $user->id)->state->value)->toBe('active');

    $credentials = app(App\Repositories\CredentialMembershipRepository::class);
    $firstToken = $user->issueApiToken('first-basis')->accessToken;
    $laterToken = $user->issueApiToken('later-basis')->accessToken;
    $credentials->bindToken($firstToken, $first->id);
    $credentials->bindToken($laterToken, $later->id);
    $firstSession = Str::random(40);
    $laterSession = Str::random(40);
    foreach ([$firstSession => $first->id, $laterSession => $later->id] as $session => $membership) {
        DB::table('sessions')->insert([
            'id' => $session, 'user_id' => $user->id, 'payload' => 'synthetic-session', 'last_activity' => now()->timestamp,
        ]);
        $credentials->bindSession($session, $user->id, $membership);
    }

    $this->travelTo($earlierEnd);
    $memberships->reconcileDue();
    expect($first->fresh()->state->value)->toBe('ended')
        ->and($later->fresh()->state->value)->toBe('active')
        ->and(User::query()->whereKey($user->id)->exists())->toBeTrue()
        ->and(DB::table('sessions')->where('id', $firstSession)->value('membership_generation'))->toBeNull()
        ->and($firstToken->fresh()->getAttribute('membership_generation'))->toBeNull()
        ->and(DB::table('sessions')->where('id', $laterSession)->value('membership_id'))->toBe($later->id)
        ->and($credentials->tokenBinding($laterToken->fresh())['membership_id'])->toBe($later->id);

    if ($ending === 'revocation') {
        $memberships->change($later->tenant_id, $user->id, static function (TenantMembership $current): void {
            DB::table('access_assignments')->where('membership_id', $current->id)->update(['revoked_at' => now()]);
        });
    } else {
        $this->travelTo($laterEnd);
        if ($ending === 'read before timer') {
            expect($memberships->reconcile($later->tenant_id, $user->id)->state->value)->toBe('ended');
        }
        $this->artisan('tenant:reconcile-memberships')->assertSuccessful();
    }
    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and($first->fresh()->user_id)->toBeNull()
        ->and($later->fresh()->user_id)->toBeNull()
        ->and($user->tokens()->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();
})->with(['timer expiry', 'read before timer', 'revocation']);

it('retains the personnel record and rejects a stale MFA write after account teardown', function (): void {
    $user = $this->user;
    $employee = $this->employee;
    $member = $this->membership;
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    $memberships = app(TenantMembershipService::class);
    $memberships->link($member->tenant_id, $user->id, $employee->id);
    $memberships->change($member->tenant_id, $user->id, static function (TenantMembership $current): void {
        DB::table('access_assignments')->where('membership_id', $current->id)->update(['revoked_at' => now()]);
    });

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and($member->fresh()->employee_id)->toBe($employee->id)
        ->and(Employee::query()->whereKey($employee->id)->exists())->toBeTrue();
    expect(fn () => $user->createTwoFactorAuth())->toThrow(QueryException::class, '23503');
    expect($user->twoFactorAuth()->exists())->toBeFalse()
        ->and(Schema::hasColumn('employees', 'user_id'))->toBeFalse();
});

it('rolls back all credentials and delivery state before retrying teardown with personnel history intact', function (): void {
    app(MembershipContextSchema::class)->apply();
    app(App\Services\Invitations\TenantInvitationSchema::class)->apply();
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    Illuminate\Support\Facades\Queue::fake([App\Jobs\DeliverGlobalIdentityOperation::class]);
    $user = $this->user;
    $member = $this->membership;
    $employee = $this->employee;
    $scope = AccessScope::tenant();
    $memberships = app(TenantMembershipService::class);
    $grant = accessFixtureAssignment($member, 'employees.read', $this->at, null);
    accessFixtureTarget($member, $grant, $scope);
    $memberships->link($member->tenant_id, $user->id, $employee->id);
    $document = EmployeeDocument::factory()->contract()->create(['employee_id' => $employee->id, 'uploaded_by' => $user->id]);
    $employment = app(EmploymentService::class);
    $period = $employment->start($member->tenant_id, $employee->id, $this->at->subDay(), null, $document->id, ['contract_type' => 'full_time']);
    ReviewedEmploymentEnd::prepare($period, $this->at)();
    $user->createTwoFactorAuth();
    $passkey = App\Models\PasskeyCredential::factory()->create(['user_id' => $user->id]);
    $token = $user->issueApiToken('rollback-identity')->accessToken;
    foreach ([$this->tenant->id, $this->other->id] as $tenantId) {
        App\Models\PushDeviceRegistration::query()->create([
            'tenant_id' => $tenantId, 'user_id' => $user->id, 'installation_id' => (string) Str::uuid7(),
            'platform' => 'android', 'provider' => 'fcm', 'device_name' => 'Synthetic personal device',
            'push_token_plain' => 'synthetic-push-registration-'.Str::random(32), 'last_lifecycle_event' => 'registered',
            'package_name' => 'app.secpal', 'bootstrap_version' => 'v1', 'schema_version' => 4, 'push_metadata_revision' => 3,
        ]);
    }
    $devices = App\Models\PushDeviceRegistration::query()->where('user_id', $user->id);

    $issuer = $this->recipient;
    accessFixtureAuthority($issuer, ['memberships.invite', AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $this->at, null);
    $invitation = app(App\Services\Invitations\TenantInvitationService::class)->delegate($issuer, $user->emailForDisplay(), [
        AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null),
    ], $this->at->addHour());
    $identity = app(App\Services\GlobalIdentity\IdentityLifecycle::class);
    $identity->request($user, App\Services\GlobalIdentity\GlobalIdentityOperationType::PasswordReset);
    $identity->request($user, App\Services\GlobalIdentity\GlobalIdentityOperationType::PendingEmailChange, 'future-address@example.test');
    $operations = App\Models\GlobalIdentityOperation::query()->where('user_id', $user->id);
    $reservations = DB::table(App\Services\GlobalIdentity\GlobalEmailSchema::RESERVATIONS)
        ->whereIn('operation_id', $operations->pluck('id'));
    expect($operations->count())->toBe(3)->and($reservations->exists())->toBeTrue();

    $revoke = fn () => $memberships->change($member->tenant_id, $user->id, static function () use ($grant): void {
        DB::table('access_assignments')->where('id', $grant)->update(['revoked_at' => now()]);
    });
    Illuminate\Support\Facades\Log::spy();
    expect(fn () => DB::transaction(function () use ($revoke, $user): void {
        $revoke();
        expect(User::query()->whereKey($user->id)->exists())->toBeFalse();
        throw new RuntimeException('Synthetic teardown rollback');
    }))->toThrow(RuntimeException::class, 'Synthetic teardown rollback');
    expect(User::query()->whereKey($user->id)->exists())->toBeTrue()
        ->and($user->twoFactorAuth()->exists())->toBeTrue()
        ->and($devices->count())->toBe(2)
        ->and($passkey->fresh())->not->toBeNull()
        ->and($token->fresh())->not->toBeNull()
        ->and((clone $operations)->whereNotNull('token_hash')->count())->toBe(3)
        ->and($reservations->exists())->toBeTrue();
    Illuminate\Support\Facades\Log::shouldNotHaveReceived('info', ['Global identity deleted after last membership basis.', ['user_id' => $user->id]]);

    $revoke();
    $memberships->reconcileDue();
    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and($user->twoFactorAuth()->exists())->toBeFalse()
        ->and($devices->exists())->toBeFalse()
        ->and($passkey->fresh())->toBeNull()
        ->and($token->fresh())->toBeNull()
        ->and((clone $operations)->where('delivery_state', 'terminal')->whereNull('token_hash')->whereNull('delivery_token_enc')->whereNull('recipient_enc')->count())->toBe(3)
        ->and($reservations->exists())->toBeFalse()
        ->and($invitation->fresh()->intended_user_id)->toBeNull()
        ->and($invitation->fresh()->bound_to_user)->toBeTrue()
        ->and($document->fresh()->uploaded_by)->toBeNull()
        ->and($member->fresh()->employee_id)->toBe($employee->id)
        ->and($employment->endHistory($member->tenant_id, $period->id))->toHaveCount(1);
    Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with('Global identity deleted after last membership basis.', ['user_id' => $user->id])->once();
});

it('honors a basis committed by a separate session and fences recreation during teardown', function (): void {
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    $memberships = app(TenantMembershipService::class);
    $access = app(AccessAssignmentService::class);
    $user = $this->user;
    $ended = $this->membership;
    $otherTenant = $this->other->id;
    $next = $memberships->link($otherTenant, $user->id, null);
    $issuer = $memberships->link($otherTenant, $this->secondUser->id, null);
    $scope = AccessScope::tenant();
    $end = $this->at->addHour();
    accessFixtureAuthority($ended, ['employees.read'], $scope, $this->at, $end);
    accessFixtureAuthority($issuer, ['employees.read', AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, AccessPermissionCatalog::REVOKE],
        $scope, $this->at, null);
    $memberships->reconcile($ended->tenant_id, $user->id);
    $this->travelTo($end);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'lifecycle-competing-basis']);
    $commitments = null;
    $checking = false;
    $fenceHeld = false;
    $grant = fn () => $access->grant($issuer, $next, AccessAssignmentInput::permission('employees.read', [$scope], $end->addDay(), null));
    DB::listen(static function (QueryExecuted $query) use ($observer, $user, $grant, &$checking, &$commitments, &$fenceHeld): void {
        if ($query->connection === $observer) {
            return;
        }
        if (! $checking && str_contains($query->sql, '"tenant_memberships"') && str_contains($query->sql, '"basis_dirty" =')
            && str_starts_with($query->sql, 'select')) {
            $checking = true;
            $original = DB::getDefaultConnection();
            DB::setDefaultConnection($observer->getName());
            try {
                $commitments = $grant();
            } finally {
                DB::setDefaultConnection($original);
            }
        }
        if (str_starts_with($query->sql, 'delete from "users"') && in_array($user->id, $query->bindings, true)) {
            $fenceHeld = $observer->scalar('SELECT NOT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [
                'global-identity-operation:'.$user->id,
            ]) === true;
        }
    });
    try {
        $memberships->reconcileDue();
        expect($commitments)->not->toBeNull()
            ->and($ended->fresh()->state->value)->toBe('ended')
            ->and($next->fresh()->state->value)->toBe('planned')
            ->and(User::query()->whereKey($user->id)->exists())->toBeTrue();
        expect($access->revoke($issuer, $next, $commitments->id))->toBeTrue()
            ->and($fenceHeld)->toBeTrue()
            ->and(User::query()->whereKey($user->id)->exists())->toBeFalse()
            ->and($grant)->toThrow(AuthorizationException::class);
    } finally {
        $observer->disconnect();
    }
});

it('retains a suspended account for agreed future rehire, then removes it after the final employment ends', function (): void {
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    $user = $this->user;
    $employee = $this->employee;
    $memberships = app(TenantMembershipService::class);
    $membership = $memberships->link($employee->tenant_id, $user->id, $employee->id);
    $evidence = EmployeeDocument::factory()->contract()->create(['employee_id' => $employee->id, 'uploaded_by' => null]);
    $employment = app(EmploymentService::class);
    $terms = ['contract_type' => 'full_time'];
    $firstEnd = $this->at->addDay();
    $rehire = $this->at->addWeek();
    $rehireEnd = $rehire->addDay();
    $first = $employment->start($employee->tenant_id, $employee->id, $this->at, null, $evidence->id, $terms);
    ReviewedEmploymentEnd::prepare($first, $firstEnd)();
    $qualifiedFuture = $employment->start($employee->tenant_id, $employee->id, $rehire, $rehireEnd, $evidence->id, $terms);
    ReviewedEmploymentEnd::prepare($qualifiedFuture, $rehireEnd)();
    $this->travelTo($firstEnd);
    expect($memberships->setSuspended($employee->tenant_id, $user->id, true)->state->value)->toBe('suspended')
        ->and(User::query()->whereKey($user->id)->exists())->toBeTrue()
        ->and($memberships->setSuspended($employee->tenant_id, $user->id, false)->state->value)->toBe('planned');
    $memberships->setSuspended($employee->tenant_id, $user->id, true);
    $this->travelTo($rehireEnd);
    $memberships->reconcileDue();
    expect($membership->fresh()->state->value)->toBe('ended')
        ->and($membership->fresh()->user_id)->toBeNull()
        ->and(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and($first->fresh()->valid_until?->equalTo($firstEnd))->toBeTrue()
        ->and($qualifiedFuture->fresh()->valid_until?->equalTo($rehireEnd))->toBeTrue();
});

it('retires the account after a role loses its last effective permission despite an unscoped assignment', function (): void {
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    $actor = $this->membership;
    $recipient = $this->recipient;
    $role = (string) Str::uuid7();
    $scope = AccessScope::tenant();
    DB::table('access_roles')->insert(['id' => $role, 'tenant_id' => $actor->tenant_id, 'name' => 'Synthetic lifecycle role']);
    DB::table('access_role_permissions')->insert(['role_id' => $role, 'tenant_id' => $actor->tenant_id, 'permission' => 'employees.read']);
    accessFixtureAuthority($actor, ['employees.read', AccessPermissionCatalog::ASSIGN_ROLE, AccessPermissionCatalog::ASSIGN_SCOPE],
        $scope, $this->at, null);
    $unscoped = accessFixtureAssignment($recipient, 'employees.read', $this->at, null);
    $userId = $recipient->user_id;
    $assigned = app(AccessAssignmentService::class)->grant($actor, $recipient, AccessAssignmentInput::role($role, [$scope], $this->at, null));
    expect($recipient->fresh()->state->value)->toBe('active');

    DB::table('access_role_permissions')->where('role_id', $role)->delete();
    app(TenantMembershipService::class)->reconcileDue();
    expect($recipient->fresh()->state->value)->toBe('ended')
        ->and($recipient->fresh()->user_id)->toBeNull()
        ->and(User::query()->whereKey($userId)->exists())->toBeFalse()
        ->and($assigned->fresh())->not->toBeNull()
        ->and(DB::table('access_assignments')->where('id', $unscoped)->exists())->toBeTrue();
});

it('preserves the User when only staged membership links have ended before the cutover', function (): void {
    $member = $this->membership;
    $expires = $this->at->addHour();
    accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, $expires);
    $memberships = app(TenantMembershipService::class);
    $memberships->reconcile($member->tenant_id, $this->user->id);
    $this->travelTo($expires);
    $memberships->reconcileDue();

    expect($member->fresh()->state->value)->toBe('ended')
        ->and(User::query()->whereKey($this->user->id)->exists())->toBeTrue();
});

it('audits self-revocation and keeps a repeated last-assignment revocation neutral', function (bool $self): void {
    app(App\Services\MembershipContext\FunctionalUserSchema::class)->apply();
    $recipient = $this->recipient;
    $actor = $self ? $recipient : $this->membership;
    $scope = AccessScope::tenant();
    if (! $self) {
        accessFixtureAuthority($actor, [AccessPermissionCatalog::REVOKE], $scope, $this->at, null);
    }
    $assignment = accessFixtureAssignment($recipient, AccessPermissionCatalog::REVOKE, $this->at, null);
    accessFixtureTarget($recipient, $assignment, $scope);
    $savedActorId = $actor->user_id;
    $access = app(AccessAssignmentService::class);
    expect($access->revoke($actor, $recipient, $assignment))->toBeTrue()
        ->and($recipient->fresh()->user_id)->toBeNull();
    if (! $self) {
        expect($access->revoke($actor, $recipient, $assignment))->toBeFalse()
            ->and($access->revoke($actor, $recipient->fresh(), $assignment))->toBeFalse();
    }
    $audit = DB::table('activity_log')->where('subject_id', $assignment)->where('event', 'access_assignment.revoked')->sole();
    expect($audit->causer_id)->toBe($savedActorId);
})->with(['self-revocation' => true, 'authorized repeat by another member' => false]);

it('rejects stale enrollment without leaving orphaned MFA before cutover', function (): void {
    $user = $this->user;
    $user->deleteOrFail();
    expect(fn () => app(App\Services\MfaService::class)->prepareEnrollment($user))->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect($user->twoFactorAuth()->exists())->toBeFalse();
});

it('holds the deletion fence before writing MFA on the active baseline', function (): void {
    $user = $this->user;
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'mfa-enrollment-fence']);
    $fenceHeld = null;
    DB::listen(static function (QueryExecuted $query) use ($observer, $user, &$fenceHeld): void {
        if ($query->connection !== $observer && str_starts_with($query->sql, 'insert into "two_factor_authentications"')) {
            $fenceHeld = $observer->scalar('SELECT NOT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [
                'global-identity-operation:'.$user->id,
            ]);
        }
    });
    try {
        app(App\Services\MfaService::class)->prepareEnrollment($user);
        expect($fenceHeld)->toBeTrue()->and($user->hasPendingTwoFactorEnrollment())->toBeTrue();
    } finally {
        $observer->disconnect();
    }
});

it('denies MFA enrollment from authentication predating a committed credential change', function (): void {
    $user = $this->user;
    $current = User::query()->findOrFail($user->id);
    $current->forceFill(['password' => Illuminate\Support\Facades\Hash::make('Synthetic-Changed-Password-247!')])->saveOrFail();

    expect(fn () => app(App\Services\MfaService::class)->prepareEnrollment($user))->toThrow(AuthenticationException::class)
        ->and($current->twoFactorAuth()->exists())->toBeFalse();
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
    $untrusted = (string) Str::uuid7();
    request()->merge(['establishment_id' => $untrusted, 'tenant_id' => $this->other->id]);
    $assignment = app(AccessAssignmentService::class)->grant($actor, $this->recipient,
        AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null));
    $audit = Activity::query()->where('subject_id', $assignment->id)->sole();
    expect($audit->tenant_id)->toBe($actor->tenant_id)
        ->and($audit->properties->all())->not->toHaveKey(Activity::ESTABLISHMENT_SCOPE_PROPERTY);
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

it('chooses a sign-in membership from current grants and only resumes a selectable prior context', function (): void {
    $service = app(MembershipContextService::class);
    $actor = $this->user->id;
    $current = $this->membership;
    $tenantScope = AccessScope::tenant();
    $memberships = app(TenantMembershipService::class);
    $second = $memberships->link($this->other->id, $actor, null);
    $foreign = $this->recipient;
    accessFixtureAuthority($foreign, ['employees.read'], $tenantScope, $this->at, null);
    accessFixtureAuthority($second, ['employees.read'], $tenantScope, $this->at->addDay(), null);

    $globalOnly = $service->signIn($actor, MembershipPreference::ResumeLast, static fn (): string => $foreign->id);
    expect($globalOnly->selectedId)->toBeNull()
        ->and($globalOnly->wire()['memberships'])->toHaveCount(1)
        ->and($globalOnly->wire()['memberships'][0])->toMatchArray([
            'membership_id' => $second->id, 'status' => 'planned', 'selected' => false,
        ]);

    accessFixtureAuthority($current, ['employees.read'], $tenantScope, $this->at, null);
    $single = $service->signIn($actor, MembershipPreference::Ask);
    expect($single->selectedId)->toBe($current->id)
        ->and($single->wire()['memberships'])->toHaveCount(2);

    $this->travelTo($this->at->addDay());
    expect($service->signIn($actor, MembershipPreference::Ask, static fn (): string => $second->id)->selectedId)->toBeNull()
        ->and($service->signIn($actor, MembershipPreference::ResumeLast, static fn (): string => $second->id)->selectedId)->toBe($second->id)
        ->and($service->signIn($actor, MembershipPreference::ResumeLast, static fn (): string => $foreign->id)->selectedId)->toBeNull();

    $memberships->setSuspended($this->other->id, $actor, true);
    $afterSuspension = $service->signIn($actor, MembershipPreference::ResumeLast, static fn (): string => $second->id);
    expect($afterSuspension->selectedId)->toBe($current->id)
        ->and($afterSuspension->wire()['memberships'])->toHaveCount(1);
});

it('requires all present User, resource, endpoint and policy authorities on protected Work', function (): void {
    app(MembershipContextSchema::class)->apply();
    $member = $this->membership;
    $scope = AccessScope::establishment($this->branch);
    $wrongScope = AccessScope::establishment($this->foreignBranch);
    $expires = $this->at->addHour();
    accessFixtureAuthority($member, ['employees.read'], $scope, $this->at, $expires);
    accessFixtureAuthority($member, ['employees.update'], $scope, $this->at, null);
    $request = Request::create('/protected-work?mode=user');
    $request->headers->set('X-Work-Approved', '1');

    $assignments = app(AccessAssignmentService::class);
    $workAllows = fn (Request $current, TenantMembership $membership, AccessScope $target, bool $policy): bool => app(ProtectedWorkAuthorization::class)
        ->prepare($current, 'employees.read', $target)?->__invoke($membership, $policy) ?? false;
    expect($assignments->allows($member, 'employees.read', $scope))->toBeTrue()
        ->and($workAllows($request, $member, $scope, true))->toBeFalse();

    $endpoint = new class($request, $member->tenant_id, $scope) implements WorkEndpointAuthority
    {
        public bool $approved = true;

        public ?Closure $onVerify = null;

        public function __construct(private Request $request, private int $tenantId, private AccessScope $scope) {}

        public function prepare(Request $request, string $action, AccessScope $scope): ?Closure
        {
            return function (int $tenantId) use ($request, $action, $scope): bool {
                $this->onVerify?->__invoke();

                return $this->approved && $request === $this->request && $this->tenantId === $tenantId
                    && $action === 'employees.read' && $this->scope->key() === $scope->key();
            };
        }
    };
    $this->app->instance(WorkEndpointAuthority::class, $endpoint);
    expect($workAllows($request, $member, $scope, true))->toBeTrue()
        ->and($workAllows($request, $member, $scope, false))->toBeFalse()
        ->and($workAllows($request, $member, $wrongScope, true))->toBeFalse()
        ->and($workAllows($request, $this->recipient, $scope, true))->toBeFalse()
        ->and($workAllows($request->duplicate(), $member, $scope, true))->toBeFalse();
    $login = app(CredentialMembershipService::class)->issueToken($this->user, 'proof-fixture');
    $token = PersonalAccessToken::findToken($login['token']);
    $request->setUserResolver(fn (): User => $this->user->withAccessToken($token));
    $run = app(MembershipRequestAuthorization::class);
    expect($run->runWork($request, 'employees.read', $scope, fn (): bool => true, fn ($bound) => $bound->id))
        ->toBe($member->id);
    $endpoint->onVerify = function () use ($expires): void {
        $this->travelTo($expires);
    };
    expect(fn () => $run->runWork($request, 'employees.read', $scope, fn (): bool => true, fn () => 'reached'))
        ->toThrow(AuthorizationException::class);
    $endpoint->onVerify = null;
    $this->travelTo($this->at);

    $endpoint->approved = false;
    expect($workAllows($request, $member, $scope, true))->toBeFalse()
        ->and($assignments->allows($member, 'employees.read', $scope))->toBeTrue();
    $endpoint->approved = true;
    app(TenantMembershipService::class)->setSuspended($member->tenant_id, $member->user_id, true);
    expect($workAllows($request, $member, $scope, true))->toBeFalse()
        ->and($endpoint->approved)->toBeTrue();
});

it('binds a replacement Sanctum token to the selected membership and denies stale generations', function (): void {
    app(MembershipContextSchema::class)->apply();
    $service = app(CredentialMembershipService::class);
    $user = $this->user;
    $first = $this->membership;
    $second = app(TenantMembershipService::class)->link($this->other->id, $user->id, null);
    foreach ([$first, $second, $this->recipient] as $member) {
        accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    }

    $login = $service->issueToken($user, 'test-client');
    $old = PersonalAccessToken::findToken($login['token']);
    expect($old)->not->toBeNull()->and($login['membership_context']->selectedId)->toBeNull();
    $adoption = app(NativeMembershipAdoption::class);
    [, $revision] = $adoption->read($user, $old);
    expect(fn () => $adoption->prepare($user, $old, $revision, $this->recipient->id))->toThrow(MembershipUnavailable::class);
    expect(PersonalAccessToken::findToken($login['token'])->id)->toBe($old->id);

    [, $revision] = $adoption->read($user, $old);
    $candidate = $adoption->prepare($user, $old, $revision, $second->id)['token'];
    expect(PersonalAccessToken::findToken($candidate))->toBeNull();
    $adoption->confirm($revision, $candidate);
    $replacement = PersonalAccessToken::findToken($candidate);
    expect($replacement)->not->toBeNull()
        ->and($replacement->id)->not->toBe($old->id)
        ->and($replacement->abilities)->toBe($old->abilities)
        ->and(PersonalAccessToken::findToken($login['token']))->toBeNull();
    expect(fn () => $adoption->prepare($user, $old, $revision, $first->id))->toThrow(AuthenticationException::class);
    expect($service->readToken($user, $replacement)->selectedId)->toBe($second->id);
});

it('rotates the authenticated browser session during a switch and leaves it intact on denial', function (): void {
    app(MembershipContextSchema::class)->apply();
    config(['session.driver' => 'database']);
    $service = app(CredentialMembershipService::class);
    $user = $this->user;
    $first = $this->membership;
    $second = app(TenantMembershipService::class)->link($this->other->id, $user->id, null);
    foreach ([$first, $second, $this->recipient] as $member) {
        accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    }
    $session = app('session')->driver();
    $session->start();
    $initial = $service->bindSession($user, $session);
    $oldId = $session->getId();
    expect($initial->selectedId)->toBeNull();
    expect(fn () => $service->switchSession($user, $session, $this->recipient->id))->toThrow(MembershipUnavailable::class);
    expect($session->getId())->toBe($oldId)
        ->and(DB::table('sessions')->where('id', $oldId)->exists())->toBeTrue();

    $active = $service->switchSession($user, $session, $second->id);
    $newId = $session->getId();
    expect($newId)->not->toBe($oldId)
        ->and($active->selectedId)->toBe($second->id)
        ->and($service->readSession($user, $session)->selectedId)->toBe($second->id)
        ->and(DB::table('sessions')->where('id', $oldId)->exists())->toBeFalse();
    $session->setId($oldId);
    expect(fn () => $service->switchSession($user, $session, $first->id))->toThrow(AuthenticationException::class);
});

it('uses the MembershipSummary wire contract with real Sanctum credentials and rejects tenant overrides', function (): void {
    app(MembershipContextSchema::class)->apply();
    Route::prefix('v1')->group(MembershipContextRoutes::register(...));
    $user = $this->user;
    $member = $this->membership;
    $this->tenant->update(['name' => 'Distinct tenant name']);
    accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    $service = app(CredentialMembershipService::class);
    $login = $service->issueToken($user, 'test-client');

    $this->withToken($login['token'])->getJson('/v1/auth/membership-context?tenant_id=999', ['X-Tenant' => '999'])
        ->assertOk()
        ->assertExactJson(['preference' => 'ask', 'memberships' => [[
            'membership_id' => $member->id, 'tenant_name' => 'Distinct tenant name', 'status' => 'active', 'selected' => true,
        ]]]);
    Auth::forgetGuards();
    $this->putJson('/v1/me/membership-preference', ['preference' => 'resume_last'])->assertNoContent();
    Auth::forgetGuards();
    $current = $this->getJson('/v1/auth/membership-context')->assertOk()
        ->assertJsonPath('preference', 'resume_last')->assertJsonPath('memberships.0.membership_id', $member->id);
    $revision = $current->headers->get('SecPal-Adoption-Revision');
    expect($revision)->not->toBeNull();
    $path = '/v1/auth/token/membership-context';
    Auth::forgetGuards();
    $this->putJson($path, ['membership_id' => $member->id, 'revision' => $revision, 'tenant_id' => 999])
        ->assertUnprocessable();
    Auth::forgetGuards();
    $this->putJson($path, ['membership_id' => $this->recipient->id, 'revision' => $revision])
        ->assertConflict()->assertExactJson(['message' => 'This membership is unavailable.', 'code' => 'MEMBERSHIP_UNAVAILABLE']);
    Auth::forgetGuards();
    $fresh = $this->getJson('/v1/auth/membership-context')->assertOk()->headers->get('SecPal-Adoption-Revision');
    expect($fresh)->not->toBeNull()->not->toBe($revision);
    Auth::forgetGuards();
    $result = $this->putJson($path, ['membership_id' => $member->id, 'revision' => $fresh])->assertOk();
    $candidate = $result->json('token');
    expect($result->headers->get('Cache-Control'))->toContain('no-store');
    $result->assertJsonStructure(['token', 'prepare_expires_at'])->assertJsonMissingPath('membership_context');
    Auth::forgetGuards();
    $this->getJson('/v1/auth/membership-context')->assertOk()->assertHeaderMissing('SecPal-Adoption-Revision');
    Auth::forgetGuards();
    $this->putJson($path, ['membership_id' => $member->id, 'revision' => $fresh])->assertConflict()
        ->assertJsonPath('code', 'ADOPTION_CONFLICT')->assertJsonMissingPath('token');
    Auth::forgetGuards();
    $this->withToken($candidate)->getJson('/v1/auth/membership-context')->assertUnauthorized();
    $confirm = $path.'/adoptions/'.$fresh.'/confirm';
    Auth::forgetGuards();
    $this->postJson($confirm)->assertNoContent();
    Auth::forgetGuards();
    $this->postJson($confirm)->assertNoContent();
    Auth::forgetGuards();
    $this->withToken($login['token'])->getJson('/v1/auth/membership-context')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($candidate)->getJson('/v1/auth/membership-context')->assertOk();
});

it('cancels a delayed preparation and releases only the exact adopted bearer', function (): void {
    app(MembershipContextSchema::class)->apply();
    Route::prefix('v1')->group(MembershipContextRoutes::register(...));
    $member = $this->membership;
    accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    $user = $this->user;
    $credentials = app(CredentialMembershipService::class);
    $predecessor = $credentials->issueToken($user, 'same-name')['token'];
    $sibling = $credentials->issueToken($user, 'same-name')['token'];
    $path = '/v1/auth/token/membership-context';
    $context = '/v1/auth/membership-context';
    $ready = $this->withToken($predecessor)->getJson($context)->assertOk()->headers->get('SecPal-Adoption-Revision');
    Auth::forgetGuards();
    $this->withToken($sibling)->getJson($context)->assertOk();
    Auth::forgetGuards();
    $this->deleteJson($path.'/adoptions/'.$ready)->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($predecessor)->deleteJson($path.'/adoptions/'.$ready)->assertNoContent();
    Auth::forgetGuards();
    $this->deleteJson($path.'/adoptions/'.$ready)->assertNoContent();
    Auth::forgetGuards();
    $this->putJson($path, ['membership_id' => $member->id, 'revision' => $ready])
        ->assertConflict()->assertJsonPath('code', 'ADOPTION_CONFLICT');
    Auth::forgetGuards();
    $revision = $this->getJson($context)->assertOk()->headers->get('SecPal-Adoption-Revision');
    Auth::forgetGuards();
    $candidate = $this->putJson($path, ['membership_id' => $member->id, 'revision' => $revision])->assertOk()->json('token');
    $attempt = $path.'/adoptions/'.$revision;
    Auth::forgetGuards();
    $this->withToken($candidate)->postJson($attempt.'/confirm')->assertNoContent();
    Auth::forgetGuards();
    $this->withToken($predecessor)->deleteJson($attempt)->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($candidate)->postJson($attempt.'/confirm')->assertNoContent();
    expect(Activity::query()->where('event', 'membership.switched')->count())->toBe(1);
    Auth::forgetGuards();
    $this->deleteJson($attempt)->assertNoContent();
    Auth::forgetGuards();
    $this->postJson($attempt.'/confirm')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withToken($sibling)->getJson($context)->assertOk();
    expect($user->tokens()->count())->toBe(1);
});

it('bounds native preparation by both deadlines and refuses stale membership generations', function (): void {
    app(MembershipContextSchema::class)->apply();
    $user = $this->user;
    $source = $this->membership;
    $memberships = app(TenantMembershipService::class);
    $target = $memberships->link($this->other->id, $user->id, null);
    foreach ([$source, $target] as $member) {
        accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    }

    $at = $this->at->addSecond()->startOfSecond();
    $this->travelTo($at);
    config(['sanctum.expiration' => 3]);
    $credentials = app(CredentialMembershipService::class);
    $adoption = app(NativeMembershipAdoption::class);
    $old = PersonalAccessToken::findToken($credentials->issueToken($user, 'android')['token']);
    [, $revision] = $adoption->read($user, $old);
    $first = $adoption->prepare($user, $old, $revision, $target->id);
    expect($first['prepare_expires_at'])->toBe($at->addMinutes(2)->toIso8601ZuluString());
    $this->travelTo($at->addMinutes(2));
    expect(fn () => $adoption->confirm($revision, $first['token']))->toThrow(AuthenticationException::class);
    [, $fresh] = $adoption->read($user, $old);
    $second = $adoption->prepare($user, $old, $fresh, $target->id);
    expect($second['prepare_expires_at'])->toBe($at->addMinutes(3)->toIso8601ZuluString());
    $memberships->setSuspended($target->tenant_id, $user->id, true);
    $memberships->setSuspended($target->tenant_id, $user->id, false);
    expect(fn () => $adoption->confirm($fresh, $second['token']))->toThrow(AuthenticationException::class);
    $adoption->cancel($fresh, $second['token']);
    [, $newest] = $adoption->read($user, $old);
    $candidate = $adoption->prepare($user, $old, $newest, $target->id)['token'];
    $adoption->confirm($newest, $candidate);
    $successor = PersonalAccessToken::findToken($candidate);
    expect($successor->created_at->equalTo($old->created_at))->toBeTrue()
        ->and($successor->expires_at->equalTo($at->addMinutes(3)))->toBeTrue();
    $this->travelTo($at->addMinutes(3));
    expect(fn () => $adoption->confirm($newest, $candidate))->toThrow(AuthenticationException::class);
});

it('publishes a new real browser session cookie when HTTP selection succeeds', function (): void {
    app(MembershipContextSchema::class)->apply();
    config(['session.driver' => 'database', 'session.lifetime' => 15, 'sanctum.stateful' => ['app.secpal.dev']]);
    app()->bind(Illuminate\Session\Middleware\StartSession::class, App\Http\Middleware\MembershipStartSession::class);
    Route::prefix('v1')->middleware('api')->group(MembershipContextRoutes::register(...));
    $user = $this->user;
    $first = $this->membership;
    $second = app(TenantMembershipService::class)->link($this->other->id, $user->id, null);
    foreach ([$first, $second] as $member) {
        accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    }
    $session = app('session')->driver();
    $session->start();
    app(CredentialMembershipService::class)->bindSession($user, $session);
    $sessionCookie = config('session.cookie');
    $original = $session->getId();
    $csrf = $session->token();
    Auth::forgetGuards();

    $this->withCredentials()->withHeader('Origin', 'https://app.secpal.dev')->withCookie($sessionCookie, $original);
    $before = $this->getJson('/v1/auth/membership-context')->assertOk();
    expect($before->getCookie($sessionCookie))->toBeNull();
    Auth::forgetGuards();
    $response = $this->putJson('/v1/auth/membership-context', ['membership_id' => $second->id])->assertOk();
    $cookie = $response->getCookie($sessionCookie);
    $replacement = $cookie->getValue();
    expect($replacement)->not->toBe($original)
        ->and($cookie->getExpiresTime())->toBeGreaterThan($this->at->addMinutes(15)->timestamp)
        ->and($session->token())->toBe($csrf);
    Auth::forgetGuards();
    $oldBootstrap = $this->withCookie($sessionCookie, $original)->withCookie('XSRF-TOKEN', $csrf)
        ->getJson('/sanctum/csrf-cookie')->assertNoContent();
    expect($oldBootstrap->getCookie($sessionCookie))->toBeNull()
        ->and($oldBootstrap->getCookie('XSRF-TOKEN', false))->toBeNull()
        ->and($session->token())->toBe($csrf);
    Auth::forgetGuards();
    $oldResponse = $this->withCookie($sessionCookie, $original)->getJson('/v1/auth/membership-context')->assertUnauthorized();
    expect($oldResponse->getCookie($sessionCookie))->toBeNull()
        ->and($oldResponse->getCookie('XSRF-TOKEN', false))->toBeNull();
    Auth::forgetGuards();
    foreach ([10, 20] as $minute) {
        $this->travelTo($this->at->addMinutes($minute));
        $current = $this->withCookie($sessionCookie, $replacement)->getJson('/v1/auth/membership-context')->assertOk()
            ->assertJsonFragment(['membership_id' => $second->id, 'selected' => true]);
        expect($current->getCookie($sessionCookie))->toBeNull();
        Auth::forgetGuards();
    }
});

it('rechecks explicit rights and rejects queued work from a replaced credential generation', function (): void {
    app(MembershipContextSchema::class)->apply();
    $user = $this->user;
    $member = $this->membership;
    $tenantScope = AccessScope::tenant();
    accessFixtureAuthority($member, ['employees.read'], $tenantScope, $this->at, null);
    $service = app(CredentialMembershipService::class);
    $authorization = app(MembershipRequestAuthorization::class);
    $original = PersonalAccessToken::findToken($service->issueToken($user, 'test-client')['token']);

    $request = Request::create('/protected-work?mode=user');
    $request->setUserResolver(static fn (): User => $user->withAccessToken($original));
    $generation = $authorization->runUser($request, 'employees.read', $tenantScope, fn ($membership, $generation) => $generation);
    expect($authorization->runQueuedUser($generation, 'employees.read', $tenantScope, fn ($membership) => $membership->tenant_id))
        ->toBe($member->tenant_id);
    expect(fn () => $authorization->runUser($request, 'employees.update', $tenantScope, fn () => 'reached'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $authorization->runWork($request, 'employees.read', $tenantScope, static fn (): bool => true, fn () => 'reached'))
        ->toThrow(AuthorizationException::class);
    $foreignRequest = Request::create('/ordinary');
    $foreignRequest->setUserResolver(fn (): User => $this->secondUser->withAccessToken($original));
    expect(fn () => $authorization->runUser($foreignRequest, 'employees.read', $tenantScope, fn () => 'reached'))
        ->toThrow(AuthenticationException::class);

    $adoption = app(NativeMembershipAdoption::class);
    [, $revision] = $adoption->read($user, $original);
    $candidate = $adoption->prepare($user, $original, $revision, $member->id)['token'];
    $adoption->confirm($revision, $candidate);
    expect(fn () => $authorization->runQueuedUser($generation, 'employees.read', $tenantScope, fn () => 'reached'))
        ->toThrow(AuthenticationException::class);
});

it('reissues a missing CSRF cookie for a previously published anonymous session', function (): void {
    app(MembershipContextSchema::class)->apply();
    config(['session.driver' => 'database']);
    app()->bind(Illuminate\Session\Middleware\StartSession::class, App\Http\Middleware\MembershipStartSession::class);
    $sessionCookie = config('session.cookie');
    $initial = $this->withCredentials()->getJson('/sanctum/csrf-cookie')->assertNoContent();
    $sessionId = $initial->getCookie($sessionCookie)->getValue();
    $csrf = $initial->getCookie('XSRF-TOKEN')->getValue();

    $refreshed = $this->withCookie($sessionCookie, $sessionId)->getJson('/sanctum/csrf-cookie')->assertNoContent();
    expect($refreshed->getCookie($sessionCookie))->toBeNull()
        ->and($refreshed->getCookie('XSRF-TOKEN')?->getValue())->toBe($csrf);

    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'anonymous-csrf-rotation']);
    $rotated = false;
    DB::listen(static function (QueryExecuted $query) use ($observer, $sessionId, &$rotated): void {
        if (! $rotated && $query->connection !== $observer && str_starts_with($query->sql, 'update "sessions"')
            && in_array($sessionId, $query->bindings, true)) {
            $rotated = true;
            $observer->table('sessions')->where('id', $sessionId)->delete();
        }
    });
    try {
        $delayedBootstrap = $this->getJson('/sanctum/csrf-cookie')->assertNoContent();
        expect($rotated)->toBeTrue()
            ->and($delayedBootstrap->getCookie($sessionCookie))->toBeNull()
            ->and($delayedBootstrap->getCookie('XSRF-TOKEN', false))->toBeNull();
    } finally {
        $observer->disconnect();
    }
});

it('rolls back credential rotation if the audit chain is writing in another database session', function (): void {
    app(MembershipContextSchema::class)->apply();
    config(['session.driver' => 'database']);
    $user = $this->user;
    $member = $this->membership;
    accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    $service = app(CredentialMembershipService::class);
    $login = $service->issueToken($user, 'test-client');
    $token = PersonalAccessToken::findToken($login['token']);
    $session = app('session')->driver();
    $session->start();
    $service->bindSession($user, $session);
    $oldSession = $session->getId();
    $oldCsrf = $session->token();
    $adoption = app(NativeMembershipAdoption::class);
    [, $revision] = $adoption->read($user, $token);
    $candidate = $adoption->prepare($user, $token, $revision, $member->id)['token'];
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'switch-audit-contention']);
    $observer->beginTransaction();
    try {
        $observer->select('SELECT pg_advisory_xact_lock(?)', [$member->tenant_id]);
        expect(fn () => $adoption->confirm($revision, $candidate))->toThrow(DeadlockException::class);
        expect(fn () => $service->switchSession($user, $session, $member->id))->toThrow(DeadlockException::class);
        expect($session->getId())->toBe($oldSession)
            ->and($session->token())->toBe($oldCsrf)
            ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(1)
            ->and(PersonalAccessToken::findToken($login['token'])->id)->toBe($token->id)
            ->and($user->tokens()->count())->toBe(1)
            ->and(Activity::query()->where('event', 'membership.switched')->count())->toBe(0);
    } finally {
        $observer->rollBack();
        $observer->disconnect();
    }
    expect($service->switchSession($user, $session, $member->id)->selectedId)->toBe($member->id);
    $adoption->confirm($revision, $candidate);
    expect($service->readToken($user, PersonalAccessToken::findToken($candidate))->selectedId)->toBe($member->id);
});

it('invalidates the old credential generation when a membership ends and later returns', function (): void {
    app(MembershipContextSchema::class)->apply();
    $user = $this->user;
    $member = $this->membership;
    $scope = AccessScope::tenant();
    $grant = accessFixtureAssignment($member, 'employees.read', $this->at, null);
    accessFixtureTarget($member, $grant, $scope);
    $service = app(CredentialMembershipService::class);
    $authorization = app(MembershipRequestAuthorization::class);
    $token = PersonalAccessToken::findToken($service->issueToken($user, 'test-client')['token']);
    $request = Request::create('/ordinary');
    $request->setUserResolver(static fn (): User => $user->withAccessToken($token));
    $old = $authorization->runUser($request, 'employees.read', $scope, fn ($membership, $generation) => $generation);
    app(TenantMembershipService::class)->change($member->tenant_id, $user->id, static function () use ($grant): void {
        DB::table('access_assignments')->where('id', $grant)->update(['revoked_at' => now()]);
    });
    expect($member->refresh()->state->value)->toBe('ended');
    accessFixtureAuthority($member, ['employees.read'], $scope, $this->at, null);
    app(TenantMembershipService::class)->reconcile($member->tenant_id, $user->id);

    expect(fn () => $authorization->runQueuedUser($old, 'employees.read', $scope, fn () => 'reached'))
        ->toThrow(AuthenticationException::class)
        ->and(fn () => $service->readToken($user, $token))->toThrow(AuthenticationException::class);
});

it('reconciles credential continuity across scheduled grant boundaries', function (int $futureStart): void {
    app(MembershipContextSchema::class)->apply();
    $user = $this->user;
    $member = $this->membership;
    $scope = AccessScope::tenant();
    accessFixtureAuthority($member, ['employees.read'], $scope, $this->at, $this->at->addHour());
    accessFixtureAuthority($member, ['employees.read'], $scope, $this->at->addHours($futureStart), null);
    $service = app(CredentialMembershipService::class);
    $token = PersonalAccessToken::findToken($service->issueToken($user, 'test-client')['token']);
    $request = Request::create('/ordinary');
    $request->setUserResolver(static fn (): User => $user->withAccessToken($token));
    $access = app(MembershipRequestAuthorization::class);
    $old = $access->runUser($request, 'employees.read', $scope, fn ($membership, $generation) => $generation);
    $this->travelTo($this->at->addHours(3));
    if ($futureStart === 2) {
        expect(fn () => $access->runUser($request, 'employees.read', $scope, fn () => 'reached'))
            ->toThrow(AuthenticationException::class)
            ->and(fn () => $access->runQueuedUser($old, 'employees.read', $scope, fn () => 'reached'))
            ->toThrow(AuthenticationException::class);
    } else {
        expect($access->runQueuedUser($old, 'employees.read', $scope, fn () => 'reached'))->toBe('reached');
    }
    expect($service->issueToken($user, 'test-client')['membership_context']->selectedId)->toBe($member->id);
})->with(['unreconciled gap' => 2, 'adjacent grants' => 1]);

it('distinguishes live from historical role changes when evaluating credential continuity', function (bool $historical): void {
    app(MembershipContextSchema::class)->apply();
    $actor = $this->membership;
    $recipient = $this->recipient;
    $user = $this->secondUser;
    $role = (string) Str::uuid7();
    $scope = AccessScope::tenant();
    $at = CarbonImmutable::parse(DB::scalar('SELECT clock_timestamp()'));
    $this->travelTo($at->subHours(2));
    $right = ['tenant_id' => $recipient->tenant_id, 'role_id' => $role, 'permission' => 'employees.read'];
    DB::table('access_roles')->insert(['id' => $role, 'tenant_id' => $recipient->tenant_id, 'name' => 'Synthetic role']);
    DB::table('access_role_permissions')->insert($right);
    accessFixtureAuthority($actor, [AccessPermissionCatalog::ASSIGN_ROLE, AccessPermissionCatalog::ASSIGN_SCOPE, 'employees.read'],
        $scope, $at->subHours(2), null);
    app(AccessAssignmentService::class)->grant($actor, $recipient,
        AccessAssignmentInput::role($role, [$scope], $at->subHours(2), $historical ? $at->subHour() : null));
    if ($historical) {
        accessFixtureAuthority($recipient, ['employees.read'], $scope, $at->subHours(2), null);
    }
    $this->travelTo($at);
    $credentials = app(CredentialMembershipService::class);
    $token = PersonalAccessToken::findToken($credentials->issueToken($user, 'test-client')['token']);
    DB::table('access_role_permissions')->where($right)->delete();
    DB::table('access_role_permissions')->insert($right);

    if ($historical) {
        expect($credentials->readToken($user, $token)->selectedId)->toBe($recipient->id);
    } else {
        expect(fn () => $credentials->readToken($user, $token))->toThrow(AuthenticationException::class)
            ->and($credentials->issueToken($user, 'test-client')['membership_context']->selectedId)->toBe($recipient->id);
    }
})->with(['current assignment' => false, 'historical assignment' => true]);

it('rechecks linked employment only when it can affect credential continuity', function (bool $hasEmployment): void {
    app(MembershipContextSchema::class)->apply();
    $user = $this->user;
    $tenant = $this->tenant->id;
    $employee = $this->employee->id;
    $member = app(TenantMembershipService::class)->link($tenant, $user->id, $employee);
    if ($hasEmployment) {
        $evidence = EmployeeDocument::factory()->contract()->create(['employee_id' => $employee, 'uploaded_by' => null]);
        app(EmploymentService::class)->start($tenant, $employee, $this->at, null, $evidence->id, ['contract_type' => 'full_time']);
    }
    accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(),
        $hasEmployment ? $this->at->addHours(2) : $this->at, null);
    $credentials = app(CredentialMembershipService::class);
    $token = PersonalAccessToken::findToken($credentials->issueToken($user, 'test-client')['token']);
    $this->travelTo($this->at->addHour());
    DB::table('employees')->where('id', $employee)->update(['deleted_at' => now()]);
    $this->travelTo($this->at->addHours(3));

    if ($hasEmployment) {
        expect(fn () => $credentials->readToken($user, $token))->toThrow(AuthenticationException::class)
            ->and($credentials->issueToken($user, 'test-client')['membership_context']->selectedId)->toBe($member->id);
    } else {
        expect($credentials->readToken($user, $token)->selectedId)->toBe($member->id);
    }
})->with(['employment bridges a break' => true, 'only an unrelated grant' => false]);

it('automatically binds a globally authenticated token when its only membership becomes active', function (): void {
    app(MembershipContextSchema::class)->apply();
    $user = $this->user;
    $member = $this->membership;
    $scope = AccessScope::tenant();
    accessFixtureAuthority($member, ['employees.read'], $scope, $this->at->addHour(), null);
    $service = app(CredentialMembershipService::class);
    $login = $service->issueToken($user, 'test-client');
    $token = PersonalAccessToken::findToken($login['token']);
    $originalGeneration = $token->getAttribute('membership_generation');
    expect($login['membership_context']->selectedId)->toBeNull();
    $this->travelTo($this->at->addHour());
    expect($service->readToken($user, $token)->selectedId)->toBe($member->id);
    $refreshed = $token->fresh();
    expect($refreshed->getAttribute('membership_id'))->toBe($member->id)
        ->and($refreshed->getAttribute('membership_generation'))->not->toBe($originalGeneration);
});

it('does not revive a browser generation when an unrelated session write advances last activity', function (): void {
    app(MembershipContextSchema::class)->apply();
    config(['session.driver' => 'database', 'session.lifetime' => 15]);
    $scope = AccessScope::tenant();
    $member = $this->membership;
    $user = $this->user;
    accessFixtureAuthority($member, ['employees.read'], $scope, $this->at, null);
    $session = app('session')->driver();
    $session->start();
    app(CredentialMembershipService::class)->bindSession($user, $session);
    $request = Request::create('/ordinary');
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): User => $user);
    $access = app(MembershipRequestAuthorization::class);
    $generation = $access->runUser($request, 'employees.read', $scope, fn ($membership, $generation) => $generation);
    $this->travelTo($this->at->addMinutes(16));
    DB::table('sessions')->where('id', $session->getId())->update(['last_activity' => now()->timestamp]);

    expect(fn () => $access->runQueuedUser($generation, 'employees.read', $scope, fn () => 'reached'))
        ->toThrow(AuthenticationException::class);
});

it('restores unauthenticated browser state when the login transaction cannot commit', function (string $trigger): void {
    app(MembershipContextSchema::class)->apply();
    config(['session.driver' => 'database']);
    $session = app('session')->driver();
    $session->start();
    $original = $session->getId();
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION reject_test_binding() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            RAISE EXCEPTION 'synthetic binding failure' USING ERRCODE = '23514';
        END $$;
        SQL);
    DB::unprepared($trigger);
    expect(fn () => app(CredentialMembershipService::class)->bindSession($this->user, $session, remember: true))
        ->toThrow(QueryException::class, 'synthetic binding failure');
    expect($session->getId())->toBe($original)
        ->and(Auth::guard('web')->check())->toBeFalse()
        ->and(app('auth.driver')->check())->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $this->user->id)->exists())->toBeFalse();
})->with([
    'while deleting the original session' => 'CREATE TRIGGER reject_test_binding BEFORE DELETE ON sessions FOR EACH STATEMENT EXECUTE FUNCTION reject_test_binding()',
    'while storing the new binding' => 'CREATE TRIGGER reject_test_binding AFTER UPDATE OF membership_generation ON sessions FOR EACH ROW WHEN (NEW.membership_generation IS NOT NULL) EXECUTE FUNCTION reject_test_binding()',
]);

it('keeps the browser login outside transactions owned by its caller', function (): void {
    app(MembershipContextSchema::class)->apply();
    config(['session.driver' => 'database']);
    $session = app('session')->driver();
    $session->start();
    $original = $session->getId();
    $credentials = app(CredentialMembershipService::class);

    expect(fn () => DB::transaction(fn () => $credentials->bindSession($this->user, $session)))
        ->toThrow(LogicException::class);
    expect($session->getId())->toBe($original)->and(Auth::guard('web')->check())->toBeFalse();
});

it('resumes only the authenticated native context and shares account serialization with logout-all', function (): void {
    app(MembershipContextSchema::class)->apply();
    $user = $this->user;
    $second = app(TenantMembershipService::class)->link($this->other->id, $user->id, null);
    foreach ([$this->membership, $second] as $member) {
        accessFixtureAuthority($member, ['employees.read'], AccessScope::tenant(), $this->at, null);
    }
    $service = app(CredentialMembershipService::class);
    $native = PersonalAccessToken::findToken($service->issueToken($user, 'same-client-label')['token']);
    $adoption = app(NativeMembershipAdoption::class);
    [, $revision] = $adoption->read($user, $native);
    $candidate = $adoption->prepare($user, $native, $revision, $second->id)['token'];
    $adoption->confirm($revision, $candidate);
    $current = PersonalAccessToken::findToken($candidate);
    $service->setPreference($user, $current, MembershipPreference::ResumeLast);
    expect($service->issueToken($user, 'same-client-label')['membership_context']->selectedId)->toBeNull();
    $prior = Request::create('/auth/token', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$candidate]);
    $prior->setUserResolver(static fn (): User => $user->withAccessToken($current));
    $resumed = $service->issueToken($user, 'same-client-label', $prior);
    expect($resumed['membership_context']->selectedId)->toBe($second->id);
    expect(fn () => $service->issueToken($this->secondUser, 'same-client-label', $prior))
        ->toThrow(AuthenticationException::class);
    $prior->headers->set('Authorization', 'Bearer '.$current->getKey().'|invalid-proof');
    expect(fn () => $service->issueToken($user, 'same-client-label', $prior))
        ->toThrow(AuthenticationException::class);

    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'logout-account-fence']);
    $checked = false;
    DB::listen(static function (QueryExecuted $query) use ($observer, $user, &$checked): void {
        if ($query->connection === $observer || ! str_starts_with($query->sql, 'delete from "personal_access_tokens"')) {
            return;
        }
        $checked = true;
        expect($observer->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', ['global-identity-operation:'.$user->id]))
            ->toBeFalse();
    });
    try {
        $this->withToken($resumed['token'])->postJson('/v1/auth/logout-all')->assertOk();
        expect($checked)->toBeTrue()->and($user->tokens()->count())->toBe(0);
    } finally {
        $observer->disconnect();
    }
});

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
    $readerMembership = app(TenantMembershipService::class)->link($actor->tenant_id, $reader->id, null);
    accessFixtureAuthority($readerMembership, ['activity_log.read'], $scope, $this->at, null);
    $assignment = app(AccessAssignmentService::class)->grant($actor, $this->recipient,
        AccessAssignmentInput::permission('employees.read', [$scope], $this->at, null));
    $audit = Activity::query()->where('subject_id', $assignment->id)->sole();
    expect($audit->causer_id)->toBe($actor->user_id)
        ->and($audit->causer_type)->toBe(User::class)
        ->and(app(ActivityPolicy::class)->visibleTo($readerMembership)->whereKey($audit->id)->exists())->toBeFalse();
    accessFixtureAuthority($readerMembership, ['activity_log.read_system'], $scope, $this->at, null);
    expect(app(ActivityPolicy::class)->visibleTo($readerMembership)->whereKey($audit->id)->exists())->toBeTrue();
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
