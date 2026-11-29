<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Contracts\TenantMembershipGrantBasis;
use App\Exceptions\EmploymentTermsWriteException;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\EmploymentSchema;
use App\Services\EmploymentService;
use App\Services\GlobalIdentity\AccountLifecycleFence;
use App\Services\GlobalIdentity\GlobalIdentityOperationService;
use App\Services\PersonnelEvidence\PersonnelEvidenceSchema;
use App\Services\TenantMembershipSchema;
use App\Services\TenantMembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses()->group('serial');

beforeEach(function (): void {
    $this->schema = 'tenant_membership_'.bin2hex(random_bytes(8));
    $this->originalSearchPath = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$this->schema);
    config(['database.connections.pgsql.search_path' => $this->schema]);
    DB::purge();
    expect(migrateBeforeTenantActivation())->toBe(0)
        ->and(DB::scalar('SELECT current_schema()'))->toBe($this->schema)
        ->and(Schema::hasTable('tenant_memberships'))->toBeFalse();
    app(EmploymentSchema::class)->apply();
    app(TenantMembershipSchema::class)->apply();
    app(PersonnelEvidenceSchema::class)->apply();

    $this->kekPath = storage_path(TEST_KEK_BASE_PATH.'/'.$this->schema.'.key');
    TenantKey::setKekPath($this->kekPath);
    TenantKey::generateKek();
    $this->tenant = Tenant::factory()->create();
    $this->other = Tenant::factory()->create();
    $this->user = User::factory()->create(['tenant_id' => $this->other->id]);
    $this->employee = Employee::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => null]);
    $this->evidence = EmployeeDocument::factory()->contract()->create(['employee_id' => $this->employee->id, 'uploaded_by' => null]);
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

/**
 * @template T
 *
 * @param  Closure(): T  $operation
 * @return T
 */
function membershipOtherSession(Connection $connection, Closure $operation): mixed
{
    $primary = DB::getDefaultConnection();
    DB::setDefaultConnection($connection->getName());
    try {
        return $operation();
    } finally {
        DB::setDefaultConnection($primary);
    }
}

it('binds one membership per global User and Tenant, with optional same-Tenant Employee and retained ended history', function (): void {
    $ownership = ['tenant_id' => $this->tenant->id, 'user_id' => $this->user->id];
    $id = (string) Str::uuid7();
    $foreign = Employee::factory()->create(['tenant_id' => $this->other->id, 'user_id' => null]);
    expect(fn () => DB::table('tenant_memberships')->insert([
        'id' => (string) Str::uuid7(), ...$ownership, 'employee_id' => $foreign->id,
    ]))->toThrow(QueryException::class, '23503');

    DB::table('tenant_memberships')->insert(['id' => $id, ...$ownership, 'employee_id' => $this->employee->id]);
    DB::table('tenant_memberships')->insert(['id' => (string) Str::uuid7(), ...$ownership, 'tenant_id' => $this->other->id]);

    expect(fn () => DB::table('tenant_memberships')->insert(['id' => (string) Str::uuid7(), ...$ownership]))
        ->toThrow(QueryException::class, '23505');
    expect(DB::table('tenant_memberships')->where('user_id', $this->user->id)->count())->toBe(2);

    DB::table('tenant_memberships')->where('id', $id)->update(['state' => 'active']);
    expect(fn () => DB::table('users')->where('id', $this->user->id)->delete())
        ->toThrow(QueryException::class, '23514');
    DB::table('tenant_memberships')->where('id', $id)->update(['state' => 'ended']);
    DB::table('users')->where('id', $this->user->id)->delete();

    $historic = DB::table('tenant_memberships')->where('id', $id)->sole();
    expect($historic->user_id)->toBeNull()
        ->and($historic->employee_id)->toBe($this->employee->id)
        ->and($historic->state)->toBe('ended')
        ->and(DB::table('employees')->where('id', $this->employee->id)->exists())->toBeTrue();
});

