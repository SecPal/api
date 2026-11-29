<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\ServiceBooking;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScopeType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();
    $this->tenant = Tenant::factory()->create();
    $this->foreignTenant = Tenant::factory()->create();
    $this->actor = User::factory()->create();
    $this->membership = createTenantTestMembership($this->tenant, $this->actor, ['customers.read']);
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

test('Service Booking policy maps abilities one-to-one to accepted capabilities', function (string $permission, string $ability): void {
    grantTenantTestPermission($this->membership, $permission);
    bindTenantTestMembership($this->membership);
    $booking = ServiceBooking::factory()->invoiced()->retired()->create(['tenant_id' => $this->tenant->id]);
    $arguments = in_array($ability, ['viewAny', 'create'], true) ? ServiceBooking::class : $booking;

    expect(Gate::forUser($this->actor)->allows($ability, $arguments))->toBeTrue();
})->with([
    ['service_bookings.read', 'viewAny'],
    ['service_bookings.read', 'view'],
    ['service_bookings.create', 'create'],
    ['service_bookings.update', 'update'],
    ['service_bookings.retire', 'retire'],
]);

test('Service Booking policy requires active actor tenant context', function (): void {
    grantTenantTestPermission($this->membership, 'service_bookings.read');
    bindTenantTestMembership(null);

    expect(Gate::forUser($this->actor)->allows('viewAny', ServiceBooking::class))->toBeFalse();
});

test('instance policy enforces tenant equality but not lifecycle or invoice state', function (string $ability): void {
    $permission = $ability === 'view' ? 'service_bookings.read' : 'service_bookings.'.$ability;
    grantTenantTestPermission($this->membership, $permission);
    bindTenantTestMembership($this->membership);
    $local = ServiceBooking::factory()->invoiced()->retired()->create(['tenant_id' => $this->tenant->id]);
    $foreign = ServiceBooking::factory()->create(['tenant_id' => $this->foreignTenant->id]);

    expect(Gate::forUser($this->actor)->allows($ability, $local))->toBeTrue()
        ->and(Gate::forUser($this->actor)->allows($ability, $foreign))->toBeFalse();
})->with(['view', 'update', 'retire']);

it('grants Service Booking abilities only at scopes supported by their Contract owner', function (string $action): void {
    $permission = 'service_bookings.'.$action;
    expect(AccessPermissionCatalog::applies($permission, AccessScopeType::Tenant))->toBeTrue()
        ->and(AccessPermissionCatalog::applies($permission, AccessScopeType::Customer))->toBeTrue()
        ->and(AccessPermissionCatalog::applies($permission, AccessScopeType::Site))->toBeFalse()
        ->and(AccessPermissionCatalog::applies($permission, AccessScopeType::Establishment))->toBeFalse()
        ->and(AccessPermissionCatalog::applies($permission, AccessScopeType::LinkedEmployee))->toBeFalse();
})->with(['read', 'create', 'update', 'retire']);
