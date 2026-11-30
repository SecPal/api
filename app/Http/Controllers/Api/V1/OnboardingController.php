<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\BindActiveMembership;
use App\Http\Requests\SubmitOnboardingFormRequest;
use App\Http\Requests\UpdateOnboardingSubmissionRequest;
use App\Http\Resources\EmployeeResource;
use App\Http\Resources\OnboardingFormSubmissionResource;
use App\Http\Resources\OnboardingFormTemplateResource;
use App\Models\Employee;
use App\Models\OnboardingFormSubmission;
use App\Models\OnboardingFormTemplate;
use App\Services\EmploymentService;
use App\Services\GlobalIdentity\IdentityDisplay;
use App\Services\OnboardingCompletionService;
use App\Services\OnboardingFormDataSchemaValidationService;
use App\Services\OnboardingResidentialAddressHistorySyncService;
use App\Services\OnboardingSchemaLocalizationService;
use App\Services\OnboardingTaxIdentificationSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OnboardingController handles pre-contract employee onboarding workflows.
 *
 * Pre-contract employees can:
 * - View onboarding steps
 * - View/submit onboarding forms
 *
 * Self-service uses the linked Employee and explicit membership permissions.
 */
class OnboardingController extends Controller
{
    public function __construct(
        private readonly OnboardingSchemaLocalizationService $onboardingSchemaLocalizationService,
        private readonly OnboardingFormDataSchemaValidationService $onboardingFormDataSchemaValidationService,
        private readonly OnboardingCompletionService $onboardingCompletionService,
        private readonly OnboardingResidentialAddressHistorySyncService $onboardingResidentialAddressHistorySyncService,
        private readonly OnboardingTaxIdentificationSyncService $onboardingTaxIdentificationSyncService,
        private readonly IdentityDisplay $identityDisplay,
        private readonly EmploymentService $employment,
    ) {}

    /**
     * Get onboarding steps for authenticated pre-contract employee.
     *
     * GET /api/v1/onboarding/steps
     *
     * Returns onboarding_steps JSON from employee record.
     */
    public function getSteps(Request $request): JsonResponse
    {
        $employee = $this->linkedEmployee($request);

        if ($employee->status !== Employee::STATUS_PRE_CONTRACT) {
            return response()->json([
                'message' => __('Onboarding is only available for pre-contract employees'),
            ], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'data' => [
                'employee_id' => $employee->id,
                'status' => $employee->status,
                'employment_start' => $this->employment->onboardingStart($employee->tenant_id, $employee->id, now()),
                'onboarding_steps' => $employee->onboarding_steps,
                'onboarding_started_at' => \App\Support\ApiTimestamp::nullable($employee->onboarding_started_at),
                'onboarding_completed' => $employee->onboarding_completed,
                'onboarding_completed_at' => \App\Support\ApiTimestamp::nullable($employee->onboarding_completed_at),
            ],
        ]);
    }

    /**
     * Get available onboarding form templates.
     *
     * GET /api/v1/onboarding/templates
     *
     * Returns system templates + tenant-specific custom templates.
     */
    public function getTemplates(Request $request): JsonResponse
    {
        $tenantId = $this->linkedEmployee($request)->tenant_id;

        $templates = OnboardingFormTemplate::where(function ($q) use ($tenantId) {
            $q->whereNull('tenant_id')
                ->orWhere('tenant_id', $tenantId);
        })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $this->prepareLocalizedTemplates($templates, $this->resolveTemplateLocale($request));

        return response()->json([
            'data' => OnboardingFormTemplateResource::collection($templates),
        ]);
    }

