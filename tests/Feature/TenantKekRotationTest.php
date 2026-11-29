<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Contracts\TenantKekRotationAuthority;
use App\Exceptions\CorruptedEncryptedAttributeException;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\OnboardingFormSubmission;
use App\Models\OnboardingFormTemplate;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Services\EmployeeDocumentStorageService;
use App\Services\PersonnelEvidence\RetentionRule;
use App\Services\RuntimeHeartbeatService;
use App\Services\TenantFilePublication;
use App\Services\TenantKekReference;
use App\Services\TenantKekRegistry;
use App\Services\TenantKekRotationPlan;
use App\Services\TenantProvisioner;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ManagesGlobalIdentityFixture;
use Tests\Support\RebuildsTestDatabase;

uses(RebuildsTestDatabase::class, ManagesGlobalIdentityFixture::class)->group('serial');

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir().'/secpal-tenant-kek-'.bin2hex(random_bytes(12));
    mkdir($this->directory, 0700);
    $this->sourcePath = $this->directory.'/old.key';
    $this->targetPath = $this->directory.'/new.key';
    $this->authorityId = (string) Str::uuid();
    $this->source = syntheticTenantKek($this->sourcePath, $this->authorityId, 1);
    $this->target = syntheticTenantKek($this->targetPath, $this->authorityId, 2);
    $this->operation = (string) Str::uuid();
    $this->plan = new TenantKekRotationPlan($this->operation, $this->source, $this->target, $this->sourcePath, $this->targetPath);

    TenantKey::setKekPath($this->sourcePath);
    app()->instance(TenantKekReference::class, $this->source);
    $this->first = app(TenantProvisioner::class)->create('First tenant');
    $this->second = app(TenantProvisioner::class)->create('Second tenant');
    $this->person = Person::factory()->create([
        'tenant_id' => $this->first->tenant_id,
        'email_plain' => 'synthetic@example.test',
        'note_enc' => 'Synthetic note',
    ]);
});

afterEach(function (): void {
    TenantKey::setKekPath(null);
    (new Filesystem)->deleteDirectory($this->directory);
});

test('clean setup and rewrap preserve independent tenant keys and business ciphertext', function (): void {
    $personEnvelope = $this->person->fresh()->getRawOriginal();
    $firstDek = $this->first->unwrapDek();
    $firstIndex = $this->first->generateBlindIndex('same');
    $secondDek = $this->second->unwrapDek();
    expect($this->first->id)->not->toBe((string) $this->first->tenant_id)
        ->and($this->first->tenant->id)->toBe($this->first->tenant_id)
        ->and(Tenant::query()->count())->toBe(2)
        ->and($firstDek)->not->toBe($secondDek)
        ->and($firstIndex)->not->toBe($this->second->generateBlindIndex('same'));

    $this->artisan('keys:rotate-kek', ['operation' => $this->operation])->assertFailed();
    approveTenantKekPlan($this->plan);
    $this->artisan('keys:rotate-kek', ['operation' => $this->operation])
        ->expectsOutput('Tenant KEK rewrap committed.')
        ->assertSuccessful();
    $this->artisan('keys:rotate-kek', ['operation' => $this->operation])
        ->expectsOutput('Tenant KEK rewrap was already committed.')
        ->assertSuccessful();

    expect(fn () => $this->first->unwrapDek())->toThrow(RuntimeException::class, 'does not match the committed generation');
    app(RuntimeHeartbeatService::class)->recordSchedulerHeartbeat();
    $this->getJson('/health/ready')->assertServiceUnavailable();
    expect(hash_file('sha256', $this->sourcePath))->toBe($this->source->fingerprint)
        ->and(hash_file('sha256', $this->targetPath))->toBe($this->target->fingerprint);

    TenantKey::setKekPath($this->targetPath);
    app()->instance(TenantKekReference::class, $this->target);
    $this->getJson('/health/ready')->assertOk();
    $newKey = $this->first->fresh();
    expect($newKey->dek_nonce)->not->toBe($this->first->dek_nonce)
        ->and($newKey->idx_nonce)->not->toBe($this->first->idx_nonce)
        ->and($newKey->key_version)->toBe($this->first->key_version)
        ->and($newKey->kek_generation)->toBe(2)
        ->and($this->first->unwrapDek())->toBe($firstDek)
        ->and($this->second->unwrapDek())->toBe($secondDek)
        ->and($newKey->generateBlindIndex('same'))->toBe($firstIndex)
        ->and($this->person->fresh()->getRawOriginal())->toBe($personEnvelope)
        ->and($this->person->fresh()->note_enc)->toBe('Synthetic note');
});

