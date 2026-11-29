<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Exceptions\CorruptedEncryptedAttributeException;
use App\Mail\OnboardingNameChangedMail;
use App\Models\Employee;
use App\Models\OnboardingFormSubmission;
use App\Models\OnboardingFormTemplate;
use App\Models\Tenant;
use App\Models\TenantKey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * @property Tenant $tenant
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

describe('OnboardingFormSubmission Encryption', function () {
    test('form_data is encrypted at rest', function () {
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        $template = OnboardingFormTemplate::factory()->create(['tenant_id' => $this->tenant->id]);

        $sensitiveData = [
            'emergency_contact_name' => 'Jane Doe',
            'emergency_contact_phone' => '+49 123 456789',
            'bank_iban' => 'DE89 3704 0044 0532 0130 00',
            'health_insurance_number' => '1234567890',
        ];

        $submission = OnboardingFormSubmission::factory()->create([
            'employee_id' => $employee->id,
            'form_template_id' => $template->id,
            'form_data' => $sensitiveData,
        ]);

        // Read raw encrypted data from database
        $raw = DB::table('onboarding_form_submissions')->where('id', $submission->id)->first();

        // Verify data is encrypted (not plaintext JSON)
        expect($raw->form_data_enc)
            ->toBeString()
            ->not->toContain('Jane Doe')
            ->not->toContain('+49 123')
            ->not->toContain('DE89');

        expect(fn () => Crypt::decryptString($raw->form_data_enc))->toThrow(DecryptException::class);

        // Verify accessor decrypts correctly
        expect($submission->form_data)
            ->toBe($sensitiveData)
            ->and($submission->form_data['emergency_contact_name'])->toBe('Jane Doe')
            ->and($submission->form_data['bank_iban'])->toBe('DE89 3704 0044 0532 0130 00');
    });

    test('review notes and emergency contacts are encrypted at rest', function () {
        $contacts = [['name' => 'Synthetic emergency contact', 'phone' => '+49 123 456789']];
        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,
            'emergency_contacts' => $contacts,
        ]);
        $submission = OnboardingFormSubmission::factory()->create([
            'employee_id' => $employee->id,
            'review_notes' => 'Synthetic confidential review',
        ]);

        expect(DB::table('employees')->where('id', $employee->id)->value('emergency_contacts_enc'))
            ->not->toContain('Synthetic emergency contact')
            ->and(DB::table('onboarding_form_submissions')->where('id', $submission->id)->value('review_notes_enc'))
            ->not->toContain('Synthetic confidential review')
            ->and($employee->fresh()->emergency_contacts)->toBe($contacts)
            ->and($submission->fresh()->review_notes)->toBe('Synthetic confidential review');
    });

    test('a tenant cannot open copied or tampered form ciphertext', function () {
        $first = OnboardingFormSubmission::factory()->create([
            'form_data' => ['health' => 'Synthetic health record'],
        ]);
        Tenant::factory()->create();
        $second = OnboardingFormSubmission::factory()->create();
        expect($first->tenant_id)->not->toBe($second->tenant_id);

        $blob = $first->getRawOriginal('form_data_enc');
        DB::table('onboarding_form_submissions')->where('id', $second->id)->update(['form_data_enc' => $blob]);
        expect(fn () => $second->fresh()->form_data)->toThrow(CorruptedEncryptedAttributeException::class);

        $envelope = json_decode($blob, true, flags: JSON_THROW_ON_ERROR);
        $envelope['nonce'] = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES));
        DB::table('onboarding_form_submissions')->where('id', $first->id)->update([
            'form_data_enc' => json_encode($envelope, JSON_THROW_ON_ERROR),
        ]);
        expect(fn () => $first->fresh()->form_data)->toThrow(CorruptedEncryptedAttributeException::class);
    });

    test('a copied field cannot become a review note in another record of the same tenant', function () {
        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,
            'tax_id' => '12345678901',
        ]);
        $first = OnboardingFormSubmission::factory()->create(['employee_id' => $employee->id, 'review_notes' => 'Private recommendation']);
        $second = OnboardingFormSubmission::factory()->create(['employee_id' => $employee->id]);
        expect($first->tenant_id)->toBe($second->tenant_id);
        expect($first->fresh()->review_notes)->toBe('Private recommendation');

        foreach ([$employee->getRawOriginal('tax_id_enc'), $first->getRawOriginal('review_notes_enc')] as $blob) {
            DB::table('onboarding_form_submissions')->where('id', $second->id)->update(['review_notes_enc' => $blob]);
            expect(fn () => $second->fresh()->review_notes)->toThrow(CorruptedEncryptedAttributeException::class);
        }
    });

    test('PostgreSQL UUID canonicalization preserves an encrypted record context', function () {
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        $template = OnboardingFormTemplate::factory()->create(['tenant_id' => $this->tenant->id]);
        $id = (string) Str::uuid7();
        $submission = (new OnboardingFormSubmission)->forceFill([
            'id' => strtoupper($id),
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'form_template_id' => $template->id,
            'review_notes' => 'Synthetic review',
        ]);
        $submission->save();

        $stored = OnboardingFormSubmission::query()->findOrFail($id);
        expect($stored->id)->toBe($id)
            ->and($stored->review_notes)->toBe('Synthetic review');
    });

    test('the stored mail job and its application-level envelope contain no tenant plaintext', function () {
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        $mail = (new OnboardingNameChangedMail($employee, 'Synthetic Former Given Name', 'Synthetic Former Surname', null, null))
            ->to('synthetic-hr@example.test')->beforeCommit();
        $queue = 'synthetic-onboarding-encryption';
        Queue::connection('database')->push(new SendQueuedMailable($mail), queue: $queue);

        $raw = DB::table('jobs')->where('queue', $queue)->value('payload');
        expect($raw)->toBeString()
            ->not->toContain('Synthetic Former Surname')
            ->not->toContain('synthetic-hr@example.test');

        $payload = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $serialized = Crypt::decrypt($payload['data']['command']);
        expect($serialized)->toBeString()->not->toContain('Synthetic Former Surname');
        expect($mail->content()->with['oldLastName'])->toBe('Synthetic Former Surname');
    });

    test('form_data can be null', function () {
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        $template = OnboardingFormTemplate::factory()->create(['tenant_id' => $this->tenant->id]);

        $submission = OnboardingFormSubmission::factory()->create([
            'employee_id' => $employee->id,
            'form_template_id' => $template->id,
            'form_data' => null,
        ]);

        expect($submission->form_data)->toBeNull();
    });

    test('form_data handles complex nested structures', function () {
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        $template = OnboardingFormTemplate::factory()->create(['tenant_id' => $this->tenant->id]);

        $complexData = [
            'personal' => [
                'emergency_contacts' => [
                    ['name' => 'Jane Doe', 'phone' => '+49 123 456789', 'relation' => 'spouse'],
                    ['name' => 'John Smith', 'phone' => '+49 987 654321', 'relation' => 'parent'],
                ],
            ],
            'banking' => [
                'iban' => 'DE89 3704 0044 0532 0130 00',
                'bic' => 'COBADEFFXXX',
                'bank_name' => 'Commerzbank',
            ],
            'health' => [
                'insurance_type' => 'public',
                'insurance_provider' => 'TK',
                'insurance_number' => '1234567890',
            ],
        ];

        $submission = OnboardingFormSubmission::factory()->create([
            'employee_id' => $employee->id,
            'form_template_id' => $template->id,
            'form_data' => $complexData,
        ]);

        // Verify decryption preserves structure
        expect($submission->form_data)
            ->toBe($complexData)
            ->and($submission->form_data['personal']['emergency_contacts'])->toHaveCount(2)
            ->and($submission->form_data['banking']['iban'])->toBe('DE89 3704 0044 0532 0130 00');
    });

    test('updating form_data re-encrypts with new data', function () {
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        $template = OnboardingFormTemplate::factory()->create(['tenant_id' => $this->tenant->id]);

        $submission = OnboardingFormSubmission::factory()->create([
            'employee_id' => $employee->id,
            'form_template_id' => $template->id,
            'form_data' => ['initial' => 'data'],
        ]);

        $rawBefore = DB::table('onboarding_form_submissions')->where('id', $submission->id)->first();

        // Update with new data
        $submission->update([
            'form_data' => ['updated' => 'data', 'new_field' => 'value'],
        ]);

        $rawAfter = DB::table('onboarding_form_submissions')->where('id', $submission->id)->first();

        // Verify encrypted data changed
        expect($rawAfter->form_data_enc)->not->toBe($rawBefore->form_data_enc);

        // Verify decryption works
        expect($submission->fresh()->form_data)
            ->toBe(['updated' => 'data', 'new_field' => 'value'])
            ->and($submission->fresh()->form_data)->not->toHaveKey('initial');
    });
});