    /**
     * Get a localized nationality list for onboarding forms.
     *
     * GET /api/v1/onboarding/nationalities
     *
     * Source: static ISO alpha-2 code list in config/onboarding_nationalities.php.
     * Display names are localized using the resolved onboarding locale.
     */
    public function getNationalities(Request $request): JsonResponse
    {
        $this->linkedEmployee($request);
        $locale = $this->resolveTemplateLocale($request);
        $configuredCodes = config('onboarding_nationalities.iso_alpha2_codes', []);

        if (! is_array($configuredCodes)) {
            $configuredCodes = [];
        }

        $options = [];

        foreach ($configuredCodes as $code) {
            if (! is_string($code) || ! preg_match('/^[A-Z]{2}$/', $code)) {
                continue;
            }

            $options[] = [
                'code' => $code,
                'name' => $this->resolveCountryDisplayName($code, $locale),
            ];
        }

        $collator = class_exists(\Collator::class) ? \Collator::create($locale) : null;

        usort($options, static function (array $left, array $right) use ($collator): int {
            $leftName = (string) $left['name'];
            $rightName = (string) $right['name'];

            if ($collator instanceof \Collator) {
                $comparison = $collator->compare($leftName, $rightName);

                if ($comparison !== false) {
                    return $comparison;
                }
            }

            return strcasecmp($leftName, $rightName);
        });

        return response()->json([
            'data' => $options,
        ]);
    }

    /**
     * Get a specific form template.
     *
     * GET /api/v1/onboarding/templates/{template}
     */
    public function getTemplate(Request $request, OnboardingFormTemplate $template): JsonResponse
    {
        $employee = $this->linkedEmployee($request);
        abort_if($template->tenant_id !== null && $template->tenant_id !== $employee->tenant_id, 404);

        $this->prepareLocalizedTemplate($template, $this->resolveTemplateLocale($request));

        return response()->json([
            'data' => new OnboardingFormTemplateResource($template),
        ]);
    }

    /**
     * Get authenticated employee's form submissions.
     *
     * GET /api/v1/onboarding/submissions
     */
    public function getSubmissions(Request $request): JsonResponse
    {
        $employee = $this->linkedEmployee($request);

        $submissions = $employee->onboardingSubmissions()
            ->with('formTemplate')
            ->get();

        $this->prepareLocalizedSubmissionTemplates($submissions, $this->resolveTemplateLocale($request));

        return response()->json([
            'data' => OnboardingFormSubmissionResource::collection($submissions),
        ]);
    }

