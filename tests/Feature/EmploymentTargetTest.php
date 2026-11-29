<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Contracts\TenantMembershipGrantBasis;
use App\Exceptions\EmploymentTermsWriteException;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Employment\EmploymentTermsVersion;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\EmploymentSchema;
use App\Services\EmploymentService;
use App\Services\PersonnelEvidence\PersonnelEvidenceSchema;
use App\Services\TenantMembershipSchema;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses()->group('serial');

beforeEach(function (): void {
    $this->schema = 'employment_'.bin2hex(random_bytes(8));
    $this->originalSearchPath = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$this->schema);
    config(['database.connections.pgsql.search_path' => $this->schema]);
    DB::purge();

    expect(migrateBeforeTenantActivation())->toBe(0)
        ->and(Schema::hasTable('employment_periods'))->toBeFalse();
    app(EmploymentSchema::class)->apply();
    app(TenantMembershipSchema::class)->apply();
    app(PersonnelEvidenceSchema::class)->apply();
    $this->app->instance(TenantMembershipGrantBasis::class, Mockery::mock(TenantMembershipGrantBasis::class));
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();
    $this->tenant = Tenant::factory()->create();
    $this->employee = Employee::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => null]);
    $this->evidence = EmployeeDocument::factory()->contract()->create(['employee_id' => $this->employee->id, 'uploaded_by' => null]);
    $this->employment = app(EmploymentService::class);
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
    DB::purge();
    config(['database.connections.pgsql.search_path' => $this->originalSearchPath]);
    DB::statement('DROP SCHEMA '.$this->schema.' CASCADE');
});

function employmentTime(string $value): CarbonImmutable
{
    return CarbonImmutable::parse($value.' UTC');
}

/** @return array{contract_type: string, position: string, weekly_hours: int} */
function employmentConditions(): array
{
    return ['contract_type' => 'full_time', 'position' => 'Synthetic private role', 'weekly_hours' => 38];
}

it('keeps rehire and membership basis separate from identity, access and legacy Employee writes', function (): void {
    $legacy = hash('sha256', serialize($this->employee->fresh()->getRawOriginal()));
    $before = User::query()->count();
    $end = employmentTime('2027-06-01');
    $first = $this->employment->start($this->tenant->id, $this->employee->id,
        employmentTime('2027-01-01'), $end, $this->evidence->id, employmentConditions());
    expect($this->employment->basis($this->tenant->id, $this->employee->id, $end))->toBe(['current' => null, 'future' => null])
        ->and($this->employment->termsAt($this->tenant->id, $first->id, $end))->toBeNull();

    $second = $this->employment->start($this->tenant->id, $this->employee->id,
        employmentTime('2027-09-01'), null, $this->evidence->id, employmentConditions());

    expect($this->employment->basis($this->tenant->id, $this->employee->id, employmentTime('2026-12-31'))['future']?->id)->toBe($first->id)
        ->and($this->employment->basis($this->tenant->id, $this->employee->id, $end->subMicrosecond())['current']?->id)->toBe($first->id)
        ->and($this->employment->basis($this->tenant->id, $this->employee->id, $end)['current'])->toBeNull()
        ->and($this->employment->basis($this->tenant->id, $this->employee->id, $end)['future']?->id)->toBe($second->id)
        ->and($this->employment->basis($this->tenant->id, $this->employee->id, employmentTime('2027-09-01'))['current']?->id)->toBe($second->id)
        ->and($second->employee_id)->toBe($first->employee_id)
        ->and(hash('sha256', serialize($this->employee->fresh()->getRawOriginal())))->toBe($legacy)
        ->and(User::query()->count())->toBe($before)
        ->and(Employee::query()->count())->toBe(1);
});