test('an interrupted rewrap rolls back prior updates and permits the approved retry', function (): void {
    approveTenantKekPlan($this->plan);
    $original = DB::table('tenant_keys')->orderBy('id')->get()->toArray();
    $updates = 0;
    $interrupt = true;
    TenantKey::updated(static function () use (&$updates, &$interrupt): void {
        if ($interrupt && ++$updates === 1) {
            throw new RuntimeException('Synthetic interruption before commit.');
        }
    });

    expect(fn () => app(TenantKekRegistry::class)->rotate($this->operation))
        ->toThrow(RuntimeException::class, 'Synthetic interruption before commit.');
    expect($updates)->toBe(1)
        ->and(DB::table('tenant_keys')->orderBy('id')->get()->toArray())->toEqual($original)
        ->and(DB::table('tenant_kek_generations')->count())->toBe(1)
        ->and($this->person->fresh()->note_enc)->toBe('Synthetic note');

    $interrupt = false;
    expect(app(TenantKekRegistry::class)->rotate($this->operation))->toBeTrue();
});

test('a lost acknowledgement reconciles the committed transition without another rewrap', function (): void {
    approveTenantKekPlan($this->plan);
    $interrupt = true;
    TenantKey::updated(static function () use (&$interrupt): void {
        if ($interrupt) {
            $interrupt = false;
            DB::afterCommit(static function (): never {
                throw new RuntimeException('Synthetic interruption after commit.');
            });
        }
    });

    $this->artisan('keys:rotate-kek', ['operation' => $this->operation])
        ->expectsOutputToContain('was not confirmed')
        ->assertFailed();
    $committed = $this->first->fresh()->dek_wrapped;
    expect(DB::table('tenant_kek_state')->value('generation'))->toBe(2)
        ->and(app(TenantKekRegistry::class)->rotate($this->operation))->toBeFalse()
        ->and($this->first->fresh()->dek_wrapped)->toBe($committed);
});

test('losing the maintenance process before commit leaves the old generation usable', function (): void {
    $original = DB::table('tenant_keys')->orderBy('id')->get()->toArray();
    $worker = tenantKekWorker('interrupt', $this->first->tenant_id, $this->source, $this->sourcePath, $this->plan);
    try {
        $worker->start();
        expect($worker->waitUntil(static fn (string $type, string $buffer): bool => $type === Process::OUT && str_contains($buffer, 'ROW_WRITTEN')))
            ->toBeTrue();
        expect(DB::table('tenant_kek_state')->value('generation'))->toBe(1)
            ->and(DB::table('tenant_keys')->orderBy('id')->get()->toArray())->toEqual($original);
    } finally {
        $worker->stop(0, 9);
    }

    expect($this->person->fresh()->note_enc)->toBe('Synthetic note')
        ->and(DB::table('tenant_kek_generations')->count())->toBe(1)
        ->and(DB::table('tenant_keys')->orderBy('id')->get()->toArray())->toEqual($original);
    approveTenantKekPlan($this->plan);
    expect(app(TenantKekRegistry::class)->rotate($this->operation))->toBeTrue();
});