    /**
     * Submit an onboarding form.
     *
     * POST /api/v1/onboarding/submissions
     *
     * Creates or updates form submission (draft or submitted status).
     */
    public function submitForm(SubmitOnboardingFormRequest $request): JsonResponse
    {
        $employee = $this->linkedEmployee($request);

        $employee = $employee->normalizeAuthenticatedOnboardingWorkflow();

        if ($employee->status !== Employee::STATUS_PRE_CONTRACT) {
            return response()->json([
                'message' => __('Onboarding forms can only be submitted by pre-contract employees'),
            ], Response::HTTP_FORBIDDEN);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        // Check if submission already exists
        $existing = OnboardingFormSubmission::where('employee_id', $employee->id)
            ->where('form_template_id', $validated['form_template_id'])
            ->first();

        if ($existing && $existing->status === 'submitted') {
            return response()->json([
                'message' => __('Form has already been submitted and is awaiting review'),
            ], Response::HTTP_CONFLICT);
        }

        if ($existing && $existing->status === 'approved') {
            return response()->json([
                'message' => __('Form has already been reviewed and cannot be modified'),
            ], Response::HTTP_CONFLICT);
        }

        $status = $validated['status'] ?? 'submitted';
        $submittedAt = $status === 'submitted' ? now() : null;

        $template = OnboardingFormTemplate::query()
            ->whereKey($validated['form_template_id'])
            ->where(function ($q) use ($employee): void {
                $q->whereNull('tenant_id')->orWhere('tenant_id', $employee->tenant_id);
            })
            ->firstOrFail();

        /** @var array<string, mixed> $formData */
        $formData = (array) ($validated['form_data'] ?? []);
        $this->onboardingFormDataSchemaValidationService->assertMatchesTemplate(
            $template,
            $formData,
            $status === 'submitted',
            $employee,
        );
        $submission = DB::transaction(function () use ($existing, $validated, $formData, $status, $submittedAt, $employee): OnboardingFormSubmission {
            if ($existing) {
                // Update existing draft
                $existing->update([
                    'form_data' => $formData,
                    'status' => $status,
                    'submitted_at' => $submittedAt,
                    'reviewed_by' => $existing->status === 'rejected' ? null : $existing->reviewed_by,
                    'reviewed_at' => $existing->status === 'rejected' ? null : $existing->reviewed_at,
                    'review_notes' => $existing->status === 'rejected' ? null : $existing->review_notes,
                ]);
                $existing->refresh();
                $created = $existing;
            } else {
                // Create new submission
                $created = OnboardingFormSubmission::create([
                    'tenant_id' => $employee->tenant_id,
                    'employee_id' => $employee->id,
                    'form_template_id' => $validated['form_template_id'],
                    'form_data' => $formData,
                    'status' => $status,
                    'submitted_at' => $submittedAt,
                ]);
            }

            $targetWorkflowStatus = $status === 'submitted'
                ? Employee::WORKFLOW_STATUS_SUBMITTED_FOR_REVIEW
                : Employee::WORKFLOW_STATUS_IN_PROGRESS;

            if (! $employee->canTransitionOnboardingWorkflowTo($targetWorkflowStatus)) {
                throw ValidationException::withMessages([
                    'onboarding_workflow_status' => __('Cannot submit: onboarding workflow is not in an expected state for this action'),
                ]);
            }

            $employee->transitionOnboardingWorkflowTo($targetWorkflowStatus);

            return $created;
        });

        $submission->load('formTemplate');

        // Check if onboarding is now complete (only for submitted, not draft)
        if ($status === 'submitted') {
            app(OnboardingCompletionService::class)->checkCompletion($employee);
        }

        $this->prepareLocalizedSubmissionTemplate($submission, $this->resolveTemplateLocale($request));

        return response()->json([
            'data' => new OnboardingFormSubmissionResource($submission),
        ], $existing ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * Update an editable onboarding submission.
     *
     * PATCH /v1/onboarding/submissions/{submission}
     */
    public function updateSubmission(UpdateOnboardingSubmissionRequest $request, OnboardingFormSubmission $submission): JsonResponse
    {
        $employee = $this->linkedEmployee($request);
        abort_if($submission->tenant_id !== $employee->tenant_id || $submission->employee_id !== $employee->id, 404);

        if (! in_array($submission->status, ['draft', 'rejected'], true)) {
            $message = match ($submission->status) {
                'submitted' => __('Form has already been submitted and is awaiting review'),
                'approved' => __('Form has already been reviewed and approved'),
                default => __('Form cannot be updated in its current state'),
            };

            return response()->json(['message' => $message], Response::HTTP_CONFLICT);
        }

        $employee = $employee->normalizeAuthenticatedOnboardingWorkflow();

        if ($employee->status !== Employee::STATUS_PRE_CONTRACT) {
            return response()->json([
                'message' => __('This action is only available for pre-contract employees'),
            ], Response::HTTP_FORBIDDEN);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();
        $wasRejected = $submission->status === 'rejected';
        $status = array_key_exists('status', $validated)
            ? $validated['status']
            : ($wasRejected ? 'draft' : $submission->status);
        $submittedAt = $status === 'submitted' ? now() : null;
        $shouldResetReview = $wasRejected && $status !== 'rejected';

        $submission->loadMissing('formTemplate');
        $formTemplate = $submission->formTemplate;
        if ($formTemplate === null) {
            return response()->json([
                'message' => __('Form template not found for this submission'),
            ], Response::HTTP_NOT_FOUND);
        }

        /** @var array<string, mixed> $storedFormData */
        $storedFormData = is_array($submission->form_data) ? $submission->form_data : [];

        // Guard: a list-type root payload cannot be safely merged into the stored
        // associative object; treat it as if no form_data was provided to prevent
        // numeric keys from corrupting the stored structure.
        /** @var non-empty-array<string, mixed>|null $incomingFormData */
        $incomingFormData = isset($validated['form_data']) && is_array($validated['form_data']) && ! array_is_list($validated['form_data'])
            ? $validated['form_data']
            : null;

        /** @var array<string, mixed> $effectiveFormData */
        $effectiveFormData = is_array($incomingFormData)
            ? $this->mergeSubmissionFormData($storedFormData, $incomingFormData)
            : $storedFormData;

        $this->onboardingFormDataSchemaValidationService->assertMatchesTemplate(
            $formTemplate,
            $effectiveFormData,
            $status === 'submitted',
            $employee,
        );
        $submission = DB::transaction(function () use ($employee, $status, $submittedAt, $submission, $effectiveFormData, $shouldResetReview): OnboardingFormSubmission {
            $submission->update([
                'form_data' => $effectiveFormData,
                'status' => $status,
                'submitted_at' => $submittedAt,
                'reviewed_by' => $shouldResetReview ? null : $submission->reviewed_by,
                'reviewed_at' => $shouldResetReview ? null : $submission->reviewed_at,
                'review_notes' => $shouldResetReview ? null : $submission->review_notes,
            ]);

            $targetWorkflowStatus = $status === 'submitted'
                ? Employee::WORKFLOW_STATUS_SUBMITTED_FOR_REVIEW
                : Employee::WORKFLOW_STATUS_IN_PROGRESS;

            if (! $employee->canTransitionOnboardingWorkflowTo($targetWorkflowStatus)) {
                throw ValidationException::withMessages([
                    'onboarding_workflow_status' => __('Cannot submit: onboarding workflow is not in an expected state for this action'),
                ]);
            }

            $employee->transitionOnboardingWorkflowTo($targetWorkflowStatus);

            $submission->refresh();

            return $submission;
        });

        $submission->load('formTemplate');

        if ($status === 'submitted') {
            app(OnboardingCompletionService::class)->checkCompletion($employee);
        }

        $this->prepareLocalizedSubmissionTemplate($submission, $this->resolveTemplateLocale($request));

        return response()->json([
            'data' => new OnboardingFormSubmissionResource($submission),
        ]);
    }

    /**
     * @param  array<string, mixed>  $storedFormData
     * @param  array<string, mixed>  $incomingFormData
     * @return array<string, mixed>
     */
    private function mergeSubmissionFormData(array $storedFormData, array $incomingFormData): array
    {
        $mergedFormData = $storedFormData;

        foreach ($incomingFormData as $key => $value) {
            if ($value === null) {
                unset($mergedFormData[$key]);

                continue;
            }

            $existingValue = $mergedFormData[$key] ?? null;

            if (
                is_array($value)
                && is_array($existingValue)
                && ! array_is_list($value)
                && ! array_is_list($existingValue)
            ) {
                /** @var array<string, mixed> $existingNestedValue */
                $existingNestedValue = $existingValue;

                /** @var array<string, mixed> $incomingNestedValue */
                $incomingNestedValue = $value;

                $mergedFormData[$key] = $this->mergeSubmissionFormData(
                    $existingNestedValue,
                    $incomingNestedValue,
                );

                continue;
            }

            $mergedFormData[$key] = $value;
        }

        return $mergedFormData;
    }

    /**
     * Approve onboarding form submission (HR only).
     *
     * POST /v1/onboarding-review/submissions/{submission}/approve
     */
    public function approveSubmission(Request $request, string $submission): JsonResponse
    {
        $submission = $this->reviewSubmission($request, $submission);
        $this->authorize('approve', $submission);

        if ($submission->status !== 'submitted') {
            return response()->json([
                'message' => __('Only submitted forms can be approved'),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var \App\Models\User $user */
        $user = $request->user();

        DB::transaction(function () use ($submission, $user): void {
            $submission->update([
                'status' => 'approved',
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ]);

            $this->onboardingResidentialAddressHistorySyncService->syncFromApprovedSubmission($submission);
            $this->onboardingTaxIdentificationSyncService->syncFromApprovedSubmission($submission);

            /** @var Employee $employee */
            $employee = $submission->employee()->firstOrFail();
            $this->onboardingCompletionService->checkCompletion($employee);
        });

        /** @var OnboardingFormSubmission $fresh */
        $fresh = $submission->fresh();
        $fresh->load(['formTemplate', 'reviewer']);

        $this->prepareLocalizedSubmissionTemplate($fresh, $this->resolveTemplateLocale($request));

        $this->identityDisplay->prepare($fresh, 'reviewer');

        return response()->json([
            'data' => new OnboardingFormSubmissionResource($fresh),
        ]);
    }

    /**
     * Reject onboarding form submission (HR only).
     *
     * POST /v1/onboarding-review/submissions/{submission}/reject
     */
    public function rejectSubmission(Request $request, string $submission): JsonResponse
    {
        $submission = $this->reviewSubmission($request, $submission);
        $this->authorize('reject', $submission);

        if ($submission->status !== 'submitted') {
            return response()->json([
                'message' => __('Only submitted forms can be rejected'),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var array{reason: string} $validated */
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();

        DB::transaction(function () use ($submission, $user, $validated): void {
            $submission->update([
                'status' => 'rejected',
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'review_notes' => $validated['reason'],
            ]);

            /** @var Employee $employee */
            $employee = $submission->employee()->firstOrFail();

            if (! $employee->canTransitionOnboardingWorkflowTo(Employee::WORKFLOW_STATUS_CHANGES_REQUESTED)) {
                throw ValidationException::withMessages([
                    'onboarding_workflow_status' => __('Cannot reject: employee workflow is not in submitted_for_review state'),
                ]);
            }

            $employee->transitionOnboardingWorkflowTo(Employee::WORKFLOW_STATUS_CHANGES_REQUESTED);
        });

        /** @var OnboardingFormSubmission $fresh */
        $fresh = $submission->fresh();
        $fresh->load(['formTemplate', 'reviewer']);

        $this->prepareLocalizedSubmissionTemplate($fresh, $this->resolveTemplateLocale($request));

        $this->identityDisplay->prepare($fresh, 'reviewer');

        return response()->json([
            'data' => new OnboardingFormSubmissionResource($fresh),
        ]);
    }

    /**
     * @param  iterable<OnboardingFormTemplate>  $templates
     */
    private function prepareLocalizedTemplates(iterable $templates, string $locale): void
    {
        foreach ($templates as $template) {
            if (! $template instanceof OnboardingFormTemplate) {
                continue;
            }

            $this->prepareLocalizedTemplate($template, $locale);
        }
    }

    /**
     * @param  iterable<OnboardingFormSubmission>  $submissions
     */
    private function prepareLocalizedSubmissionTemplates(iterable $submissions, string $locale): void
    {
        foreach ($submissions as $submission) {
            if (! $submission instanceof OnboardingFormSubmission) {
                continue;
            }

            $this->prepareLocalizedSubmissionTemplate($submission, $locale);
        }
    }

    private function prepareLocalizedSubmissionTemplate(OnboardingFormSubmission $submission, string $locale): void
    {
        if (! $submission->relationLoaded('formTemplate')) {
            return;
        }

        $template = $submission->formTemplate;

        if (! $template instanceof OnboardingFormTemplate) {
            return;
        }

        $this->prepareLocalizedTemplate($template, $locale);
    }

    private function prepareLocalizedTemplate(OnboardingFormTemplate $template, string $locale): void
    {
        $template->setAttribute(
            OnboardingFormTemplate::LOCALIZED_TEMPLATE_ATTRIBUTE,
            $this->onboardingSchemaLocalizationService->localizeTemplate($template, $locale),
        );
    }

    private function resolveTemplateLocale(Request $request): string
    {
        $preferredLocale = $request->user()?->preferred_locale;

        if (is_string($preferredLocale) && in_array($preferredLocale, OnboardingSchemaLocalizationService::SUPPORTED_LOCALES, true)) {
            return $preferredLocale;
        }

        $requestLocale = $request->getPreferredLanguage(OnboardingSchemaLocalizationService::SUPPORTED_LOCALES);

        return is_string($requestLocale) ? $requestLocale : OnboardingSchemaLocalizationService::DEFAULT_LOCALE;
    }

    private function resolveCountryDisplayName(string $countryCode, string $locale): string
    {
        $specialLabels = [
            'XK' => [
                'de' => 'Kosovo',
                'en' => 'Kosovo',
            ],
            'XA' => [
                'de' => 'Staatenlos',
                'en' => 'Stateless',
            ],
        ];

        if (isset($specialLabels[$countryCode][$locale])) {
            return $specialLabels[$countryCode][$locale];
        }

        if (! class_exists(\Locale::class)) {
            return $countryCode;
        }

        $displayName = \Locale::getDisplayRegion('-'.$countryCode, $locale);

        if (! is_string($displayName)) {
            return $countryCode;
        }

        $trimmed = trim($displayName);

        return $trimmed !== '' ? $trimmed : $countryCode;
    }

    /**
     * Confirm a pre-contract onboarding dossier after HR/compliance review.
     *
     * POST /v1/onboarding-review/employees/{employee}/confirm
     */
    public function confirmEmployeeOnboarding(Request $request, string $employee): JsonResponse
    {
        $employee = Employee::query()->where('tenant_id', BindActiveMembership::get($request)->tenant_id)
            ->findOrFail($employee);
        $this->authorize('confirmOnboarding', $employee);

        /** @var array{notes?: string|null} $validated */
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $notes = $validated['notes'] ?? null;

        /** @var \App\Models\User $user */
        $user = $request->user();

        /** @var Employee $freshEmployee */
        $freshEmployee = DB::transaction(function () use ($employee, $notes, $user): Employee {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::query()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $fromWorkflowStatus = $lockedEmployee->resolveOnboardingWorkflowStatus();

            if ($lockedEmployee->status !== Employee::STATUS_PRE_CONTRACT) {
                throw ValidationException::withMessages([
                    'status' => __('Only pre-contract employees can be confirmed for onboarding'),
                ]);
            }

            if ($fromWorkflowStatus !== Employee::WORKFLOW_STATUS_SUBMITTED_FOR_REVIEW) {
                throw ValidationException::withMessages([
                    'onboarding_workflow_status' => __('Employee onboarding dossier must be submitted for review before confirmation'),
                ]);
            }

            if (! $lockedEmployee->onboarding_completed) {
                throw ValidationException::withMessages([
                    'onboarding_completed' => __('Employee onboarding dossier must be complete before confirmation'),
                ]);
            }

            $lockedEmployee->transitionOnboardingWorkflowTo(Employee::WORKFLOW_STATUS_CONTRACT_CONFIRMED);
            $lockedEmployee->refresh();

            $employment = $this->employment->basis($lockedEmployee->tenant_id, $lockedEmployee->id, now());
            $lockedEmployee->syncActivationReadinessWorkflow($employment['current'] !== null);
            $lockedEmployee->refresh();

            $toWorkflowStatus = $lockedEmployee->resolveOnboardingWorkflowStatus();

            if ($toWorkflowStatus !== $fromWorkflowStatus) {
                activity('employee-onboarding')
                    ->causedBy($user)
                    ->performedOn($lockedEmployee)
                    ->event('onboarding_contract_confirmed')
                    ->withProperties([
                        'action' => 'onboarding_contract_confirmed',
                        'notes' => $notes,
                        'confirmed_at' => \App\Support\ApiTimestamp::format(now()),
                        'from_workflow_status' => $fromWorkflowStatus,
                        'to_workflow_status' => $toWorkflowStatus,
                        'contract_start_date' => ($employment['current'] ?? $employment['future'])?->valid_from->toDateString(),
                    ])
                    ->log('HR confirmed onboarding dossier and contract state');
            }

            return $lockedEmployee;
        });

        $this->identityDisplay->prepare($freshEmployee, 'user');

        return response()->json([
            'data' => new EmployeeResource($freshEmployee),
        ]);
    }

    /**
     * Get onboarding completion status for authenticated employee.
     *
     * GET /api/v1/onboarding/completion-status
     *
     * Returns:
     * - is_completed: bool - Overall completion status
     * - total_required: int - Total number of required templates
     * - completed_required: int - Number of completed required templates
     * - missing_templates: array - List of templates not yet completed (id, name, description)
     *
     * Protected by auth:sanctum middleware (employee must be authenticated).
     */
    public function getCompletionStatus(Request $request): JsonResponse
    {
        $employee = $this->linkedEmployee($request);

        $status = app(OnboardingCompletionService::class)->getCompletionStatus($employee);

        return response()->json([
            'data' => $status,
        ]);
    }

    private function reviewSubmission(Request $request, string $id): OnboardingFormSubmission
    {
        return OnboardingFormSubmission::query()
            ->where('tenant_id', BindActiveMembership::get($request)->tenant_id)
            ->findOrFail($id);
    }

    private function linkedEmployee(Request $request): Employee
    {
        $actor = BindActiveMembership::get($request);
        $employee = Employee::query()->where('tenant_id', $actor->tenant_id)->findOrFail($actor->employee_id);
        abort_unless($employee->status === Employee::STATUS_PRE_CONTRACT, 403);

        return $employee;
    }
}
