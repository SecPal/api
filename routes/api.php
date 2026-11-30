<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Http\Controllers\Api\V1\ActivityLogController;
use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\BootstrapController;
use App\Http\Controllers\Api\V1\ContractController;
use App\Http\Controllers\Api\V1\CostCenterAllocationController;
use App\Http\Controllers\Api\V1\CostCenterController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerEstablishmentController;
use App\Http\Controllers\Api\V1\DomainLookupController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeQualificationController;
use App\Http\Controllers\Api\V1\InternalCostCenterController;
use App\Http\Controllers\Api\V1\OnboardingController;
use App\Http\Controllers\Api\V1\PushDeviceRegistrationController;
use App\Http\Controllers\Api\V1\QualificationController;
use App\Http\Controllers\Api\V1\ReleaseController;
use App\Http\Controllers\Api\V1\ServiceBookingController;
use App\Http\Controllers\Api\V1\SiteController;
use App\Http\Controllers\Api\V1\SourceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\EmploymentController;
use App\Http\Controllers\IdentityEmailChangeController;
use App\Http\Controllers\PersonController;
use App\Http\Middleware\EnsureBrowserSessionLoginContext;
use App\Http\Middleware\RestoreSessionFromRememberToken;
use App\Http\Middleware\SetLocaleFromHeader;
use App\Models\Contract;
use App\Models\CostCenterAllocation;
use App\Models\ServiceBooking;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// API v1 routes
Route::prefix('v1')->group(function () {
    App\Http\Routes\MembershipContextRoutes::register();
    App\Http\Routes\PersonnelEvidenceRoutes::register();
    App\Http\Routes\TenantInvitationRoutes::register();

    Route::middleware(['auth:sanctum', 'ability:'.User::API_ACCESS_ABILITY])->group(static function (): void {
        Route::post('/employees', [EmployeeController::class, 'store']);
        Route::get('/establishments', [App\Http\Controllers\EstablishmentController::class, 'index']);
        Route::get('/establishments/{establishment}', [App\Http\Controllers\EstablishmentController::class, 'show'])->whereUuid('establishment');
        Route::get('/access-administration/recipients', [App\Http\Controllers\AccessRecipientController::class, 'index']);
        Route::get('/memberships/{membershipId}/access-assignments', [App\Http\Controllers\AccessAssignmentController::class, 'index']);
        Route::post('/memberships/{membershipId}/access-assignments', [App\Http\Controllers\AccessAssignmentController::class, 'store']);
        Route::delete('/memberships/{membershipId}/access-assignments/{assignmentId}', [App\Http\Controllers\AccessAssignmentController::class, 'destroy']);
    });
    Route::withoutMiddleware([
        EnsureFrontendRequestsAreStateful::class,
        RestoreSessionFromRememberToken::class,
        SetLocaleFromHeader::class,
    ])->group(function (): void {
        Route::get('/bootstrap', [BootstrapController::class, 'show'])
            ->middleware('throttle:bootstrap');
        Route::get('/release', [ReleaseController::class, 'show'])
            ->middleware('throttle:release');
        Route::get('/source', [SourceController::class, 'show'])
            ->middleware('throttle:source-offer');
    });

    // Authentication routes (public)
    // SPA Login (session-based, for web browsers)
    // EnsureFrontendRequestsAreStateful middleware handles session/cookie middleware automatically
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware(['throttle:login', EnsureBrowserSessionLoginContext::class]);
    // Token Login (for mobile/native apps)
    Route::post('/auth/token', [AuthController::class, 'token'])
        ->middleware('throttle:login');
    Route::post('/auth/token/passkeys/challenges', [AuthController::class, 'startTokenPasskeyAuthenticationChallenge'])
        ->middleware('throttle:passkey-challenge');
    Route::post('/auth/token/passkeys/challenges/{challengeId}/verify', [AuthController::class, 'verifyTokenPasskeyAuthenticationChallenge'])
        ->middleware('throttle:passkey-verify');
    Route::post('/auth/passkeys/challenges', [AuthController::class, 'startPasskeyAuthenticationChallenge'])
        ->middleware('throttle:passkey-challenge');
    Route::post('/auth/passkeys/challenges/{challengeId}/verify', [AuthController::class, 'verifyPasskeyAuthenticationChallenge'])
        ->middleware('throttle:passkey-verify');
    Route::post('/auth/mfa-challenges/{challengeId}/verify', [AuthController::class, 'verifyMfaChallenge'])
        ->middleware('throttle:mfa-challenge');
    Route::post('/auth/password-reset-requests', [AuthController::class, 'passwordResetRequest'])
        ->middleware('throttle:password-reset');

    // Mailbox proofs supply their own authorization. Browser sessions are unnecessary.
    Route::withoutMiddleware([
        EnsureFrontendRequestsAreStateful::class,
        RestoreSessionFromRememberToken::class,
        SetLocaleFromHeader::class,
    ])->group(function (): void {
        Route::post('/auth/password-reset-requests/{operationId}/consume', [AuthController::class, 'passwordReset'])
            ->middleware('throttle:password-reset');
        Route::post('/auth/email/verifications/{operationId}/consume', [AuthController::class, 'verifyEmail'])
            ->middleware('throttle:email-verification');
        Route::post('/auth/email-change-requests/{operationId}/consume', [IdentityEmailChangeController::class, 'consume'])
            ->middleware('throttle:email-verification');
    });

    // Protected routes (require auth:sanctum)
    Route::middleware(['auth:sanctum', 'ability:'.User::API_ACCESS_ABILITY])->group(function () {
        // Token logout (for Bearer token auth - mobile/native apps)
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);
        Route::post('/auth/email/verification-notification', [AuthController::class, 'sendVerificationNotification'])
            ->middleware('throttle:6,1');
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/me/email-change-requests', [IdentityEmailChangeController::class, 'start'])->middleware('throttle:mfa');
        Route::post('/me/email-change-requests/passkey-challenge', [IdentityEmailChangeController::class, 'preparePasskey'])->middleware('throttle:passkey-challenge');
        Route::put('/me/notification-installations/{installationId}', [PushDeviceRegistrationController::class, 'upsert'])
            ->whereUuid('installationId')->middleware('membership.active:fenced');
        Route::delete('/me/notification-installations/{installationId}', [PushDeviceRegistrationController::class, 'destroy'])
            ->whereUuid('installationId')->middleware('membership.active:fenced');

        Route::middleware('throttle:address-autocomplete')->group(function () {
            Route::get('/addresses/de/streets', [AddressController::class, 'streets']);
            Route::get('/addresses/de/localities', [AddressController::class, 'localities']);
            Route::get('/addresses/de/status', [AddressController::class, 'status']);
        });

        Route::middleware('verified')->group(function () {
            Route::patch('/me/language', [AuthController::class, 'updateLanguage']);
            Route::get('/me/mfa', [AuthController::class, 'mfaStatus']);
            Route::get('/me/passkeys', [AuthController::class, 'listPasskeys']);
            Route::post('/me/passkeys/challenges/registration', [AuthController::class, 'startPasskeyRegistrationChallenge'])
                ->middleware('throttle:passkey-challenge');
            Route::post('/me/passkeys/challenges/registration/{challengeId}/verify', [AuthController::class, 'verifyPasskeyRegistrationChallenge'])
                ->middleware('throttle:passkey-verify');
            Route::delete('/me/passkeys/{credentialId}', [AuthController::class, 'deletePasskey'])
                ->middleware('throttle:passkey-verify');
            Route::delete('/me/mfa', [AuthController::class, 'disableMfa'])
                ->middleware('throttle:mfa');
            Route::post('/me/mfa/totp/enrollment', [AuthController::class, 'startTotpEnrollment'])
                ->middleware('throttle:mfa');
            Route::post('/me/mfa/totp/enrollment/confirm', [AuthController::class, 'confirmTotpEnrollment'])
                ->middleware('throttle:mfa');
            Route::post('/me/mfa/recovery-codes/regenerate', [AuthController::class, 'regenerateRecoveryCodes'])
                ->middleware('throttle:mfa');

            Route::delete('/users/{user}/mfa', [AuthController::class, 'resetUserMfa'])
                ->whereUuid('user')->middleware('throttle:mfa-user-reset');

            Route::middleware('membership.active:fenced')->group(function (): void {
                Route::get('/contracts', [ContractController::class, 'index'])
                    ->can('viewAny', Contract::class);
                Route::post('/contracts', [ContractController::class, 'store'])
                    ->can('create', Contract::class);
                Route::get('/contracts/{contract}', [ContractController::class, 'show'])
                    ->can('viewAny', Contract::class);
                Route::patch('/contracts/{contract}', [ContractController::class, 'update'])
                    ->can('update', Contract::class);
                Route::post('/contracts/{contract}/retire', [ContractController::class, 'retire'])
                    ->can('retire', Contract::class);

                Route::get('/service-bookings', [ServiceBookingController::class, 'index'])
                    ->can('viewAny', ServiceBooking::class);
                Route::post('/service-bookings', [ServiceBookingController::class, 'store'])
                    ->can('create', ServiceBooking::class);
                Route::get('/service-bookings/{serviceBooking}', [ServiceBookingController::class, 'show'])
                    ->can('viewAny', ServiceBooking::class);
                Route::patch('/service-bookings/{serviceBooking}', [ServiceBookingController::class, 'update'])
                    ->can('update', ServiceBooking::class);
                Route::post('/service-bookings/{serviceBooking}/retire', [ServiceBookingController::class, 'retire'])
                    ->can('retire', ServiceBooking::class);
                Route::get('/service-bookings/{serviceBooking}/cost-center-allocations', [CostCenterAllocationController::class, 'show'])
                    ->can('viewAny', CostCenterAllocation::class);
                Route::put('/service-bookings/{serviceBooking}/cost-center-allocations', [CostCenterAllocationController::class, 'update'])
                    ->can('update', CostCenterAllocation::class);

            });

            Route::middleware('membership.active:fenced')->group(function (): void {
                Route::get('/internal-cost-centers', [InternalCostCenterController::class, 'index'])
                    ->can('viewAny', App\Models\InternalCostCenter::class);
                Route::post('/internal-cost-centers', [InternalCostCenterController::class, 'store'])
                    ->can('create', App\Models\InternalCostCenter::class);
                Route::get('/internal-cost-centers/{internalCostCenter}', [InternalCostCenterController::class, 'show'])
                    ->can('viewAny', App\Models\InternalCostCenter::class);
                Route::patch('/internal-cost-centers/{internalCostCenter}', [InternalCostCenterController::class, 'update'])
                    ->can('update', App\Models\InternalCostCenter::class);
                Route::post('/internal-cost-centers/{internalCostCenter}/deactivate', [InternalCostCenterController::class, 'deactivate'])
                    ->can('deactivate', App\Models\InternalCostCenter::class);

            });

            // Tenant-scoped Person endpoints
            Route::prefix('tenants/{tenant}')->middleware('membership.active:fenced')->group(function () {
                Route::post('/persons', [PersonController::class, 'store']);
                Route::get('/persons/by-email', [PersonController::class, 'byEmail']);
            });

            // ==========================================================================
            // Customer & Site Management REST API (Issue #313 - Epic #210 Phase 1)
            // ==========================================================================

            Route::get('/lookups/establishments/{establishment}/customers', [DomainLookupController::class, 'customers'])
                ->whereUuid('establishment');

            Route::middleware('membership.active:fenced')->group(function () {
                Route::get('/customers', [CustomerController::class, 'index']);
                Route::post('/customers', [CustomerController::class, 'store']);
                Route::get('/customers/{customer}', [CustomerController::class, 'show'])->whereUuid('customer');
                Route::put('/customers/{customer}/transactional-edit', [CustomerController::class, 'transactionalEdit'])
                    ->whereUuid('customer');
                Route::patch('/customers/{customer}', [CustomerController::class, 'update'])->whereUuid('customer');
                Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->whereUuid('customer');
                // Nested resource: customer's sites
                Route::get('/customers/{customer}/sites', [CustomerController::class, 'sites'])->whereUuid('customer');

            });

            Route::middleware('membership.active:fenced')->group(function () {
                Route::get('/customer-establishments', [CustomerEstablishmentController::class, 'index']);
                Route::post('/customer-establishments', [CustomerEstablishmentController::class, 'store']);
                Route::get('/customer-establishments/{customer_establishment}', [CustomerEstablishmentController::class, 'show'])->whereUuid('customer_establishment');
                Route::patch('/customer-establishments/{customer_establishment}', [CustomerEstablishmentController::class, 'update'])->whereUuid('customer_establishment');
                Route::delete('/customer-establishments/{customer_establishment}', [CustomerEstablishmentController::class, 'destroy'])->whereUuid('customer_establishment');
            });

            Route::middleware('membership.active:fenced')->group(function () {
                Route::get('/sites', [SiteController::class, 'index']);
                Route::post('/sites', [SiteController::class, 'store']);
                Route::get('/sites/{site}', [SiteController::class, 'show'])->whereUuid('site');
                Route::patch('/sites/{site}', [SiteController::class, 'update'])->whereUuid('site');
                Route::delete('/sites/{site}', [SiteController::class, 'destroy'])->whereUuid('site');
            });

            Route::middleware('membership.active:fenced')->scopeBindings()->group(function () {
                // Nested resource: site's cost centers
                Route::get('/sites/{site}/cost-centers', [CostCenterController::class, 'index']);
                Route::post('/sites/{site}/cost-centers', [CostCenterController::class, 'store']);
                Route::get('/sites/{site}/cost-centers/{costCenter}', [CostCenterController::class, 'show']);
                Route::put('/sites/{site}/cost-centers/{costCenter}', [CostCenterController::class, 'update']);
                Route::delete('/sites/{site}/cost-centers/{costCenter}', [CostCenterController::class, 'destroy']);
            });

            // ==========================================================================
            // Employee Management REST API (Issue #323 - Epic #211 Phase 5)
            // ==========================================================================

            Route::middleware('membership.active:fenced')->group(function () {
                Route::get('/employees', [EmployeeController::class, 'index']);
                Route::get('/employees/compliance-alerts', [EmployeeController::class, 'complianceAlerts']);
                Route::get('/employees/{employee}', [EmployeeController::class, 'show'])->whereUuid('employee');
                Route::patch('/employees/{employee}', [EmployeeController::class, 'update'])->whereUuid('employee');
                Route::delete('/employees/{employee}', [EmployeeController::class, 'destroy'])->whereUuid('employee');

                Route::prefix('/employees/{employee}')->controller(EmploymentController::class)->group(function (): void {
                    Route::get('/employment-periods', 'index')->whereUuid('employee');
                    Route::post('/employment-periods', 'store')->whereUuid('employee')->name('employment-periods.store');
                    Route::get('/employment-periods/{period}/applicable-terms', 'applicableTerms')->whereUuid(['employee', 'period']);
                    Route::get('/establishment-assignments', 'effectiveAssignment')->whereUuid('employee');
                    Route::post('/establishment-assignments', 'schedule')->whereUuid('employee');
                });
            });

            // Qualifications (system + custom)
            Route::middleware('membership.active:fenced')->group(function () {
                Route::get('/qualifications', [QualificationController::class, 'index']);
                Route::post('/qualifications', [QualificationController::class, 'store']);
                Route::get('/qualifications/{qualification}', [QualificationController::class, 'show']);
                Route::patch('/qualifications/{qualification}', [QualificationController::class, 'update']);
                Route::delete('/qualifications/{qualification}', [QualificationController::class, 'destroy']);
            });

            // Employee Qualifications (assignments)
            Route::middleware('membership.active:fenced')->group(function () {
                Route::get('/employees/{employee}/qualifications', [EmployeeQualificationController::class, 'index']);
                Route::post('/employees/{employee}/qualifications', [EmployeeQualificationController::class, 'store']);
                Route::get('/employee-qualifications/{employeeQualification}', [EmployeeQualificationController::class, 'show']);
                Route::patch('/employee-qualifications/{employeeQualification}', [EmployeeQualificationController::class, 'update']);
                Route::delete('/employee-qualifications/{employeeQualification}', [EmployeeQualificationController::class, 'destroy']);
            });

        });

        // Onboarding (pre-contract employees only)
        Route::middleware('membership.active:onboarding.self.read')->group(function () {
            Route::get('/onboarding/steps', [OnboardingController::class, 'getSteps']);
            Route::get('/onboarding/nationalities', [OnboardingController::class, 'getNationalities']);
            Route::get('/onboarding/templates', [OnboardingController::class, 'getTemplates']);
            Route::get('/onboarding/templates/{template}', [OnboardingController::class, 'getTemplate']);
            Route::get('/onboarding/submissions', [OnboardingController::class, 'getSubmissions']);
            Route::get('/onboarding/completion-status', [OnboardingController::class, 'getCompletionStatus']);
        });
        Route::middleware('membership.active:onboarding.self.update')->group(function () {
            Route::post('/onboarding/submissions', [OnboardingController::class, 'submitForm']);
            Route::patch('/onboarding/submissions/{submission}', [OnboardingController::class, 'updateSubmission'])->whereUuid('submission');
        });

        Route::middleware(['verified', 'membership.active:fenced'])->group(function () {
            // HR approval endpoints
            Route::post('/onboarding-review/submissions/{submission}/approve', [OnboardingController::class, 'approveSubmission'])->whereUuid('submission');
            Route::post('/onboarding-review/submissions/{submission}/reject', [OnboardingController::class, 'rejectSubmission'])->whereUuid('submission');
            Route::post('/onboarding-review/employees/{employee}/confirm', [OnboardingController::class, 'confirmEmployeeOnboarding'])->whereUuid('employee');
        });

        Route::middleware('verified')->group(function () {
            Route::get('/activity-logs', [ActivityLogController::class, 'index'])->middleware('membership.active');
            Route::get('/activity-logs/{activity}', [ActivityLogController::class, 'show'])->whereNumber('activity');
            Route::get('/activity-logs/{activity}/verify', [ActivityLogController::class, 'verify'])->whereNumber('activity');
        });
    });
});
