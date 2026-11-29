<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\Access\AccessScope;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

uses()->group('serial');

function refreshTransactionalEditConcurrencyDatabase(): void
{
    expect(Artisan::call('migrate:fresh', ['--force' => true]))->toBe(0);
    Tests\Support\GlobalIdentityTestFixture::prepare();
}

/** A failed child must terminate here, before Pest can run additional tests. */
function runTransactionalEditChild(Closure $work): never
{
    try {
        $work();
        exit(0);
    } catch (Throwable $exception) {
        fwrite(STDERR, (string) $exception.PHP_EOL);
        exit(1);
    }
}

beforeEach(function (): void {
    refreshTransactionalEditConcurrencyDatabase();
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    cleanupTestKekFile();
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();

    $this->user = User::factory()->create();
    $this->membership = createTenantTestMembership($this->tenant, $this->user, ['customers.read', 'customers.update', 'sites.read']);
    $this->token = issueTenantTestToken($this->user);

    $this->customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,

        'name' => 'Race Baseline',
    ]);
});

afterEach(function (): void {
    refreshTransactionalEditConcurrencyDatabase();
    RefreshDatabaseState::$migrated = false;
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

test('invalid edit validation does not block another tenants database writer', function (): void {
    $otherTenant = Tenant::factory()->create();
    $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id, 'is_active' => true]);
    config(['database.connections.customer_edit_writer' => DB::connection()->getConfig()]);
    $writer = DB::connection('customer_edit_writer');
    $writer->statement("SET lock_timeout = '250ms'");
    $etag = $this->withToken($this->token)->getJson("/v1/customers/{$this->customer->id}")
        ->assertOk()->headers->get('ETag');
    $originalFactory = Validator::getFacadeRoot();
    $factory = clone $originalFactory;
    $attempted = false;
    $factory->resolver(function ($translator, $data, $rules, $messages, $attributes) use ($writer, $otherCustomer, &$attempted): Illuminate\Validation\Validator {
        if (array_key_exists('customer_establishments', $data)) {
            $attempted = true;
            expect($writer->table('customers')
                ->where('tenant_id', $otherCustomer->tenant_id)
                ->where('id', $otherCustomer->id)
                ->update(['is_active' => false]))->toBe(1);
        }

        return new Illuminate\Validation\Validator($translator, $data, $rules, $messages, $attributes);
    });
    Validator::swap($factory);

    try {
        $this->withToken($this->token)->withHeader('If-Match', $etag)
            ->putJson("/v1/customers/{$this->customer->id}/transactional-edit", [
                'customer' => ['name' => 'Must not persist'],
                'customer_establishments' => [[
                    'customer_id' => $this->customer->id,
                    'establishment_id' => 'invalid',
                ]],
            ])->assertUnprocessable();

        expect($attempted)->toBeTrue()
            ->and($this->customer->refresh()->name)->toBe('Race Baseline')
            ->and($otherCustomer->refresh()->is_active)->toBeFalse();
    } finally {
        Validator::swap($originalFactory);
        DB::purge('customer_edit_writer');
    }
});

