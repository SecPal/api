<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Exceptions\EmployeeDocumentFileNotFoundException;
use App\Exceptions\TenantKeyDecryptionException;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\OrganizationalUnit;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Services\EmployeeDocumentStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * @property Tenant $tenant
 * @property Employee $employee
 * @property EmployeeDocumentStorageService $service
 */
beforeEach(function (): void {
    Storage::fake('local');

    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();

    $orgUnit = OrganizationalUnit::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);

    $this->employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);

    $this->service = app(EmployeeDocumentStorageService::class);
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

test('service stores employee document with encryption', function (): void {
    $file = UploadedFile::fake()->createWithContent('employee-document.pdf', 'confidential content');

    $storedFile = $this->service->store($file, $this->employee, static fn (array $metadata): array => $metadata);

    expect($storedFile['file_name'])->toBe('employee-document.pdf');
    expect($storedFile['mime_type'])->toBe('application/pdf');
    expect($storedFile['file_size'])->toBeGreaterThan(0);

    Storage::disk('local')->assertExists($storedFile['file_path']);

    $storedBlob = Storage::disk('local')->get($storedFile['file_path']);
    expect($storedBlob)->not->toContain('confidential content');
});

test('service does not persist blob when mime type cannot be determined', function (): void {
    $file = Mockery::mock(UploadedFile::class);
    $file->shouldNotReceive('getRealPath');
    $file->shouldReceive('getMimeType')->once()->andReturn(null);
    $file->shouldNotReceive('getSize');

    expect(fn () => $this->service->store($file, $this->employee, static fn (array $metadata): array => $metadata))
        ->toThrow(RuntimeException::class, 'Failed to determine employee document MIME type');

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('service throws dedicated not found exception for missing stored blob', function (): void {
    $document = EmployeeDocument::factory()->create([
        'employee_id' => $this->employee->id,
        'file_path' => 'employees/missing/documents/missing.enc',
    ]);

    expect(fn () => $this->service->retrieve($document))
        ->toThrow(EmployeeDocumentFileNotFoundException::class, 'Employee document not found in storage');
});

test('service does not return a document reference for a failed write', function (): void {
    $storage = Mockery::mock(Illuminate\Filesystem\FilesystemAdapter::class);
    $storage->shouldReceive('put')->once()->with(Mockery::type('string'), Mockery::type('string'))->andReturn(false);
    $storage->shouldReceive('delete')->once()->with(Mockery::type('string'))->andReturn(true);
    Storage::shouldReceive('disk')->with('local')->andReturn($storage);
    $file = UploadedFile::fake()->createWithContent('employee-document.pdf', 'synthetic document');

    expect(fn () => $this->service->store($file, $this->employee, static fn (array $metadata): array => $metadata))
        ->toThrow(RuntimeException::class, 'Failed to persist encrypted employee document');
});

test('a stored blob authenticates its owner, tenant and path', function (): void {
    $stored = $this->service->store(
        UploadedFile::fake()->createWithContent('employee-document.pdf', 'synthetic document'),
        $this->employee,
        static fn (array $metadata): array => $metadata,
    );
    $document = EmployeeDocument::factory()->create([
        'employee_id' => $this->employee->id,
        'file_path' => $stored['file_path'],
    ]);
    expect($this->service->retrieve($document))->toBe('synthetic document');

    $otherTenant = Tenant::factory()->create();
    $otherEmployee = Employee::factory()->create(['tenant_id' => $otherTenant->id]);
    $document->setRelation('employee', $otherEmployee);
    expect(fn () => $this->service->retrieve($document))->toThrow(TenantKeyDecryptionException::class);

    $document->setRelation('employee', $this->employee);
    $newPath = $stored['file_path'].'.copy';
    Storage::disk('local')->copy($stored['file_path'], $newPath);
    $document->file_path = $newPath;
    expect(fn () => $this->service->retrieve($document))->toThrow(TenantKeyDecryptionException::class);
});