it('uses employment and explicit grant intervals at exact boundaries with ended above suspension', function (): void {
    $start = CarbonImmutable::parse('2027-01-02T08:00:00.125001+01:00');
    $end = $start->addDays(3);
    $this->travelTo($start->subDay());
    $grant = new class implements TenantMembershipGrantBasis
    {
        /** @var list<array{from: CarbonImmutable, until: ?CarbonImmutable}> */
        public array $effective = [];

        public function intervals(TenantMembership $membership, CarbonImmutable $at): iterable
        {
            return $this->effective;
        }
    };
    $this->app->instance(TenantMembershipGrantBasis::class, $grant);
    $memberships = app(TenantMembershipService::class);
    $employment = app(EmploymentService::class);
    $tenant = $this->tenant->id;
    $user = $this->user->id;
    $membership = $memberships->link($tenant, $user, $this->employee->id);
    $state = static fn (): string => $membership->fresh()->state->value;
    expect($state())->toBe('ended');

    $employment->start($tenant, $this->employee->id, $start, $end, $this->evidence->id, ['contract_type' => 'full_time']);
    expect($state())->toBe('planned')
        ->and($membership->fresh()->next_boundary_at?->equalTo($start))->toBeTrue();

    $grant->effective = [['from' => $start->subDay(), 'until' => $start]];
    $memberships->reconcile($tenant, $user);
    expect($state())->toBe('active');
    $memberships->setSuspended($tenant, $user, true);
    expect($state())->toBe('suspended');
    $memberships->setSuspended($tenant, $user, false);
    expect($state())->toBe('active');

    $this->travelTo($start->subMicrosecond());
    expect($memberships->reconcileDue())->toBe(0);
    $this->travelTo($start);
    expect($memberships->reconcileDue())->toBe(1)
        ->and($state())->toBe('active')
        ->and($membership->fresh()->next_boundary_at?->equalTo($end))->toBeTrue();

    $memberships->setSuspended($tenant, $user, true);
    $this->travelTo($end);
    expect($memberships->reconcileDue())->toBe(1)
        ->and($state())->toBe('ended')
        ->and($membership->fresh()->next_boundary_at)->toBeNull();
});

it('allows an explicit grant basis without Employee and ends after the final grant is revoked', function (): void {
    $at = CarbonImmutable::parse('2027-01-05T09:00:00Z');
    $this->travelTo($at);
    $intervals = [];
    $grants = Mockery::mock(TenantMembershipGrantBasis::class);
    $grants->shouldReceive('intervals')->andReturnUsing(function () use (&$intervals): array {
        return $intervals;
    });
    $this->app->instance(TenantMembershipGrantBasis::class, $grants);
    $memberships = app(TenantMembershipService::class);
    $tenant = $this->tenant->id;
    $user = $this->user->id;
    $membership = $memberships->link($tenant, $user, null);
    expect($membership->state->value)->toBe('ended')->and($membership->employee_id)->toBeNull();

    $planned = $memberships->change($tenant, $user, function () use ($at, &$intervals): void {
        $intervals = [['from' => $at->addHour(), 'until' => $at->addHours(2)]];
    });
    expect($planned->state->value)->toBe('planned');
    $this->travelTo($at->addHour());
    expect($memberships->reconcileDue())->toBe(1)->and($membership->fresh()->state->value)->toBe('active');

    $ended = $memberships->change($tenant, $user, function () use (&$intervals): void {
        $intervals = [];
    });
    expect($ended->state->value)->toBe('ended')->and($ended->next_boundary_at)->toBeNull();
});

it('rolls back a real employment write if evaluation of the other basis fails', function (): void {
    $at = CarbonImmutable::parse('2027-01-05T09:00:00Z');
    $this->travelTo($at);
    $grants = Mockery::mock(TenantMembershipGrantBasis::class);
    $grants->shouldReceive('intervals')->once()->andReturn([]);
    $grants->shouldReceive('intervals')->once()->andThrow(new LogicException('Synthetic grant authority failure'));
    $this->app->instance(TenantMembershipGrantBasis::class, $grants);
    $membership = app(TenantMembershipService::class)->link($this->tenant->id, $this->user->id, $this->employee->id);

    expect(fn () => app(EmploymentService::class)->start(
        $this->tenant->id, $this->employee->id, $at->subDay(), null, $this->evidence->id, ['contract_type' => 'full_time'],
    ))->toThrow(EmploymentTermsWriteException::class);
    expect($membership->fresh()->state->value)->toBe('ended')
        ->and(DB::table('employment_periods')->count())->toBe(0)
        ->and(DB::table('employment_terms_versions')->count())->toBe(0);
});