test('two HTTP edits from one validator cannot both commit', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl is required for transactional edit concurrency evidence.');
    }

    $etag = $this->withToken($this->token)
        ->getJson("/v1/customers/{$this->customer->id}")
        ->assertOk()
        ->headers->get('ETag');
    expect($etag)->toBeString();

    $directory = sys_get_temp_dir().'/transactional-edit-race-'.bin2hex(random_bytes(8));
    if (! mkdir($directory) && ! is_dir($directory)) {
        throw new RuntimeException('Unable to create transactional edit race directory.');
    }

    $release = $directory.'/release';
    $childPids = [];
    DB::disconnect();

    try {
        $blockerPid = pcntl_fork();
        if ($blockerPid === -1) {
            throw new RuntimeException('Unable to fork aggregate-lock holder.');
        }

        if ($blockerPid === 0) {
            runTransactionalEditChild(function () use ($directory, $release): void {
                DB::purge();
                DB::reconnect();
                DB::beginTransaction();
                User::query()->whereKey($this->user->id)->lockForUpdate()->firstOrFail();
                file_put_contents($directory.'/locked', 'yes');
                while (! is_file($release)) {
                    usleep(25_000);
                }
                DB::commit();
            });
        }
        $childPids[] = $blockerPid;

        $deadline = microtime(true) + 10;
        while (! is_file($directory.'/locked') && microtime(true) < $deadline) {
            usleep(25_000);
        }
        expect(is_file($directory.'/locked'))->toBeTrue();

        foreach ([1, 2] as $worker) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Unable to fork transactional edit worker.');
            }

            if ($pid === 0) {
                runTransactionalEditChild(function () use ($directory, $etag, $worker): void {
                    if (function_exists('xdebug_stop_code_coverage')) {
                        xdebug_stop_code_coverage(false);
                    }

                    DB::purge();
                    DB::reconnect();
                    file_put_contents(
                        $directory."/pid-{$worker}",
                        (string) DB::scalar('SELECT pg_backend_pid()'),
                    );

                    $response = $this->withToken($this->token)
                        ->withHeader('If-Match', $etag)
                        ->putJson("/v1/customers/{$this->customer->id}/transactional-edit", [
                            'customer' => ['name' => "Concurrent Winner {$worker}"],
                            'customer_establishments' => [],
                        ]);

                    file_put_contents(
                        $directory."/result-{$worker}",
                        json_encode([
                            'status' => $response->getStatusCode(),
                            'body' => $response->json(),
                        ], JSON_THROW_ON_ERROR),
                    );
                });
            }

            $childPids[] = $pid;
        }

        while ((! is_file($directory.'/pid-1') || ! is_file($directory.'/pid-2'))
            && microtime(true) < $deadline) {
            usleep(25_000);
        }

        DB::purge();
        DB::reconnect();
        $workerPids = [
            (int) file_get_contents($directory.'/pid-1'),
            (int) file_get_contents($directory.'/pid-2'),
        ];
        $bothBlocked = false;
        while (microtime(true) < $deadline) {
            $bothBlocked = DB::table('pg_stat_activity')
                ->whereIn('pid', $workerPids)
                ->where('wait_event_type', 'Lock')
                ->count() === 2;
            if ($bothBlocked) {
                break;
            }
            usleep(25_000);
        }

        expect($bothBlocked)->toBeTrue();
        file_put_contents($release, 'go');

        foreach ($childPids as $pid) {
            expect(pcntl_waitpid($pid, $status))->toBe($pid)
                ->and(pcntl_wifexited($status))->toBeTrue()
                ->and(pcntl_wexitstatus($status))->toBe(0);
        }
        $childPids = [];

        DB::purge();
        DB::reconnect();
        $results = collect([1, 2])->map(
            fn (int $worker): array => json_decode(
                (string) file_get_contents($directory."/result-{$worker}"),
                true,
                512,
                JSON_THROW_ON_ERROR,
            ),
        );

        expect($results->pluck('status')->sort()->values()->all())->toBe([200, 412])
            ->and($results->firstWhere('status', 412)['body'])->toBe([
                'message' => 'The customer edit snapshot is stale.',
                'code' => 'CUSTOMER_EDIT_STALE',
            ])
            ->and($this->customer->refresh()->name)
            ->toBeIn(['Concurrent Winner 1', 'Concurrent Winner 2']);
    } finally {
        if (! is_file($release)) {
            file_put_contents($release, 'go');
        }
        foreach ($childPids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        foreach (glob($directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
        DB::purge();
        DB::reconnect();
    }
});

test('ordinary PATCH and transactional edit use a deadlock-safe customer lock order', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl is required for transactional edit concurrency evidence.');
    }

    $etag = $this->withToken($this->token)
        ->getJson("/v1/customers/{$this->customer->id}")
        ->assertOk()
        ->headers->get('ETag');
    expect($etag)->toBeString();

    $directory = sys_get_temp_dir().'/transactional-patch-race-'.bin2hex(random_bytes(8));
    if (! mkdir($directory) && ! is_dir($directory)) {
        throw new RuntimeException('Unable to create customer PATCH race directory.');
    }

    $release = $directory.'/release';
    $childPids = [];
    DB::disconnect();

    try {
        $patchPid = pcntl_fork();
        if ($patchPid === -1) {
            throw new RuntimeException('Unable to fork customer PATCH worker.');
        }

        if ($patchPid === 0) {
            runTransactionalEditChild(function () use ($directory, $release): void {
                DB::purge();
                DB::reconnect();
                $paused = false;
                DB::listen(function (QueryExecuted $query) use (&$paused, $directory, $release): void {
                    $sql = strtolower($query->sql);
                    if (! $paused
                        && str_contains($sql, 'from "customers"')
                        && str_contains($sql, 'for update')) {
                        $paused = true;
                        file_put_contents($directory.'/patch-locked', 'yes');
                        while (! is_file($release)) {
                            usleep(25_000);
                        }
                    }
                });

                $response = $this->withToken($this->token)
                    ->patchJson("/v1/customers/{$this->customer->id}", [
                        'name' => 'PATCH Winner',
                    ]);
                file_put_contents(
                    $directory.'/patch-result',
                    json_encode(['status' => $response->getStatusCode()], JSON_THROW_ON_ERROR),
                );
            });
        }
        $childPids[] = $patchPid;

        $deadline = microtime(true) + 10;
        while (! is_file($directory.'/patch-locked') && microtime(true) < $deadline) {
            usleep(25_000);
        }
        expect(is_file($directory.'/patch-locked'))->toBeTrue();

        $transactionalPid = pcntl_fork();
        if ($transactionalPid === -1) {
            throw new RuntimeException('Unable to fork transactional edit worker.');
        }

        if ($transactionalPid === 0) {
            runTransactionalEditChild(function () use ($directory, $etag): void {
                if (function_exists('xdebug_stop_code_coverage')) {
                    xdebug_stop_code_coverage(false);
                }

                DB::purge();
                DB::reconnect();
                file_put_contents(
                    $directory.'/transactional-pid',
                    (string) DB::scalar('SELECT pg_backend_pid()'),
                );

                $response = $this->withToken($this->token)
                    ->withHeader('If-Match', $etag)
                    ->putJson("/v1/customers/{$this->customer->id}/transactional-edit", [
                        'customer' => ['name' => 'Transactional Winner'],
                        'customer_establishments' => [],
                    ]);
                file_put_contents(
                    $directory.'/transactional-result',
                    json_encode([
                        'status' => $response->getStatusCode(),
                        'body' => $response->json(),
                    ], JSON_THROW_ON_ERROR),
                );
            });
        }
        $childPids[] = $transactionalPid;

        while (! is_file($directory.'/transactional-pid') && microtime(true) < $deadline) {
            usleep(25_000);
        }
        DB::purge();
        DB::reconnect();
        $transactionalBackendPid = (int) file_get_contents($directory.'/transactional-pid');
        $transactionalEditWaited = false;
        while (microtime(true) < $deadline) {
            $transactionalEditWaited = DB::table('pg_stat_activity')
                ->where('pid', $transactionalBackendPid)
                ->where('wait_event_type', 'Lock')
                ->exists();
            if ($transactionalEditWaited) {
                break;
            }
            usleep(25_000);
        }
        expect($transactionalEditWaited)->toBeTrue();

        file_put_contents($release, 'go');
        foreach ($childPids as $pid) {
            expect(pcntl_waitpid($pid, $status))->toBe($pid)
                ->and(pcntl_wifexited($status))->toBeTrue()
                ->and(pcntl_wexitstatus($status))->toBe(0);
        }
        $childPids = [];

        $patchResult = json_decode(
            (string) file_get_contents($directory.'/patch-result'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $transactionalResult = json_decode(
            (string) file_get_contents($directory.'/transactional-result'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        expect($patchResult)->toBe(['status' => 200])
            ->and($transactionalResult)->toBe([
                'status' => 412,
                'body' => [
                    'message' => 'The customer edit snapshot is stale.',
                    'code' => 'CUSTOMER_EDIT_STALE',
                ],
            ])
            ->and($this->customer->refresh()->name)->toBe('PATCH Winner');
    } finally {
        if (! is_file($release)) {
            file_put_contents($release, 'go');
        }
        foreach ($childPids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        foreach (glob($directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
        DB::purge();
        DB::reconnect();
    }
});

test('a racing site visibility change prevents commit', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl is required for transactional edit concurrency evidence.');
    }

    $establishment = createTestEstablishment($this->tenant);
    $site = Site::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $this->customer->id,

        'establishment_id' => $establishment->id,
        'access_instructions_plain' => 'Visible only to site editors',
        'notes_plain' => 'Policy-dependent representation',
    ]);

    $initial = $this->withToken($this->token)
        ->getJson("/v1/customers/{$this->customer->id}")
        ->assertOk()
        ->assertJsonMissingPath('data.sites.0.access_instructions')
        ->assertJsonMissingPath('data.sites.0.notes');
    $etag = $initial->headers->get('ETag');
    expect($etag)->toBeString();

    $directory = sys_get_temp_dir().'/transactional-site-visibility-race-'.bin2hex(random_bytes(8));
    if (! mkdir($directory) && ! is_dir($directory)) {
        throw new RuntimeException('Unable to create site visibility race directory.');
    }

    $release = $directory.'/release';
    $childPids = [];
    DB::disconnect();

    try {
        $visibilityWriterPid = pcntl_fork();
        if ($visibilityWriterPid === -1) {
            throw new RuntimeException('Unable to fork site visibility writer.');
        }

        if ($visibilityWriterPid === 0) {
            runTransactionalEditChild(function () use ($directory, $release, $site): void {
                DB::purge();
                DB::reconnect();
                DB::beginTransaction();
                User::query()->whereKey($this->user->id)->lockForUpdate()->firstOrFail();
                grantTenantTestPermission($this->membership, 'sites.update', AccessScope::site($site->id));
                file_put_contents($directory.'/visibility-written', 'yes');
                while (! is_file($release)) {
                    usleep(25_000);
                }
                DB::commit();
            });
        }
        $childPids[] = $visibilityWriterPid;

        $deadline = microtime(true) + 10;
        while (! is_file($directory.'/visibility-written') && microtime(true) < $deadline) {
            usleep(25_000);
        }
        expect(is_file($directory.'/visibility-written'))->toBeTrue();

        $workerPid = pcntl_fork();
        if ($workerPid === -1) {
            throw new RuntimeException('Unable to fork transactional edit worker.');
        }

        if ($workerPid === 0) {
            runTransactionalEditChild(function () use ($directory, $etag): void {
                if (function_exists('xdebug_stop_code_coverage')) {
                    xdebug_stop_code_coverage(false);
                }

                DB::purge();
                DB::reconnect();
                file_put_contents(
                    $directory.'/worker-pid',
                    (string) DB::scalar('SELECT pg_backend_pid()'),
                );

                $response = $this->withToken($this->token)
                    ->withHeader('If-Match', $etag)
                    ->putJson("/v1/customers/{$this->customer->id}/transactional-edit", [
                        'customer' => ['name' => 'Must Not Commit'],
                        'customer_establishments' => [],
                    ]);

                file_put_contents(
                    $directory.'/result',
                    json_encode([
                        'status' => $response->getStatusCode(),
                        'body' => $response->json(),
                    ], JSON_THROW_ON_ERROR),
                );
            });
        }
        $childPids[] = $workerPid;

        while (! is_file($directory.'/worker-pid') && microtime(true) < $deadline) {
            usleep(25_000);
        }
        DB::purge();
        DB::reconnect();
        $workerBackendPid = (int) file_get_contents($directory.'/worker-pid');
        $workerWaitedForVisibilityWriter = false;
        while (microtime(true) < $deadline) {
            $workerWaitedForVisibilityWriter = DB::table('pg_stat_activity')
                ->where('pid', $workerBackendPid)
                ->where('wait_event_type', 'Lock')
                ->exists();
            if ($workerWaitedForVisibilityWriter) {
                break;
            }
            usleep(25_000);
        }
        expect($workerWaitedForVisibilityWriter)->toBeTrue();

        file_put_contents($release, 'go');
        foreach ($childPids as $pid) {
            expect(pcntl_waitpid($pid, $status))->toBe($pid)
                ->and(pcntl_wifexited($status))->toBeTrue()
                ->and(pcntl_wexitstatus($status))->toBe(0);
        }
        $childPids = [];

        $result = json_decode(
            (string) file_get_contents($directory.'/result'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        expect($result)->toBe([
            'status' => 412,
            'body' => [
                'message' => 'The customer edit snapshot is stale.',
                'code' => 'CUSTOMER_EDIT_STALE',
            ],
        ])->and($this->customer->refresh()->name)->toBe('Race Baseline');

        $changed = $this->withToken($this->token)
            ->getJson("/v1/customers/{$this->customer->id}")
            ->assertOk()
            ->assertJsonPath('data.sites.0.access_instructions', 'Visible only to site editors')
            ->assertJsonPath('data.sites.0.notes', 'Policy-dependent representation');
        expect($changed->headers->get('ETag'))->not->toBe($etag);
    } finally {
        if (! is_file($release)) {
            file_put_contents($release, 'go');
        }
        foreach ($childPids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        foreach (glob($directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
        DB::purge();
        DB::reconnect();
    }
});