it('resolves future conditions at their exact effective instant and preserves corrected evidence and versions', function (): void {
    $start = employmentTime('2027-01-01');
    $effective = employmentTime('2027-03-01 12:00:00.500123');
    $period = $this->employment->start($this->tenant->id, $this->employee->id, $start, null,
        $this->evidence->id, employmentConditions());
    $amendment = EmployeeDocument::factory()->contract()->create(['employee_id' => $this->employee->id, 'uploaded_by' => null]);
    $initial = $this->employment->termsAt($this->tenant->id, $period->id, $start);
    $future = $this->employment->recordTerms($this->tenant->id, $period->id, $effective, $amendment->id,
        ['contract_type' => 'part_time', 'weekly_hours' => 26.5]);
    $correction = $this->employment->recordTerms($this->tenant->id, $period->id, $effective, $this->evidence->id,
        ['contract_type' => 'part_time', 'weekly_hours' => 24], $future->id);

    expect($this->employment->termsAt($this->tenant->id, $period->id, $start->subMicrosecond()))->toBeNull()
        ->and($this->employment->termsAt($this->tenant->id, $period->id, $effective->subMicrosecond())?->id)->toBe($initial?->id)
        ->and($this->employment->termsAt($this->tenant->id, $period->id, $effective)?->id)->toBe($correction->id)
        ->and($this->employment->version($this->tenant->id, $period->id, $future->id)->evidence_id)->toBe($amendment->id)
        ->and($future->fresh()->conditions()['weekly_hours'])->toBe(26.5)
        ->and($initial?->conditions()['position'])->toBe('Synthetic private role')
        ->and(DB::table('employment_terms_versions')->where('id', $initial?->id)->value('conditions_enc'))->not->toContain('Synthetic private role')
        ->and($initial?->toArray())->not->toHaveKey('conditions_enc')
        ->and(fn () => $this->employment->recordTerms($this->tenant->id, $period->id, $effective, $this->evidence->id,
            employmentConditions(), $future->id))->toThrow(EmploymentTermsWriteException::class, '23514');
});

it('rejects cross-tenant period operations and evidence for a different employee', function (): void {
    $otherTenant = Tenant::factory()->create();
    $otherEmployee = Employee::factory()->create(['tenant_id' => $otherTenant->id]);
    $otherEvidence = EmployeeDocument::factory()->contract()->create(['employee_id' => $otherEmployee->id, 'uploaded_by' => null]);
    $start = employmentTime('2027-01-01');
    $period = $this->employment->start($this->tenant->id, $this->employee->id, $start, null,
        $this->evidence->id, employmentConditions());

    expect(fn () => $this->employment->start($this->tenant->id, $otherEmployee->id, $start, null,
        $otherEvidence->id, employmentConditions()))->toThrow(ModelNotFoundException::class)
        ->and($this->employment->termsAt($otherTenant->id, $period->id, $start))->toBeNull()
        ->and(fn () => $this->employment->recordTerms($this->tenant->id, $period->id, $start->addDay(),
            $otherEvidence->id, employmentConditions()))->toThrow(EmploymentTermsWriteException::class, '23503')
        ->and(fn () => DB::table('employment_periods')->where('id', $period->id)->update([
            'confirmed_end_at' => $start->addDays(2)->toIso8601String(), 'end_evidence_id' => $otherEvidence->id,
        ]))->toThrow(QueryException::class, '23514')
        ->and($period->fresh()->valid_until)->toBeNull();
});

it('serializes overlapping period writes in PostgreSQL across independent sessions', function (): void {
    $observer = DB::build(config('database.connections.pgsql'));
    $observer->statement("SET lock_timeout TO '250ms'");

    try {
        $overlap = DB::transaction(function () use ($observer): array {
            $period = $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-01-01'), null,
                $this->evidence->id, employmentConditions());
            $overlap = [...$period->getAttributes(), 'id' => Str::uuid()->toString(), 'valid_from' => '2027-03-01T00:00:00Z'];
            unset($overlap['valid_until'], $overlap['effective_range']);
            expect(fn () => $observer->table('employment_periods')->insert($overlap))->toThrow(QueryException::class, '55P03');

            return $overlap;
        });
        expect(fn () => $observer->table('employment_periods')->insert($overlap))->toThrow(QueryException::class, '23P01')
            ->and(fn () => $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-02-01'),
                employmentTime('2027-05-01'), $this->evidence->id, employmentConditions()))->toThrow(EmploymentTermsWriteException::class, '23P01');
    } finally {
        $observer->disconnect();
    }
});