test('wrong key files and tenant or purpose substitutions fail closed', function (): void {
    TenantKey::setKekPath($this->targetPath);
    expect(fn () => $this->first->unwrapDek())->toThrow(RuntimeException::class, 'Exact Tenant KEK generation is unavailable');
    TenantKey::setKekPath($this->directory.'/absent.key');
    expect(fn () => $this->first->unwrapDek())->toThrow(RuntimeException::class, 'Exact Tenant KEK generation is unavailable');
    TenantKey::setKekPath($this->sourcePath);

    $this->first->forceFill(['dek_nonce' => $this->second->dek_nonce, 'dek_wrapped' => $this->second->dek_wrapped]);
    expect(fn () => $this->first->unwrapDek())->toThrow(CorruptedEncryptedAttributeException::class);
    $this->first->forceFill(['dek_nonce' => $this->first->idx_nonce, 'dek_wrapped' => $this->first->idx_wrapped]);
    expect(fn () => $this->first->unwrapDek())->toThrow(CorruptedEncryptedAttributeException::class);
    $this->first->forceFill(['kek_generation' => 2]);
    expect(fn () => $this->first->unwrapDek())->toThrow(CorruptedEncryptedAttributeException::class);

    approveTenantKekPlan(new TenantKekRotationPlan($this->operation, $this->source, $this->target, $this->targetPath, $this->sourcePath));
    expect(fn () => app(TenantKekRegistry::class)->rotate($this->operation))->toThrow(RuntimeException::class, 'Exact Tenant KEK generation is unavailable')
        ->and(DB::table('tenant_kek_state')->value('generation'))->toBe(1);
});

test('requires canonical decimal generation metadata at the runtime boundary', function (): void {
    app()->forgetInstance(TenantKekReference::class);
    (new App\Providers\AppServiceProvider(app()))->register();
    config([
        'app.tenant_kek_id' => $this->source->id,
        'app.tenant_kek_generation' => true,
        'app.tenant_kek_fingerprint' => $this->source->fingerprint,
    ]);
    expect(fn () => app(TenantKekReference::class))->toThrow(RuntimeException::class, 'Invalid Tenant KEK reference.');
    config(['app.tenant_kek_generation' => '1']);
    expect(app(TenantKekReference::class)->matches($this->source))->toBeTrue();
});

