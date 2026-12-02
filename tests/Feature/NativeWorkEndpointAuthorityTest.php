<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Services\MembershipContext\MembershipRequestAuthorization;
use App\Services\TenantMembershipService;
use App\Services\WorkEndpoints\AttestedWorkEndpointKey;
use App\Services\WorkEndpoints\NativeWorkEndpointAuthority;
use App\Services\WorkEndpoints\WorkEndpointProofBinding;
use App\Services\WorkEndpoints\WorkEndpointProofChallenges;
use App\Services\WorkEndpoints\WorkEndpointRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\RebuildsTestDatabase;

uses(RebuildsTestDatabase::class)->group('serial');

it('executes protected Work only with current scoped membership, approval and proof', function (): void {
    config()->set('app.url', 'https://work.api.secpal.dev');
    config()->set('work_endpoints.android_verifier', '/qualified/verifier');
    Http::preventStrayRequests();
    $providerTransactionLevels = [];
    Http::fake([
        'https://android.googleapis.com/attestation/status' => function () use (&$providerTransactionLevels) {
            $providerTransactionLevels[] = DB::transactionLevel();

            return Http::response(
                '{"entries":{}}', 200, ['Cache-Control' => 'max-age=43200', 'Date' => gmdate(DATE_RFC7231)],
            );
        },
    ]);

    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $customer = Customer::factory()->forTenant($tenant->id)->create();
    $scope = AccessScope::customer($customer->id);
    $memberships = app(TenantMembershipService::class);
    $memberships->link($tenant->id, $user->id, null);
    $memberships->change($tenant->id, $user->id, fn ($member) => app(AccessAssignmentRepository::class)->issue(
        $member, null, AccessAssignmentInput::permission('customers.read', [$scope], now()->toImmutable(), null), [],
    ));
    $credentials = app(CredentialMembershipService::class);
    $issued = $credentials->issueToken($user, 'work-proof-fixture');
    $token = PersonalAccessToken::findToken($issued['token']);
    $request = Request::create("/v1/customers/{$customer->id}", 'GET');
    $request->setUserResolver(fn (): User => $user->withAccessToken($token));

    $hardwareShape = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $public = openssl_pkey_get_details($hardwareShape)['key'];
    $registry = app(WorkEndpointRegistry::class);
    $endpoint = $registry->register(new AttestedWorkEndpointKey($public, ['f00', 'cafe', '123'], time() + 300));
    $request->headers->set('SecPal-Work-Endpoint', $endpoint);

    $work = app(MembershipRequestAuthorization::class);
    $enforcer = app(NativeWorkEndpointAuthority::class);
    $issue = fn () => $enforcer->challenge($request, $tenant->id, 'customers.read', $scope);
    $run = fn () => $work->runWork($request, 'customers.read', $scope, fn (): bool => true, fn () => 'protected');
    $setProof = static function (string $nonce) use ($request, $hardwareShape): void {
        $variant = SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING;
        expect(openssl_sign(
            "SecPal work endpoint proof v1\0".sodium_base642bin($nonce, $variant),
            $signature, $hardwareShape, OPENSSL_ALGO_SHA256,
        ))->toBeTrue();
        $request->headers->set('SecPal-Work-Challenge', $nonce);
        $request->headers->set('SecPal-Work-Proof', sodium_bin2base64($signature, $variant));
    };

    expect($issue())->toBeNull()
        ->and(fn () => $run())->toThrow(AuthorizationException::class);
    // Seed a bound challenge in the test store because the public challenge path requires approval.
    $binding = $credentials->withCurrent($user, $token, fn (): bool => true, fn ($member, $generation) => new WorkEndpointProofBinding(
        $tenant->id, $member->id, $generation, hash('sha256', $public),
        'https://work.api.secpal.dev', 'customers.read', $scope,
        hash('sha256', serialize(['GET', $request->getRequestUri(), [], [], hash('sha256', '')])),
    ));
    $setProof(app(WorkEndpointProofChallenges::class)->issue($binding));
    expect(fn () => $run())->toThrow(AuthorizationException::class)
        ->and($registry->approve($endpoint, $tenant, 'customers.read', $scope))->toBeTrue()
        ->and($run())->toBe('protected');

    $nonce = $issue();
    expect($nonce)->toBeString();
    $setProof($nonce);

    expect(fn () => $work->runWork($request, 'customers.read', $scope, fn (): bool => false, fn () => 'protected'))
        ->toThrow(AuthorizationException::class);
    $request->headers->set('If-Match', '"changed-precondition"');
    expect(fn () => $run())->toThrow(AuthorizationException::class);
    $request->headers->remove('If-Match');

    expect($run())->toBe('protected')
        ->and(fn () => $run())->toThrow(AuthorizationException::class);

    $unused = $issue();
    expect($unused)->toBeString();
    $setProof($unused);
    expect($registry->revoke($endpoint))->toBeTrue()
        ->and(fn () => $run())->toThrow(AuthorizationException::class)
        ->and($issue())->toBeNull();
    expect(DB::table('work_endpoint_proof_challenges')->whereNotNull('consumed_at')->count())->toBe(2);
    expect(array_values(array_unique($providerTransactionLevels)))->toBe([0]);
});