it('requires initial terms at commit and forbids rewriting durable terms', function (): void {
    $period = $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-01-01'), employmentTime('2027-03-01'),
        $this->evidence->id, employmentConditions());
    $missingTerms = [...$period->getAttributes(), 'id' => Str::uuid()->toString(),
        'valid_from' => '2027-04-01T00:00:00Z', 'contractual_valid_until' => null];
    unset($missingTerms['valid_until'], $missingTerms['effective_range']);

    expect(fn () => DB::table('employment_periods')->insert($missingTerms))->toThrow(QueryException::class, '23503')
        ->and(fn () => DB::table('employment_terms_versions')->where('employment_period_id', $period->id)
            ->update(['evidence_id' => $this->evidence->id]))->toThrow(QueryException::class, '23514')
        ->and(fn () => DB::statement('TRUNCATE employment_terms_versions CASCADE'))->toThrow(QueryException::class, '23514');
});

it('retains the original agreed boundary and requires verification to change the effective end', function (): void {
    $agreed = employmentTime('2027-06-01');
    $period = $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-01-01'), $agreed,
        $this->evidence->id, employmentConditions());
    $historicCalculation = employmentTime('2027-05-01');
    $recorded = $this->employment->termsAt($this->tenant->id, $period->id, $historicCalculation);
    $earlier = employmentTime('2027-04-01');
    expect(fn () => DB::table('employment_periods')->where('id', $period->id)->update([
        'contractual_valid_until' => $earlier->toIso8601String(),
    ]))->toThrow(QueryException::class, '23514')
        ->and(fn () => DB::table('employment_periods')->where('id', $period->id)->update([
            'confirmed_end_at' => $earlier->toIso8601String(), 'end_evidence_id' => $this->evidence->id,
        ]))->toThrow(QueryException::class, '23514')
        ->and($period->fresh()->valid_until)->toEqual($agreed)
        ->and($this->employment->endHistory($this->tenant->id, $period->id))->toBeEmpty()
        ->and($this->employment->termsAt($this->tenant->id, $period->id, $historicCalculation)->id)->toBe($recorded->id)
        ->and($this->employment->version($this->tenant->id, $period->id, $recorded->id)->evidence_id)->toBe($this->evidence->id)
        ->and(fn () => DB::table('employees')->where('id', $this->employee->id)->delete())->toThrow(QueryException::class, '23001')
        ->and(fn () => DB::statement('TRUNCATE employment_period_ends CASCADE'))->toThrow(QueryException::class, '23514');
});

it('requires the initial terms anchor to reference an original rather than a correction', function (): void {
    $period = $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-01-01'),
        employmentTime('2027-05-01'), $this->evidence->id, employmentConditions());
    $original = (array) DB::table('employment_terms_versions')->where('id', $period->initial_terms_id)->sole();
    unset($original['recorded_at']);
    $newPeriodId = (string) Str::uuid7();
    $originalId = (string) Str::uuid7();
    $correctionId = (string) Str::uuid7();
    $nextStart = '2027-05-01T00:00:00Z';

    expect(fn () => DB::transaction(function () use ($period, $original, $newPeriodId, $originalId, $correctionId, $nextStart): void {
        $new = [...$period->getAttributes(), 'id' => $newPeriodId,
            'initial_terms_id' => $correctionId, 'valid_from' => $nextStart, 'contractual_valid_until' => null];
        unset($new['valid_until'], $new['effective_range']);
        DB::table('employment_periods')->insert($new);
        $terms = [...$original, 'employment_period_id' => $newPeriodId, 'effective_from' => $nextStart];
        DB::table('employment_terms_versions')->insert([...$terms, 'id' => $originalId]);
        DB::table('employment_terms_versions')->insert([...$terms, 'id' => $correctionId, 'replaces_id' => $originalId]);
    }))->toThrow(QueryException::class, '23514');
});