test('committed generation history rejects republishing old material and supports exact snapshot recovery', function (): void {
    $sourceStore = Storage::fake('local');
    $employee = Employee::factory()->create(['tenant_id' => $this->first->tenant_id]);
    $template = OnboardingFormTemplate::factory()->create(['tenant_id' => $employee->tenant_id]);
    $submission = OnboardingFormSubmission::factory()->create([
        'employee_id' => $employee->id,
        'form_template_id' => $template->id,
        'form_data' => ['health' => 'Synthetic snapshot form entry'],
    ]);
    $storage = app(EmployeeDocumentStorageService::class);
    $stored = $storage->store(UploadedFile::fake()->createWithContent('synthetic.pdf', 'Synthetic snapshot file entry'), $employee, static fn (array $metadata): array => $metadata);
    $document = EmployeeDocument::factory()->create([
        'employee_id' => $employee->id,
        'uploaded_by' => null,
        'file_path' => $stored['file_path'],
        'title' => 'Synthetic snapshot title',
    ])->refresh();
    DB::table('personnel_evidence_purposes')->insert([
        'id' => (string) Str::uuid7(),
        'tenant_id' => $employee->tenant_id,
        'employee_id' => $employee->id,
        'document_id' => $document->id,
        'rule' => RetentionRule::ReviewedPurpose->value,
        'rule_version' => 'synthetic-snapshot-review',
        'legal_basis' => 'Synthetic approved retention purpose',
        'applicability_reference' => (string) Str::uuid7(),
        'specific_authority_reference' => (string) Str::uuid7(),
        'reviewed_by_membership_id' => (string) Str::uuid7(),
        'source_reviewed_on' => now()->toDateString(),
        'review_due_at' => now()->addMonth(),
    ]);
    $tables = [
        'tenant_kek_generations', 'tenant_kek_state', 'tenants', 'tenant_keys', 'person',
        'employees', 'employee_addresses', 'onboarding_form_templates',
        'onboarding_form_submissions', 'employee_documents', 'personnel_evidence_purposes',
    ];
    $snapshot = [];
    foreach ($tables as $table) {
        $snapshot[$table] = DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->all();
    }
    $snapshotBlob = $sourceStore->get($stored['file_path']);
    expect(json_encode([$snapshot, $snapshotBlob], JSON_THROW_ON_ERROR))
        ->not->toContain('Synthetic snapshot');

    approveTenantKekPlan($this->plan);
    expect(app(TenantKekRegistry::class)->rotate($this->operation))->toBeTrue();

    $reused = new TenantKekReference($this->authorityId, 3, $this->source->fingerprint);
    $secondOperation = (string) Str::uuid();
    approveTenantKekPlan(new TenantKekRotationPlan($secondOperation, $this->target, $reused, $this->targetPath, $this->sourcePath));
    expect(fn () => app(TenantKekRegistry::class)->rotate($secondOperation))->toThrow(RuntimeException::class, 'already been used')
        ->and(DB::table('tenant_kek_generations')->orderBy('generation')->pluck('generation')->all())->toBe([1, 2]);

    TenantKey::setKekPath($this->targetPath);
    app()->instance(TenantKekReference::class, $this->target);
    expect($submission->fresh()->form_data)->toBe(['health' => 'Synthetic snapshot form entry'])
        ->and(DB::transaction(fn () => $storage->retrieve($document)))->toBe('Synthetic snapshot file entry')
        ->and(Storage::disk('local')->get($stored['file_path']))->toBe($snapshotBlob);

    $restoreSchema = 'tenant_restore_'.bin2hex(random_bytes(8));
    $sourceSchema = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$restoreSchema);
    try {
        config(['database.connections.pgsql.search_path' => $restoreSchema]);
        DB::purge();
        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
            ->and(DB::scalar('SELECT current_schema()'))->toBe($restoreSchema);
        foreach ($snapshot as $table => $rows) {
            // The clean migration installs system onboarding templates too.
            if ($table === 'onboarding_form_templates') {
                DB::table($table)->delete();
            }
            DB::table($table)->insert($rows);
        }
        $restoreStore = Storage::build(['driver' => 'local', 'root' => $this->directory.'/restore']);
        Storage::set('local', $restoreStore);
        expect($snapshotBlob)->toBeString();
        expect($restoreStore->put($stored['file_path'], $snapshotBlob))->toBeTrue();
        TenantKey::setKekPath($this->sourcePath);
        app()->instance(TenantKekReference::class, $this->source);

        $restoreDocument = EmployeeDocument::query()->findOrFail($document->id);
        expect(app(TenantKekRegistry::class)->verifyTenantInventory())->toBe(2)
            ->and(Person::query()->findOrFail($this->person->id)->note_enc)->toBe('Synthetic note')
            ->and(OnboardingFormSubmission::query()->findOrFail($submission->id)->form_data)->toBe(['health' => 'Synthetic snapshot form entry'])
            ->and($restoreDocument->title)->toBe('Synthetic snapshot title')
            ->and(DB::transaction(fn () => $storage->retrieve($restoreDocument)))->toBe('Synthetic snapshot file entry');

        TenantKey::setKekPath($this->targetPath);
        expect(fn () => DB::transaction(fn () => $storage->retrieve($restoreDocument)))->toThrow(RuntimeException::class, 'Exact Tenant KEK generation is unavailable');
    } finally {
        Storage::set('local', $sourceStore);
        DB::purge();
        config(['database.connections.pgsql.search_path' => $sourceSchema]);
        DB::statement('DROP SCHEMA '.$restoreSchema.' CASCADE');
    }
});

