<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\AccessScope;
use App\Services\GlobalIdentity\GlobalIdentityAccounts;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Services\MembershipContext\MembershipRequestAuthorization;
use App\Services\WorkEndpoints\NativeWorkEndpointAuthority;
use App\Services\WorkEndpoints\WorkEndpointEnrollment;
use App\Services\WorkEndpoints\WorkEndpointRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/** Private JSON-lines exchange. Only challenges and bounded stages are returned. */
function qualificationStage(string $stage, ?string $nonce = null): void
{
    echo json_encode(['stage' => $stage] + ($nonce === null ? [] : ['nonce' => $nonce]), JSON_THROW_ON_ERROR)."\n";
    flush();
}

/** @return array<string, mixed> */
function qualificationInput(): array
{
    $line = fgets(STDIN, 100000);
    if ($line === false || ! str_ends_with($line, "\n")) {
        throw new RuntimeException('Invalid private qualification input.');
    }
    $input = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
    if (! is_array($input) || ($input['version'] ?? null) !== 1) {
        throw new RuntimeException('Invalid qualification evidence version.');
    }

    return $input;
}

function requireQualificationDenial(Closure $attempt): void
{
    try {
        $attempt();
    } catch (AuthorizationException) {
        return;
    }
    throw new RuntimeException('A negative qualification case reached the protected operation.');
}

$stage = 'environment';
$status = 0;
$token = null;
$endpoint = null;
try {
    $root = dirname(__DIR__, 2);
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if ($argc !== 4 || ! $app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
        || DB::connection()->getDatabaseName() !== 'secpal_work_qualification'
        || User::query()->count() !== 1 || Tenant::query()->count() !== 1) {
        throw new RuntimeException('An isolated seeded qualification database is required.');
    }

    $stage = 'fixture';
    [, $signer, $version, $model] = $argv;
    $tenant = Tenant::query()->sole();
    $actor = app(GlobalIdentityAccounts::class)->find('test@example.com');
    if ($actor === null || ! $actor->hasVerifiedEmail()) {
        throw new RuntimeException('The verified synthetic account is required.');
    }
    $customers = [];
    foreach (['Allowed Work Customer', 'Other Work Customer'] as $name) {
        $customers[] = DB::transaction(fn (): Customer => Customer::query()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'customer_number' => Customer::generateCustomerNumber($tenant->id),
            'billing_address' => ['street' => 'Fixture Street 1', 'city' => 'Berlin', 'postal_code' => '10115', 'country' => 'DE'],
            'is_active' => true,
        ]));
    }
    $credentials = app(CredentialMembershipService::class);
    $issued = $credentials->issueToken($actor, 'isolated-physical-work-qualification');
    $token = PersonalAccessToken::findToken($issued['token']);
    if ($token === null) {
        throw new RuntimeException('The native credential could not be issued.');
    }
    $requestFor = static function (Customer $customer) use ($actor, $token): Request {
        $request = Request::create("/v1/customers/{$customer->id}", 'GET');
        $request->setUserResolver(fn (): User => $actor->withAccessToken($token));

        return $request;
    };
    [$allowed, $other] = $customers;
    $scope = AccessScope::customer($allowed->id);
    $otherScope = AccessScope::customer($other->id);
    $request = $requestFor($allowed);
    $otherRequest = $requestFor($other);
    $enrollment = app(WorkEndpointEnrollment::class);
    $authority = app(NativeWorkEndpointAuthority::class);
    $registry = app(WorkEndpointRegistry::class);
    $operations = app(MembershipRequestAuthorization::class);
    $run = fn (Request $current, AccessScope $target): string => $operations->runWork(
        $current, 'customers.read', $target, fn (): bool => true, fn (): string => 'qualified',
    );

    $stage = 'enrollment';
    $nonce = $enrollment->issue($signer, (int) $version, $model);
    if ($nonce === null) {
        throw new RuntimeException('The approved build cannot request an enrollment challenge.');
    }
    qualificationStage('enroll', $nonce);
    $input = qualificationInput();
    $chain = $input['attestation_chain'] ?? null;
    if (! is_array($chain) || ! array_is_list($chain) || ! array_all($chain, static fn (mixed $certificate): bool => is_string($certificate))) {
        throw new RuntimeException('The device certificate chain is invalid.');
    }
    $endpoint = $enrollment->register($chain, $nonce, $signer, (int) $version, $model);
    if ($endpoint === null || $enrollment->register($chain, $nonce, $signer, (int) $version, $model) !== null) {
        throw new RuntimeException('The physical enrollment or its replay fence failed.');
    }
    foreach ([$request, $otherRequest] as $current) {
        $current->headers->set('SecPal-Work-Endpoint', $endpoint);
    }
    requireQualificationDenial(fn () => $run($request, $scope));
    if (! $registry->approve($endpoint, $tenant, 'customers.read', $scope)) {
        throw new RuntimeException('Scoped approval failed.');
    }

    $stage = 'proof';
    $nonce = $authority->challenge($request, $tenant->id, 'customers.read', $scope);
    if ($nonce === null || $authority->challenge($otherRequest, $tenant->id, 'customers.read', $otherScope) !== null) {
        throw new RuntimeException('Challenge admission did not match the endpoint scope.');
    }
    qualificationStage('prove', $nonce);
    $input = qualificationInput();
    $signature = $input['signature_der'] ?? null;
    if (! is_string($signature)) {
        throw new RuntimeException('The hardware signature is missing.');
    }
    foreach ([$request, $otherRequest] as $current) {
        $current->headers->set('SecPal-Work-Challenge', $nonce);
        $current->headers->set('SecPal-Work-Proof', $signature);
    }
    requireQualificationDenial(fn () => $run($otherRequest, $otherScope));
    if ($run($request, $scope) !== 'qualified') {
        throw new RuntimeException('The protected operation did not complete.');
    }
    requireQualificationDenial(fn () => $run($request, $scope));

    $stage = 'revocation';
    if (! $registry->revoke($endpoint) || $authority->challenge($request, $tenant->id, 'customers.read', $scope) !== null) {
        throw new RuntimeException('The revoked endpoint retained authority.');
    }
    requireQualificationDenial(fn () => $run($request, $scope));
} catch (Throwable) {
    $status = 1;
} finally {
    try {
        if ($endpoint !== null) {
            $registry->revoke($endpoint);
        }
        $token?->delete();
    } catch (Throwable) {
        $stage = 'cleanup';
        $status = 1;
    }
}
qualificationStage($status === 0 ? 'physical-api-proof-verified' : 'failed-'.$stage);
exit($status);
