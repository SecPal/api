<?php

/*
 * SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Establishment;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;

uses()->group('serial');

/**
 * Align the default connection with Laravel's parallel worker database (e.g. testing_test_3).
 * This file does not use RefreshDatabase, so without this call every worker would run
 * migrate:fresh against the shared base name from phpunit.xml and deadlock under --parallel.
 */
function ensureParallelWorkerDatabaseForSiteNumberConcurrency(): void
{
    $token = ParallelTesting::token();
    if ($token === false || $token === '') {
        return;
    }

    $connectionName = (string) config('database.default');
    $currentDatabase = (string) config("database.connections.{$connectionName}.database");
    $suffix = '_test_'.$token;

    if (str_ends_with($currentDatabase, $suffix)) {
        return;
    }

    $rootDatabase = preg_replace('/_test_\d+$/', '', $currentDatabase);
    if ($rootDatabase === '') {
        return;
    }

    config()->set("database.connections.{$connectionName}.database", $rootDatabase.$suffix);
    config()->set("database.connections.{$connectionName}.url", null);

    DB::purge();
    DB::reconnect();
}

function refreshCustomerSiteNumberConcurrencyDatabase(): void
{
    ensureParallelWorkerDatabaseForSiteNumberConcurrency();

    expect(Artisan::call('migrate:fresh', ['--force' => true]))->toBe(0);
    Tests\Support\GlobalIdentityTestFixture::prepare();
}

/**
 * @property Tenant $tenant
 * @property User $user
 * @property string $token
 * @property Customer $customer
 * @property Establishment $establishment
 */
beforeEach(function (): void {
    refreshCustomerSiteNumberConcurrencyDatabase();

    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();

    $this->user = User::factory()->create();
    createTenantTestMembership($this->tenant, $this->user, ['customers.create', 'sites.create']);
    $this->token = issueTenantTestToken($this->user);

    $this->customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $this->establishment = createTestEstablishment($this->tenant);
    CustomerEstablishment::query()->create([
        'tenant_id' => $this->tenant->id,

        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishment->id,
    ]);
});

afterEach(function (): void {
    refreshCustomerSiteNumberConcurrencyDatabase();
    RefreshDatabaseState::$migrated = false;
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

test('concurrent customer creation requests produce distinct customer numbers', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl is required for the customer number concurrency regression test.');
    }

    $requestCount = 8;

    $results = runConcurrentJsonPosts(
        $this,
        $requestCount,
        '/v1/customers',
        fn (int $index): array => customerCreationPayload($index),
        fn (array $body): array => [
            'status' => $body['status'],
            'customer_number' => $body['body']['data']['customer_number'] ?? null,
        ],
    );

    expect($results->pluck('status')->all())->toBe(array_fill(0, $requestCount, 201));

    /** @var array<int, string> $customerNumbers */
    $customerNumbers = $results->pluck('customer_number')->all();

    expect(count(array_unique($customerNumbers)))->toBe($requestCount);
    expect(Customer::query()->where('tenant_id', $this->tenant->id)->count())->toBe($requestCount + 1);
});

test('concurrent matching customer creation requests persist exactly one customer', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl is required for the customer duplicate concurrency regression test.');
    }

    $requestCount = 8;
    $baselineCount = Customer::query()->count();
    $results = runConcurrentJsonPosts(
        $this,
        $requestCount,
        '/v1/customers',
        fn (): array => [
            'name' => 'Concurrent Duplicate GmbH',
            'vat_id' => 'DE 555-444-333',

            'billing_address' => [
                'street' => 'Parallelstraße',
                'house_number' => '1',
                'city' => 'Berlin',
                'postal_code' => '10115',
                'country' => 'DE',
            ],
        ],
        fn (array $body): array => [
            'status' => $body['status'],
            'code' => $body['body']['code'] ?? null,
        ],
    );

    expect($results->where('status', 201))->toHaveCount(1)
        ->and($results->where('status', 409))->toHaveCount($requestCount - 1)
        ->and($results->where('status', 409)->pluck('code')->unique()->all())
        ->toBe(['DUPLICATE_RESOURCE'])
        ->and(Customer::query()->count())->toBe($baselineCount + 1);
});