test('upload cleanup waits for an independent publishing transaction to settle', function (bool $commit): void {
    $root = $this->directory.'/objects';
    Storage::set('local', Storage::build(['driver' => 'local', 'root' => $root]));
    $employee = Employee::factory()->create(['tenant_id' => $this->first->tenant_id]);
    $storage = app(EmployeeDocumentStorageService::class);
    $stored = $storage->store(UploadedFile::fake()->createWithContent('synthetic.pdf', 'Synthetic upload'), $employee, static fn (array $metadata): array => $metadata);
    $file = ['path' => $stored['file_path'], 'root' => $root];
    $worker = tenantKekWorker('reconcile-file', $this->first->tenant_id, $this->source, $this->sourcePath, file: $file);
    $rollback = new RuntimeException('Synthetic rollback before commit.');

    try {
        try {
            app(TenantFilePublication::class)->atPath($file['path'], function () use ($employee, $file, $worker, $commit, $rollback): void {
                EmployeeDocument::factory()->create([
                    'employee_id' => $employee->id,
                    'uploaded_by' => null,
                    'file_path' => $file['path'],
                ]);
                assertTenantKekWorkerBlocked($worker);
                if (! $commit) {
                    throw $rollback;
                }
            });
        } catch (RuntimeException $exception) {
            if ($exception !== $rollback) {
                throw $exception;
            }
        }

        expect($worker->wait())->toBe(0)
            ->and(Storage::disk('local')->exists($file['path']))->toBe($commit)
            ->and(EmployeeDocument::query()->where('file_path', $file['path'])->exists())->toBe($commit);
    } finally {
        $worker->stop();
    }
})->with([true, false]);

test('file reconciliation refuses a caller transaction with a stale snapshot', function (): void {
    DB::transaction(function (): void {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        expect(fn () => app(TenantFilePublication::class)->reconcile('synthetic-path', static function (): never {
            throw new LogicException('Cleanup must not run.');
        }))->toThrow(RuntimeException::class, 'File cleanup requires a fresh PostgreSQL snapshot.');
    });
});

test('independent read and provisioning sessions wait for rewrap and use the committed generation', function (): void {
    approveTenantKekPlan($this->plan);
    $workers = [
        tenantKekWorker('read', $this->first->tenant_id, $this->source, $this->sourcePath),
        tenantKekWorker('create', $this->first->tenant_id, $this->target, $this->targetPath),
    ];
    $observe = true;
    TenantKey::updated(static function () use ($workers, &$observe): void {
        if ($observe) {
            $observe = false;
            foreach ($workers as $worker) {
                assertTenantKekWorkerBlocked($worker);
            }
        }
    });

    try {
        expect(app(TenantKekRegistry::class)->rotate($this->operation))->toBeTrue()
            ->and($workers[0]->wait())->toBe(0)
            ->and($workers[1]->wait())->toBe(0)
            ->and(Tenant::query()->count())->toBe(3)
            ->and(TenantKey::query()->distinct()->pluck('kek_generation')->all())->toBe([2]);
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }
    }
});

test('an independent transaction with domain locks cannot wait for an exclusive key lease', function (): void {
    $worker = tenantKekWorker('nested-read', $this->first->tenant_id, $this->source, $this->sourcePath);

    try {
        app(TenantKekRegistry::class)->withLease(static function () use ($worker): void {
            expect($worker->run())->toBe(0);
        }, exclusive: true);
    } finally {
        $worker->stop();
    }
});

test('a nested key read reuses its exclusive lease with an independent waiter', function (): void {
    $worker = tenantKekWorker('wait-for-key-lease', $this->first->tenant_id, $this->source, $this->sourcePath);
    $dek = $this->first->unwrapDek();

    try {
        app(TenantKekRegistry::class)->withLease(function () use ($worker, $dek): void {
            assertTenantKekWorkerBlocked($worker);
            expect($this->first->unwrapDek())->toBe($dek);
        }, exclusive: true);
        expect($worker->wait())->toBe(0);
    } finally {
        $worker->stop();
        sodium_memzero($dek);
    }
});

