<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Employee;
use App\Models\OnboardingFormSubmission;
use App\Models\OnboardingFormTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Policies\OnboardingFormSubmissionPolicy;
use App\Services\Access\AccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('limits review decisions to the actor, tenant and granted resource scope', function (string $authority, bool $allowed): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $employee = Employee::factory()->for($tenant)->create();
    $submission = OnboardingFormSubmission::factory()->submitted()->for($employee)->create([
        'form_template_id' => OnboardingFormTemplate::factory()->for($tenant),
    ]);
    $membership = createTenantTestMembership($tenant, $actor, match ($authority) {
        'tenant' => ['onboarding.approve'],
        'read' => ['employees.read'],
        default => [],
    }, $authority === 'linked' ? $employee : null);
    if ($authority === 'other establishment') {
        grantTenantTestPermission($membership, 'onboarding.approve', AccessScope::establishment(createTestEstablishment($tenant)->id));
    }

    bindTenantTestMembership($membership);
    $policy = app(OnboardingFormSubmissionPolicy::class);
    expect($policy->approve($actor, $submission))->toBe($allowed)
        ->and($policy->reject($actor, $submission))->toBe($allowed)
        ->and($policy->approve(User::factory()->create(), $submission))->toBeFalse();

    $foreignTenant = Tenant::factory()->create();
    $foreign = OnboardingFormSubmission::factory()->submitted()->create([
        'employee_id' => Employee::factory()->for($foreignTenant),
        'form_template_id' => OnboardingFormTemplate::factory()->for($foreignTenant),
    ]);
    expect($policy->reject($actor, $foreign))->toBeFalse();
})->with([
    ['tenant', true], ['read', false], ['linked', false], ['other establishment', false],
]);