it('serializes linked employment and grant work behind the existing account-wide fence', function (): void {
    $at = CarbonImmutable::parse('2027-01-05T09:00:00Z');
    $this->travelTo($at);
    $grants = Mockery::mock(TenantMembershipGrantBasis::class);
    $grants->shouldReceive('intervals')->andReturn([]);
    $this->app->instance(TenantMembershipGrantBasis::class, $grants);
    $memberships = app(TenantMembershipService::class);
    $employment = app(EmploymentService::class);
    $tenant = $this->tenant->id;
    $otherTenant = $this->other->id;
    $user = $this->user->id;
    $link = $memberships->link($tenant, $user, $this->employee->id);
    $memberships->link($otherTenant, $user, null);
    $period = $employment->start($tenant, $this->employee->id, $at->subDay(), null, $this->evidence->id,
        ['contract_type' => 'full_time']);
    $changeTerms = fn () => $employment->recordTerms($tenant, $period->id, $at, $this->evidence->id, ['contract_type' => 'part_time']);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'membership-account-fence-test']);
    $observer->statement("SET lock_timeout TO '200ms'");

    try {
        app(GlobalIdentityOperationService::class)->forAccount(strtoupper($user), function () use ($observer, $changeTerms, $memberships, $otherTenant, $user): void {
            membershipOtherSession($observer, function () use ($changeTerms, $memberships, $otherTenant, $user): void {
                expect($changeTerms)->toThrow(EmploymentTermsWriteException::class, '55P03');
                expect(fn () => $memberships->change($otherTenant, $user, fn () => throw new LogicException('Reached competing mutation')))
                    ->toThrow(QueryException::class, '55P03');
            });
        });
        expect($period->fresh()->valid_until)->toBeNull()->and($link->fresh()->state->value)->toBe('active');
        expect($changeTerms()->conditions()['contract_type'])->toBe('part_time')
            ->and($link->fresh()->state->value)->toBe('active');
    } finally {
        $observer->disconnect();
    }
});

it('retries a tenant-spanning decision after another session changed a membership', function (): void {
    $grants = Mockery::mock(TenantMembershipGrantBasis::class);
    $grants->shouldReceive('intervals')->andReturn([]);
    $this->app->instance(TenantMembershipGrantBasis::class, $grants);
    $memberships = app(TenantMembershipService::class);
    $user = $this->user->id;
    $otherTenant = $this->other->id;
    $memberships->link($this->tenant->id, $user, null);
    $other = $memberships->link($otherTenant, $user, null);
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'membership-other-tenant-snapshot']);
    $observer->statement("SET lock_timeout TO '200ms'");
    $attempts = 0;

    try {
        $suspended = DB::transaction(function () use ($memberships, $observer, $other, $otherTenant, $user, &$attempts): bool {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::table('tenant_memberships')->where('id', $other->id)->sole();
            if (++$attempts === 1) {
                membershipOtherSession($observer, fn () => $memberships->setSuspended($otherTenant, $user, true));
            }

            return $memberships->forAccount($user, fn () => $other->fresh()->is_suspended);
        }, attempts: 2);
        expect($attempts)->toBe(2)->and($suspended)->toBeTrue();
    } finally {
        $observer->disconnect();
    }
});

it('retries employment started from a snapshot predating the committed Employee link', function (): void {
    $at = CarbonImmutable::parse('2027-01-05T09:00:00Z');
    $this->travelTo($at);
    $grants = Mockery::mock(TenantMembershipGrantBasis::class);
    $grants->shouldReceive('intervals')->andReturn([]);
    $this->app->instance(TenantMembershipGrantBasis::class, $grants);
    $memberships = app(TenantMembershipService::class);
    $employment = app(EmploymentService::class);
    $tenant = $this->tenant->id;
    $user = $this->user->id;
    $employee = $this->employee->id;
    $evidence = $this->evidence->id;
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'membership-link-snapshot-test']);
    $observer->statement("SET lock_timeout TO '200ms'");
    $attempts = 0;

    try {
        DB::transaction(function () use ($observer, $memberships, $employment, $tenant, $user, $employee, $at, $evidence, &$attempts): void {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::table('tenant_memberships')->count();
            if (++$attempts === 1) {
                membershipOtherSession($observer, fn () => $memberships->link($tenant, $user, $employee));
            }

            $employment->start($tenant, $employee, $at->subDay(), null, $evidence, ['contract_type' => 'full_time']);
        }, attempts: 2);
        expect($attempts)->toBe(2)
            ->and(TenantMembership::query()->sole()->state->value)->toBe('active')
            ->and(DB::table('employment_periods')->count())->toBe(1);
    } finally {
        $observer->disconnect();
    }
});