test('HTTP key lease contention returns a retryable response after rollback', function (): void {
    $worker = tenantKekWorker('http-key-contention', $this->first->tenant_id, $this->source, $this->sourcePath);
    try {
        app(TenantKekRegistry::class)->withLease(
            static fn () => expect($worker->run())->toBe(0),
            exclusive: true,
        );
    } finally {
        $worker->stop();
    }
});

test('DEK rotation waits for an independent encrypted writer and rejects an obsolete prepared write', function (): void {
    $tenant = $this->first->tenant_id;
    $worker = tenantKekWorker('rotate-dek', $tenant, $this->source, $this->sourcePath);
    $pending = new Person(['tenant_id' => $tenant]);
    $pending->email_plain = 'pending@example.test';
    $stale = new Person(['tenant_id' => $tenant]);
    $stale->email_plain = 'stale@example.test';
    $pending->note_plain = 'Committed before rotation';
    Person::created(static function (Person $created) use ($pending, $worker): void {
        if ($created === $pending) {
            assertTenantKekWorkerBlocked($worker);
        }
    });

    try {
        expect($pending->save())->toBeTrue()
            ->and($worker->wait())->toBe(0)
            ->and($this->first->fresh()->key_version)->toBe(2)
            ->and($pending->fresh()->note_enc)->toBe('Committed before rotation');
        expect(fn () => $stale->save())->toThrow(RuntimeException::class, 'Tenant DEK changed before persistence.');
        expect(Person::query()->where('tenant_id', $tenant)->count())->toBe(2);
    } finally {
        $worker->stop();
    }
});

function approveTenantKekPlan(TenantKekRotationPlan $plan): void
{
    app()->instance(TenantKekRotationAuthority::class, new class($plan) implements TenantKekRotationAuthority
    {
        public function __construct(private TenantKekRotationPlan $plan) {}

        public function approvedPlan(string $operationId): TenantKekRotationPlan
        {
            return $this->plan;
        }
    });
}

function syntheticTenantKek(string $path, string $id, int $generation): TenantKekReference
{
    $key = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
    try {
        file_put_contents($path, $key);
        chmod($path, 0400);

        return new TenantKekReference($id, $generation, hash('sha256', $key));
    } finally {
        sodium_memzero($key);
    }
}

