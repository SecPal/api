<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use Tests\Support\TestKekCounter;

const TEST_KEK_BASE_PATH = 'app/keys';

const PARALLEL_TEST_DATABASE_SUFFIX_PATTERN = '/_test_(?:[0-9]{1,20}|[a-f0-9]{32})\z/';

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Get process-specific KEK path for parallel test execution.
 * Returns a consistent path within a single test, but unique across different tests.
 * This prevents KEK file conflicts when tests run in parallel via Paratest.
 * Centralized helper to avoid duplication across test files.
 */
function getTestKekPath(): string
{
    return storage_path(TEST_KEK_BASE_PATH.'/kek-test-'.getmypid().'-'.TestKekCounter::get().'.key');
}

/**
 * Increment the KEK counter for the next test.
 * Should be called in beforeEach() hooks to ensure each test gets a unique KEK file.
 */
function incrementTestKekCounter(): void
{
    TestKekCounter::increment();
}

/**
 * Clean up the KEK file for the current process.
 */
function cleanupTestKekFile(): void
{
    $kekPath = getTestKekPath();
    if (file_exists($kekPath)) {
        if (! @unlink($kekPath)) {
            throw new RuntimeException(sprintf('Failed to delete KEK file at path "%s".', $kekPath));
        }
    }
}

function spaOrigin(): string
{
    return 'https://app.secpal.dev';
}

/** Store an authenticated tenant key before varying its mount or metadata. */
function seedTenantKeyPresence(): void
{
    App\Models\TenantKey::factory()->create();
}

function spaReferer(): string
{
    return spaOrigin().'/';
}

/**
 * @param  array<string, string>  $headers
 * @return array<string, string>
 */
function spaHeaders(array $headers = []): array
{
    return array_merge([
        'Origin' => spaOrigin(),
        'Referer' => spaReferer(),
    ], $headers);
}

const SPA_XSRF_COOKIE_NAME = 'XSRF-TOKEN';

function expectNoSetCookieHeaders(Illuminate\Testing\TestResponse $response): void
{
    expect($response->headers->all('set-cookie'))->toHaveCount(0);
}

function issueSpaCsrfToken(Tests\TestCase $testCase): string
{
    $response = $testCase->withHeaders(spaHeaders())
        ->get('/sanctum/csrf-cookie');

    $xsrfCookie = collect($response->headers->getCookies())
        ->first(fn ($cookie) => $cookie->getName() === SPA_XSRF_COOKIE_NAME);

    if ($xsrfCookie === null) {
        throw new RuntimeException(
            'Unable to issue SPA CSRF cookie: '.SPA_XSRF_COOKIE_NAME.' cookie not found in response from /sanctum/csrf-cookie. '.
            'This usually indicates incorrect SPA headers (Origin/Referer), missing Sanctum/CSRF middleware, or a misconfigured route.'
        );
    }

    return urldecode($xsrfCookie->getValue());
}

/**
 * @return array<string, string>
 */
function spaCsrfHeaders(Tests\TestCase $testCase): array
{
    return spaHeaders([
        'X-XSRF-TOKEN' => issueSpaCsrfToken($testCase),
    ]);
}

/**
 * Get the rate limiter keys used for login attempts for a given email and IP.
 *
 * @return array<int, string>
 */
function getLoginRateLimiterKeys(string $email, string $ip = '127.0.0.1'): array
{
    $normalizedEmail = strtolower(trim($email));

    if ($normalizedEmail === '') {
        return ['login|ip|'.$ip];
    }

    return [
        'login|account|'.$normalizedEmail,
        'login|credential|'.$ip.'|'.$normalizedEmail,
    ];
}

function clearLoginRateLimiter(string $email, string $ip = '127.0.0.1'): void
{
    foreach (getLoginRateLimiterKeys($email, $ip) as $key) {
        Illuminate\Support\Facades\RateLimiter::clear($key);
    }
}

function grantTenantTestPermission(
    App\Models\TenantMembership $membership,
    string $permission,
    ?App\Services\Access\AccessScope $scope = null,
): void {
    Illuminate\Support\Facades\DB::transaction(fn () => app(App\Repositories\AccessAssignmentRepository::class)->issue(
        $membership,
        null,
        App\Services\Access\AccessAssignmentInput::permission(
            $permission, [$scope ?? App\Services\Access\AccessScope::tenant()], now()->toImmutable()->subDay(), null,
        ),
        [],
    ));
}

function issueTenantTestToken(App\Models\User $user): string
{
    return app(App\Services\MembershipContext\CredentialMembershipService::class)->issueToken($user, 'tenant-test')['token'];
}

/** @param list<string> $permissions */
function createTenantTestMembership(
    App\Models\Tenant $tenant,
    App\Models\User $user,
    array $permissions,
    ?App\Models\Employee $employee = null,
): App\Models\TenantMembership {
    $memberships = app(App\Services\TenantMembershipService::class);
    $membership = $memberships->link($tenant->id, $user->id, $employee?->id);
    foreach ($permissions as $permission) {
        grantTenantTestPermission($membership, $permission);
    }

    return $memberships->reconcile($tenant->id, $user->id);
}

/** Supply the middleware result to a direct service or policy test. */
function bindTenantTestMembership(?App\Models\TenantMembership $membership): void
{
    request()->attributes->set(App\Http\Middleware\BindActiveMembership::class, $membership);
}

function createTestEstablishment(App\Models\Tenant $tenant, string $name = 'Test Establishment'): App\Models\Organization\Establishment
{
    $version = app(App\Services\EstablishmentService::class)->create($tenant->id, $name, null, [
        'street' => 'Hafenstraße', 'house_number' => '1', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
    ]);

    return App\Models\Organization\Establishment::query()->findOrFail($version->establishment_id);
}

/**
 * Migrate the persisted base for tests that install individual authorities explicitly.
 *
 * @param  list<string>  $additionalMigrations  Full paths for current components used by the fixture.
 */
function migrateBeforeTenantActivation(array $additionalMigrations = []): int
{
    $migrations = array_filter(
        glob(database_path('migrations/*.php')) ?: [],
        static fn (string $path): bool => basename($path) < '2026_11_29_150000_activate_functional_tenant_authorities.php',
    );

    return Illuminate\Support\Facades\Artisan::call('migrate', [
        '--force' => true, '--realpath' => true, '--path' => [...array_values($migrations), ...$additionalMigrations],
    ]);
}