it('retries a nested PostgreSQL serialization failure when the account fence owns the transaction', function (bool $duringDiscovery): void {
    $attempts = 0;
    $probe = static function () use (&$attempts): void {
        if (++$attempts === 1) {
            DB::transaction(static fn () => DB::unprepared(<<<'SQL'
                DO $$ BEGIN
                    RAISE EXCEPTION 'Synthetic serialization conflict' USING ERRCODE = '40001';
                END $$;
                SQL));
        }
    };
    $accounts = [$this->user->id];
    $discover = static function () use ($probe, $accounts): array {
        $probe();

        return $accounts;
    };
    $action = static function () use ($probe, $duringDiscovery): string {
        if (! $duringDiscovery) {
            $probe();
        }

        return 'completed';
    };
    $result = app(AccountLifecycleFence::class)->run($duringDiscovery ? $discover : $accounts, $action, attempts: 2);
    expect($result)->toBe('completed')->and($attempts)->toBe(2);
})->with([
    'action callback' => false,
    'discovery callback' => true,
]);

it('releases the account fence rather than waiting on a legacy Employee row lock', function (): void {
    $basis = Mockery::mock(TenantMembershipGrantBasis::class);
    $basis->shouldReceive('intervals')->andReturn([]);
    $this->app->instance(TenantMembershipGrantBasis::class, $basis);
    $memberships = app(TenantMembershipService::class);
    $tenant = $this->tenant->id;
    $user = $this->user->id;
    $employee = $this->employee->id;
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'membership-existing-employee-lock']);
    DB::statement("SET lock_timeout TO '200ms'");
    $observer->statement("SET lock_timeout TO '200ms'");
    $observer->beginTransaction();
    $observer->table('employees')->where('id', $employee)->lockForUpdate()->sole();

    try {
        expect(fn () => $memberships->link($tenant, $user, $employee))->toThrow(DeadlockException::class, 'must be retried');
        expect(TenantMembership::query()->count())->toBe(0);
        $accountAvailable = membershipOtherSession($observer, fn () => app(GlobalIdentityOperationService::class)
            ->forAccount($user, fn (): bool => true));
        expect($accountAvailable)->toBeTrue();
    } finally {
        $observer->rollBack();
        $observer->disconnect();
        DB::statement('RESET lock_timeout');
    }
    expect($memberships->link($tenant, $user, $employee)->employee_id)->toBe($employee);
});

it('rejects invalid or nested due processing before acquiring account locks', function (int $limit, bool $nested, string $exception): void {
    $this->app->instance(TenantMembershipGrantBasis::class, Mockery::mock(TenantMembershipGrantBasis::class));
    $process = fn (): int => app(TenantMembershipService::class)->reconcileDue($limit);

    expect($nested ? fn () => DB::transaction($process) : $process)->toThrow($exception);
})->with([
    'nested transaction' => [10, true, LogicException::class],
    'negative batch limit' => [-1, false, InvalidArgumentException::class],
]);

it('re-discovers a new Employee link that commits during READ COMMITTED discovery', function (): void {
    $at = CarbonImmutable::parse('2027-01-05T09:00:00Z');
    $this->travelTo($at);
    $grants = Mockery::mock(TenantMembershipGrantBasis::class);
    $grants->shouldReceive('intervals')->andReturn([]);
    $this->app->instance(TenantMembershipGrantBasis::class, $grants);
    $memberships = app(TenantMembershipService::class);
    $employment = app(EmploymentService::class);
    $tenant = $this->tenant->id;
    $user = $this->user->id;
    $employee = $this->employee->id;
    $primary = DB::connection();
    $observer = DB::build([...config('database.connections.pgsql'), 'name' => 'membership-link-discovery-test']);
    $observer->statement("SET lock_timeout TO '200ms'");
    $observations = 0;
    expect(DB::scalar('SHOW transaction_isolation'))->toBe('read committed');
    DB::listen(function (QueryExecuted $event) use ($primary, $observer, $memberships, $tenant, $user, $employee, &$observations): void {
        if ($event->connection === $primary && str_starts_with($event->sql, 'select "user_id" from "tenant_memberships"')
            && ++$observations === 1) {
            membershipOtherSession($observer, fn () => $memberships->link($tenant, $user, $employee));
        }
    });

    try {
        $employment->start($tenant, $employee, $at->subDay(), null, $this->evidence->id, ['contract_type' => 'full_time']);
        expect($observations)->toBe(4)
            ->and(TenantMembership::query()->sole()->state->value)->toBe('active')
            ->and(DB::table('employment_periods')->count())->toBe(1);
    } finally {
        $observer->disconnect();
    }
});