/** @param array{path: string, root: string}|null $file */
function tenantKekWorker(
    string $operation,
    int $tenant,
    TenantKekReference $reference,
    string $path,
    ?TenantKekRotationPlan $maintenance = null,
    ?array $file = null,
): Process {
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $db = Illuminate\Support\Facades\DB::connection();
        $db->statement("SET statement_timeout = '12s'");
        echo $db->scalar('SELECT pg_backend_pid()').PHP_EOL;

        if ($argv[1] === 'reconcile-file') {
            $storage = Illuminate\Support\Facades\Storage::class;
            $storage::set('local', $storage::build(['driver' => 'local', 'root' => $argv[4]]));
            $app->make(App\Services\EmployeeDocumentStorageService::class)->deleteUnreferenced($argv[3], new RuntimeException('Synthetic unknown commit.'));
            exit(0);
        }

        if ($argv[1] === 'rotate-dek') {
            exit(Illuminate\Support\Facades\Artisan::call('keys:rotate-dek', ['tenant' => $argv[2]]));
        }

        if ($argv[1] === 'wait-for-key-lease') {
            $app->make(App\Services\TenantKekRegistry::class)->withLease(static fn (): null => null, exclusive: true);
            exit(0);
        }

        if ($argv[1] === 'http-key-contention') {
            $app->make(Illuminate\Routing\Router::class)->get('/v1/test-key-lease', static function () use ($db, $argv): void {
                $db->transaction(static function () use ($argv): void {
                    App\Models\TenantKey::forTenant((int) $argv[2])->unwrapDek();
                });
            });
            $request = Illuminate\Http\Request::create('/v1/test-key-lease', server: ['HTTP_ACCEPT' => 'application/json']);
            $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
            exit($response->getStatusCode() === 503 && $response->headers->has('Retry-After') && $db->transactionLevel() === 0 ? 0 : 1);
        }

        if ($argv[1] === 'nested-read') {
            try {
                $db->transaction(function () use ($db, $argv): void {
                    $db->table('person')->where('tenant_id', (int) $argv[2])->lockForUpdate()->first();
                    App\Models\TenantKey::forTenant((int) $argv[2])->unwrapDek();
                });
            } catch (RuntimeException $error) {
                exit($error->getMessage() === 'Tenant key maintenance is in progress.' ? 0 : 1);
            }
            exit(1);
        }

        if ($argv[1] === 'interrupt') {
            $source = $app->make(App\Services\TenantKekReference::class);
            $target = new App\Services\TenantKekReference($source->id, 2, $argv[4]);
            $plan = new App\Services\TenantKekRotationPlan($argv[3], $source, $target, getenv('KEK_PATH'), $argv[5]);
            $app->instance(App\Contracts\TenantKekRotationAuthority::class, new class($plan) implements App\Contracts\TenantKekRotationAuthority {
                public function __construct(private App\Services\TenantKekRotationPlan $plan) {}
                public function approvedPlan(string $operationId): App\Services\TenantKekRotationPlan
                {
                    throw_unless($this->plan->operationId === $operationId);
                    return $this->plan;
                }
            });
            App\Models\TenantKey::updated(static function (): never {
                echo 'ROW_WRITTEN'.PHP_EOL;
                sleep(15);
                throw new RuntimeException('The qualification harness did not interrupt the process.');
            });
            $app->make(App\Services\TenantKekRegistry::class)->rotate($argv[3]);
            exit(1);
        }

        if ($argv[1] === 'read') {
            try {
                App\Models\TenantKey::forTenant((int) $argv[2])->unwrapDek();
            } catch (RuntimeException $e) {
                exit($e->getMessage() === 'Configured Tenant KEK does not match the committed generation.' ? 0 : 1);
            }
            exit(1);
        }
        exit($app->make(App\Services\TenantProvisioner::class)->create('Concurrent tenant')->kek_generation === 2 ? 0 : 1);
        PHP;

    $arguments = [PHP_BINARY, '-r', $code, $operation, (string) $tenant];
    if ($maintenance !== null) {
        array_push($arguments, $maintenance->operationId, $maintenance->to->fingerprint, $maintenance->targetPath);
    }
    if ($file !== null) {
        array_push($arguments, $file['path'], $file['root']);
    }

    return new Process($arguments, base_path(), [
        'APP_ENV' => 'testing',
        'APP_KEY' => config()->string('app.key'),
        'DB_CONNECTION' => 'pgsql',
        'SECPAL_TEST_DATABASE' => config()->string('database.connections.pgsql.database'),
        'SECPAL_TEST_SCHEMA' => config()->string('database.connections.pgsql.search_path'),
        'KEK_PATH' => $path,
        'TENANT_KEK_ID' => $reference->id,
        'TENANT_KEK_GENERATION' => (string) $reference->generation,
        'TENANT_KEK_FINGERPRINT' => $reference->fingerprint,
    ], timeout: 18);
}

function assertTenantKekWorkerBlocked(Process $worker): void
{
    $worker->start();
    expect($worker->waitUntil(static fn (string $type, string $buffer): bool => $type === Process::OUT && ctype_digit(trim($buffer))))->toBeTrue();
    $pid = (int) trim($worker->getOutput());
    $deadline = microtime(true) + 4;
    do {
        $blocked = DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_locks WHERE pid = ? AND locktype = 'advisory' AND NOT granted)", [$pid]);
        if (! $blocked) {
            usleep(10_000);
        }
    } while (! $blocked && microtime(true) < $deadline);
    expect($blocked)->toBeTrue();
}
