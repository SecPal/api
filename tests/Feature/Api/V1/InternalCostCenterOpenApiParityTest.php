<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Enums\InternalCostCenterStatus;
use App\Http\Controllers\Api\V1\CostCenterAllocationController;
use App\Http\Controllers\Api\V1\InternalCostCenterController;
use App\Http\Requests\Api\V1\InternalCostCenterRequest;
use App\Http\Resources\Api\V1\CostCenterAllocationResource;
use App\Http\Resources\Api\V1\InternalCostCenterResource;
use App\Models\CostCenterAllocation;
use App\Models\InternalCostCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('implementation pins the accepted Contracts surface and exact seven routes', function (): void {
    expect(InternalCostCenterRequest::AUTHORITATIVE_CONTRACTS_SHA)
        ->toBe('a1bd32f3ccd634fd25d43700539cabea508ff06d')
        ->and(InternalCostCenterResource::FIELDS)->toBe([
            'id', 'code', 'name', 'status', 'inactive_at', 'created_at', 'updated_at',
        ])
        ->and(CostCenterAllocationResource::ITEM_FIELDS)
        ->toBe(['internal_cost_center_id', 'share_bps'])
        ->and(array_column(InternalCostCenterStatus::cases(), 'value'))->toBe(['active', 'inactive']);

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'v1/internal-cost-centers')
            || str_contains($route->uri(), 'cost-center-allocations'))
        ->flatMap(fn ($route): array => collect($route->methods())
            ->reject(fn (string $method): bool => $method === 'HEAD')
            ->map(fn (string $method): string => $method.' '.$route->uri())
            ->all())
        ->sort()->values()->all();

    expect($routes)->toBe([
        'GET v1/internal-cost-centers',
        'GET v1/internal-cost-centers/{internalCostCenter}',
        'GET v1/service-bookings/{serviceBooking}/cost-center-allocations',
        'PATCH v1/internal-cost-centers/{internalCostCenter}',
        'POST v1/internal-cost-centers',
        'POST v1/internal-cost-centers/{internalCostCenter}/deactivate',
        'PUT v1/service-bookings/{serviceBooking}/cost-center-allocations',
    ])->and(collect(Route::getRoutes()->getRoutes())->contains(
        fn ($route): bool => $route->uri() === 'v1/cost-centers',
    ))->toBeFalse();
});

test('exact routes use dedicated controllers and fenced membership and dedicated policies', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'v1/internal-cost-centers')
            || str_contains($route->uri(), 'cost-center-allocations'))
        ->mapWithKeys(fn ($route): array => [
            collect($route->methods())->first(fn (string $method): bool => $method !== 'HEAD').' '.$route->uri() => [
                'action' => $route->getActionName(),
                'membership' => in_array('membership.active:fenced', $route->gatherMiddleware(), true),
                'policy' => collect($route->gatherMiddleware())
                    ->first(fn (string $middleware): bool => str_starts_with($middleware, 'can:')),
            ],
        ])->sortKeys()->all();

    expect($routes)->toBe([
        'GET v1/internal-cost-centers' => [
            'action' => InternalCostCenterController::class.'@index',
            'membership' => true,
            'policy' => 'can:viewAny,'.InternalCostCenter::class,
        ],
        'GET v1/internal-cost-centers/{internalCostCenter}' => [
            'action' => InternalCostCenterController::class.'@show',
            'membership' => true,
            'policy' => 'can:viewAny,'.InternalCostCenter::class,
        ],
        'GET v1/service-bookings/{serviceBooking}/cost-center-allocations' => [
            'action' => CostCenterAllocationController::class.'@show',
            'membership' => true,
            'policy' => 'can:viewAny,'.CostCenterAllocation::class,
        ],
        'PATCH v1/internal-cost-centers/{internalCostCenter}' => [
            'action' => InternalCostCenterController::class.'@update',
            'membership' => true,
            'policy' => 'can:update,'.InternalCostCenter::class,
        ],
        'POST v1/internal-cost-centers' => [
            'action' => InternalCostCenterController::class.'@store',
            'membership' => true,
            'policy' => 'can:create,'.InternalCostCenter::class,
        ],
        'POST v1/internal-cost-centers/{internalCostCenter}/deactivate' => [
            'action' => InternalCostCenterController::class.'@deactivate',
            'membership' => true,
            'policy' => 'can:deactivate,'.InternalCostCenter::class,
        ],
        'PUT v1/service-bookings/{serviceBooking}/cost-center-allocations' => [
            'action' => CostCenterAllocationController::class.'@update',
            'membership' => true,
            'policy' => 'can:update,'.CostCenterAllocation::class,
        ],
    ]);
});

test('permission catalog contains exactly six new capabilities without predefined role grants', function (): void {
    $names = DB::table('access_permissions')->where(function ($query): void {
        $query->where('code', 'like', 'internal_cost_centers.%')
            ->orWhere('code', 'like', 'cost_center_allocations.%');
    })->orderBy('code')->pluck('code')->all();

    expect($names)->toBe([
        'cost_center_allocations.read',
        'cost_center_allocations.update',
        'internal_cost_centers.create',
        'internal_cost_centers.deactivate',
        'internal_cost_centers.read',
        'internal_cost_centers.update',
    ])->and(Schema::hasTable('model_has_roles'))->toBeFalse()
        ->and(DB::table('access_permissions')->where('code', 'like', 'cost-centers.%')->orderBy('code')->pluck('code')->all())->toBe([
            'cost-centers.create', 'cost-centers.delete', 'cost-centers.read', 'cost-centers.update',
        ]);
});