test('concurrent site creation requests produce distinct site numbers', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl is required for the site number concurrency regression test.');
    }

    $requestCount = 8;

    $results = runConcurrentJsonPosts(
        $this,
        $requestCount,
        '/v1/sites',
        fn (int $index): array => siteCreationPayload(
            $this->customer->id,
            $this->establishment->id,
            $index,
        ),
        fn (array $body): array => [
            'status' => $body['status'],
            'site_number' => $body['body']['data']['site_number'] ?? null,
        ],
    );

    expect($results->pluck('status')->all())->toBe(array_fill(0, $requestCount, 201));

    /** @var array<int, string> $siteNumbers */
    $siteNumbers = $results->pluck('site_number')->all();

    expect(count(array_unique($siteNumbers)))->toBe($requestCount);
    expect(Site::query()->where('tenant_id', $this->tenant->id)->count())->toBe($requestCount);
});

/**
 * @param  Closure(int): array<string, mixed>  $payloadFactory
 * @param  Closure(array{status: int, body: array<string, mixed>|null}): array<string, int|string|null>  $resultFactory
 * @return Illuminate\Support\Collection<int, array<string, int|string|null>>
 */
function runConcurrentJsonPosts(
    Tests\TestCase $testCase,
    int $requestCount,
    string $uri,
    Closure $payloadFactory,
    Closure $resultFactory,
): Illuminate\Support\Collection {
    $synchronizationDirectory = sys_get_temp_dir().'/number-concurrency-'.uniqid('', true);

    if (! mkdir($synchronizationDirectory) && ! is_dir($synchronizationDirectory)) {
        throw new RuntimeException('Unable to create synchronization directory for concurrency test.');
    }

    $startSignalPath = $synchronizationDirectory.'/start.signal';
    file_put_contents($startSignalPath, 'wait');

    try {
        $childPids = [];

        for ($index = 1; $index <= $requestCount; $index++) {
            $resultPath = $synchronizationDirectory."/result-{$index}.json";
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException('Unable to fork concurrency test child process.');
            }

            if ($pid === 0) {
                if (function_exists('xdebug_stop_code_coverage')) {
                    xdebug_stop_code_coverage(false);
                }

                DB::purge();
                DB::reconnect();

                while (trim((string) file_get_contents($startSignalPath)) !== 'go') {
                    usleep(100_000);
                }

                $response = $testCase->withToken($testCase->token)
                    ->postJson($uri, $payloadFactory($index));

                file_put_contents($resultPath, json_encode([
                    'status' => $response->getStatusCode(),
                    'body' => $response->json(),
                ], JSON_THROW_ON_ERROR));

                exit(0);
            }

            $childPids[] = $pid;
        }

        file_put_contents($startSignalPath, 'go');

        foreach ($childPids as $childPid) {
            expect(pcntl_waitpid($childPid, $status))->toBe($childPid);
            expect(pcntl_wifexited($status))->toBeTrue();
            expect(pcntl_wifsignaled($status))->toBeFalse();
            expect(pcntl_wexitstatus($status))->toBe(0);
        }

        return collect(range(1, $requestCount))
            ->map(function (int $index) use ($resultFactory, $synchronizationDirectory): array {
                /** @var array{status: int, body: array<string, mixed>|null} $result */
                $result = json_decode(
                    (string) file_get_contents($synchronizationDirectory."/result-{$index}.json"),
                    true,
                    512,
                    JSON_THROW_ON_ERROR,
                );

                return $resultFactory($result);
            });
    } finally {
        if (file_exists($startSignalPath)) {
            unlink($startSignalPath);
        }

        foreach (range(1, $requestCount) as $index) {
            $path = $synchronizationDirectory."/result-{$index}.json";
            if (file_exists($path)) {
                unlink($path);
            }
        }

        if (is_dir($synchronizationDirectory)) {
            rmdir($synchronizationDirectory);
        }
    }
}

/**
 * @return array<string, mixed>
 */
function customerCreationPayload(int $index): array
{
    return [
        'name' => "Concurrent Customer {$index}",

        'billing_address' => [
            'street' => "Concurrency Street {$index}",
            'house_number' => '1',
            'city' => 'Berlin',
            'postal_code' => sprintf('10%03d', $index),
            'country' => 'DE',
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function siteCreationPayload(string $customerId, string $establishmentId, int $index): array
{
    return [
        'name' => "Concurrent Site {$index}",
        'customer_id' => $customerId,

        'establishment_id' => $establishmentId,
        'type' => 'permanent',
        'address' => [
            'street' => "Object Street {$index}",
            'city' => 'Berlin',
            'postal_code' => sprintf('12%03d', $index),
            'country' => 'DE',
        ],
    ];
}
