<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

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
 * Queued mail to notify an employee when one or more compliance documents
 * reach a warning (30 days), critical (7 days), or expired (-1 day) milestone.
 */
class EmployeeComplianceAlertMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    private const PURPOSE = 'employee-compliance-notice';

    private string $documentSnapshot;

    /**
     * @param  array<int, array{type: string, label: string, expiry: string, status: string, days_until_expiry: int}>  $documents
     */
    public function __construct(
        public Employee $employee,
        #[SensitiveParameter] array $documents,
        public string $severity,
    ) {
        $this->documentSnapshot = app(TenantPayloadCipher::class)->seal(
            $employee->tenant_id, self::PURPOSE, $employee->id, json_encode($documents, JSON_THROW_ON_ERROR),
        );
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('emails.compliance_alert.subject', [
                'severity' => __('emails.compliance_alert.severities.'.$this->severity),
            ]),
            to: $this->employee->email ? [$this->employee->email] : [],
        );
    }

    public function content(): Content
    {
        $snapshot = app(TenantPayloadCipher::class)->open(
            $this->employee->tenant_id, self::PURPOSE, $this->employee->id, $this->documentSnapshot,
        );
        try {
            $documents = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        } finally {
            sodium_memzero($snapshot);
        }

        return new Content(
            markdown: 'emails.employees.compliance-alert',
            with: [
                'employee' => $this->employee,
                'documents' => $documents,
                'severity' => $this->severity,
            ],
        );
    }
}
