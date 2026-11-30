<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\AccessAssignment;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\TenantMembershipService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

uses()->group('serial');

it('returns a typed conflict under concurrent revocation without issuing a duplicate grant', function (): void {
    $schema = 'recipient_concurrency_'.bin2hex(random_bytes(8));
    $originalSearchPath = config('database.connections.pgsql.search_path');
    DB::statement('CREATE SCHEMA '.$schema);

    try {
        config(['database.connections.pgsql.search_path' => $schema]);
        DB::purge('pgsql');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        // Rebuilding tables retains PostgreSQL functions in this schema.
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $scopedAdmin = User::factory()->create();
        $memberships = app(TenantMembershipService::class);
        $actor = $memberships->link($tenant->id, $admin->id, null);
        $recipient = $memberships->link($tenant->id, $member->id, null);
        $records = app(AccessAssignmentRepository::class);
        $start = now()->toImmutable()->subMinute();
        $memberships->change($tenant->id, $admin->id, function (TenantMembership $current) use ($records, $start): void {
            foreach ([AccessPermissionCatalog::DISCOVER_RECIPIENTS, AccessPermissionCatalog::ASSIGN_PERMISSION, AccessPermissionCatalog::ASSIGN_SCOPE, AccessPermissionCatalog::REVOKE, 'reports.view'] as $permission) {
                $records->issue($current, null, AccessAssignmentInput::permission($permission, [AccessScope::tenant()], $start, null), []);
            }
        });
        $memberships->change($tenant->id, $member->id, fn (TenantMembership $current) => $records->issue(
            $current, null, AccessAssignmentInput::permission('reports.view', [AccessScope::tenant()], $start, null), [],
        ));
        $memberships->link($tenant->id, $scopedAdmin->id, null);
        $memberships->change($tenant->id, $scopedAdmin->id, fn (TenantMembership $current) => $records->issue(
            $current, null, AccessAssignmentInput::permission(AccessPermissionCatalog::DISCOVER_RECIPIENTS, [
                AccessScope::make(AccessScopeType::RecipientMembership, $recipient->id),
            ], $start, null), [],
        ));
        $path = "/v1/access-administration/recipients?search={$recipient->id}";
        $scopedToken = $this->postJson('/v1/auth/token', ['email' => $scopedAdmin->emailForDisplay(), 'password' => 'password'])
            ->assertCreated()->json('token');
        $this->withToken($scopedToken)->getJson($path)->assertOk()->assertJsonPath('data.0.membership_id', $recipient->id);
        config(['database.connections.access_recipient_contender' => config('database.connections.pgsql')]);
        $contender = DB::connection('access_recipient_contender');
        $contender->transaction(function () use ($contender, $recipient, $path): void {
            $contender->statement("SET LOCAL lock_timeout = '2s'");
            $contender->table('tenant_memberships')->where('id', $recipient->id)->lock('for no key update')->first();
            $this->getJson($path)->assertConflict()->assertJsonPath('code', 'ACCESS_ADMINISTRATION_CONFLICT');
        });
        Auth::forgetGuards();
        $this->withoutHeader('Authorization');
        $basis = AccessAssignment::query()->where('membership_id', $recipient->id)->sole();
        $token = $this->postJson('/v1/auth/token', ['email' => $admin->emailForDisplay(), 'password' => 'password'])
            ->assertCreated()->json('token');
        $this->withToken($token);
        $this->getJson($path)->assertOk()->assertJsonPath('active_membership_id', $actor->id)
            ->assertJsonPath('data.0.membership_id', $recipient->id);
        $grantPath = "/v1/memberships/{$recipient->id}/access-assignments";
        $grant = [
            'right' => ['kind' => 'permission', 'name' => 'reports.view'],
            'scopes' => [['kind' => 'tenant']],
            'valid_from' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'valid_until' => null,
        ];
        $contender->transaction(function () use ($contender, $member, $grantPath, $grant): void {
            $contender->statement("SET LOCAL lock_timeout = '2s'");
            $contender->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['global-identity-operation:'.$member->id]);
            $this->postJson($grantPath, $grant)->assertConflict()
                ->assertJsonPath('code', 'ACCESS_ADMINISTRATION_CONFLICT');
        });
        expect(AccessAssignment::query()->where('membership_id', $recipient->id)->count())->toBe(1);
        $this->deleteJson("$grantPath/{$basis->id}")->assertNoContent();
        $this->getJson($path)->assertOk()->assertJsonPath('data', []);
        $this->postJson($grantPath, $grant)->assertNotFound();
    } finally {
        DB::purge('access_recipient_contender');
        DB::purge('pgsql');
        config(['database.connections.pgsql.search_path' => $originalSearchPath]);
        DB::statement('DROP SCHEMA '.$schema.' CASCADE');
    }
});