it('keeps plaintext conditions out of captured encryption failure arguments', function (): void {
    $previous = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');
    TenantKey::setKekPath(getTestKekPath().'.missing');

    try {
        $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-01-01'), null,
            $this->evidence->id, employmentConditions());
        $this->fail('A missing key must abort starting employment.');
    } catch (Throwable $failure) {
        $seen = new SplObjectStorage;
        $containsPlaintext = function (mixed $value) use (&$containsPlaintext, $seen): bool {
            if (is_string($value)) {
                return str_contains($value, 'Synthetic private role');
            }
            if (is_array($value)) {
                return array_any($value, $containsPlaintext);
            }
            if ($value instanceof Closure && ! $seen->contains($value)) {
                $seen->attach($value);

                return $containsPlaintext((new ReflectionFunction($value))->getStaticVariables());
            }

            return false;
        };

        do {
            expect($containsPlaintext($failure->getMessage()))->toBeFalse()
                ->and($containsPlaintext($failure->getTrace()))->toBeFalse();
        } while (($failure = $failure->getPrevious()) !== null);
    } finally {
        TenantKey::setKekPath(getTestKekPath());
        ini_set('zend.exception_ignore_args', $previous);
    }

    expect(DB::table('employment_periods')->count())->toBe(0);
});

it('returns validation messages without retaining private terms in the validator', function (): void {
    $conditions = [...employmentConditions(), 'contract_type' => 'unsupported'];

    try {
        $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-01-01'), null,
            $this->evidence->id, $conditions);
        $this->fail('Invalid employment conditions must fail.');
    } catch (ValidationException $failure) {
        expect($failure->errors())->toHaveKey('conditions.contract_type')
            ->and($failure->validator->getData())->toBe([]);
    }
});

it('reports the constraint state from a deferred commit failure without retaining its cause', function (): void {
    $event = 'eloquent.creating: '.EmploymentTermsVersion::class;
    $events = EmploymentTermsVersion::getEventDispatcher();
    $events->listen($event, static fn (): bool => false);

    try {
        $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-01-01'), null,
            $this->evidence->id, employmentConditions());
        $this->fail('Committing a period without its first terms must fail.');
    } catch (EmploymentTermsWriteException $failure) {
        expect($failure->sqlState)->toBe('23503')->and($failure->getPrevious())->toBeNull();
    } finally {
        $events->forget($event);
    }

    expect(DB::table('employment_periods')->count())->toBe(0);
});

it('lets the caller transaction retry a stale PostgreSQL snapshot', function (): void {
    $period = $this->employment->start($this->tenant->id, $this->employee->id, employmentTime('2027-01-01'), null,
        $this->evidence->id, employmentConditions());
    $observer = DB::build(config('database.connections.pgsql'));
    $attempts = 0;

    try {
        $revision = DB::transaction(function () use ($period, $observer, &$attempts): EmploymentTermsVersion {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $attempts++;
            if ($attempts === 1) {
                DB::table('employment_periods')->where('id', $period->id)->sole();
                $observer->table('employment_periods')->where('id', $period->id)->update(['valid_from' => DB::raw('valid_from')]);
            }

            return $this->employment->recordTerms($this->tenant->id, $period->id, employmentTime('2027-02-01'),
                $this->evidence->id, employmentConditions());
        }, attempts: 2);
    } finally {
        $observer->disconnect();
    }

    expect($attempts)->toBe(2)
        ->and($revision->employment_period_id)->toBe($period->id)
        ->and(DB::table('employment_terms_versions')->where('employment_period_id', $period->id)->count())->toBe(2);
});
