<?php

// SPDX-FileCopyrightText: 2025 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mail;

use App\Models\Employee;
use App\Services\TenantPayloadCipher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use SensitiveParameter;

/**
 * OnboardingNameChangedMail sent to HR when employee changes name during onboarding.
 *
 * Notifies HR about name corrections with severity indicators:
 * - Minor (>80% similar): Likely typo correction
 * - Medium (50-80% similar): Significant change (additional name, hyphenation)
 * - Major (<50% similar): Fundamental change (blocked by system)
 */
class OnboardingNameChangedMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    private const PURPOSE = 'employee-onboarding-name-notice';

    private string $changeSnapshot;

    /**
     * Create a new message instance.
     *
     * @param  Employee  $employee  Employee who changed name
     * @param  string  $oldFirstName  Original first name
     * @param  string  $oldLastName  Original last name
     * @param  array{allowed: bool, severity: string, similarity: float, message: string|null}|null  $firstNameValidation  First name validation result
     * @param  array{allowed: bool, severity: string, similarity: float, message: string|null}|null  $lastNameValidation  Last name validation result
     */
    public function __construct(
        public Employee $employee,
        #[SensitiveParameter] string $oldFirstName,
        #[SensitiveParameter] string $oldLastName,
        ?array $firstNameValidation,
        ?array $lastNameValidation,
    ) {
        $this->changeSnapshot = app(TenantPayloadCipher::class)->seal(
            $employee->tenant_id, self::PURPOSE, $employee->id, json_encode([
                'oldFirstName' => $oldFirstName,
                'oldLastName' => $oldLastName,
                'firstNameSeverity' => $firstNameValidation['severity'] ?? 'none',
                'lastNameSeverity' => $lastNameValidation['severity'] ?? 'none',
                'firstNameSimilarity' => $firstNameValidation['similarity'] ?? 100,
                'lastNameSimilarity' => $lastNameValidation['similarity'] ?? 100,
            ], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $appName = config('app.name');

        return new Envelope(
            subject: is_string($appName) ? __('HR Alert: Name Change During Onboarding – :app_name', ['app_name' => $appName]) : __('HR Alert: Name Change During Onboarding'),
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        $snapshot = app(TenantPayloadCipher::class)->open(
            $this->employee->tenant_id, self::PURPOSE, $this->employee->id, $this->changeSnapshot,
        );
        try {
            /** @var array{oldFirstName: string, oldLastName: string, firstNameSeverity: string, lastNameSeverity: string, firstNameSimilarity: float|int, lastNameSimilarity: float|int} $changes */
            $changes = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        } finally {
            sodium_memzero($snapshot);
        }

        return new Content(
            markdown: 'emails.hr.onboarding-name-changed',
            with: [
                'employee' => $this->employee,
                ...$changes,
                'newFirstName' => $this->employee->first_name,
                'newLastName' => $this->employee->last_name,
                'firstNameChanged' => $changes['oldFirstName'] !== $this->employee->first_name,
                'lastNameChanged' => $changes['oldLastName'] !== $this->employee->last_name,
            ],
        );
    }
}
