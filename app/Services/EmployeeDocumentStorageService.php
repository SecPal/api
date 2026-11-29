<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services;

use App\Exceptions\EmployeeDocumentFileNotFoundException;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Services\PersonnelEvidence\PrivacyRecovery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores employee document binaries encrypted at rest.
 */
class EmployeeDocumentStorageService
{
    public function __construct(
        private readonly TenantPayloadCipher $cipher,
        private readonly TenantFilePublication $publication,
        private readonly PrivacyRecovery $personnel,
    ) {}

    /**
     * Persist the document reference and encrypted blob under the same path lock.
     *
     * @template T
     *
     * @param  callable(array{file_path: string, file_name: string, mime_type: string, file_size: int}): T  $persistReference
     * @return T
     */
    public function store(UploadedFile $file, Employee $employee, callable $persistReference): mixed
    {
        $mimeType = $file->getMimeType();
        if ($mimeType === null) {
            throw new \RuntimeException('Failed to determine employee document MIME type');
        }

        $fileSize = $file->getSize();
        if ($fileSize === false) {
            throw new \RuntimeException('Failed to determine employee document size');
        }

        $path = sprintf('employees/%s/documents/%s.enc', $employee->id, Str::uuid()->toString());
        $content = file_get_contents($file->getRealPath());
        if ($content === false) {
            throw new \RuntimeException('Failed to read uploaded employee document');
        }

        try {
            $blob = $this->cipher->seal($employee->tenant_id, 'employee-document:'.$employee->id, $path, $content);
        } finally {
            sodium_memzero($content);
        }

        $metadata = [
            'file_path' => $path,
            'file_name' => $file->getClientOriginalName(),
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
        ];

        $writeAttempted = false;
        try {
            return $this->publication->atPath($path, static function () use ($path, $blob, $metadata, $persistReference, &$writeAttempted): mixed {
                $record = $persistReference($metadata);
                $writeAttempted = true;
                if (Storage::disk('local')->put($path, $blob) === false) {
                    throw new \RuntimeException('Failed to persist encrypted employee document');
                }

                return $record;
            });
        } catch (\Throwable $exception) {
            if ($writeAttempted) {
                $this->deleteUnreferenced($path, $exception);
            }

            throw $exception;
        }
    }

    /**
     * Retrieve and decrypt an employee document.
     */
    public function retrieve(EmployeeDocument $document): string
    {
        $classified = $document->getAttribute('evidence_class') !== null;
        if ($classified) {
            $this->personnel->assertContentAvailable($document);
        }
        $storage = Storage::disk('local');

        if (! $storage->exists($document->file_path)) {
            throw new EmployeeDocumentFileNotFoundException('Employee document not found in storage');
        }

        $encryptedBlob = $storage->get($document->file_path);
        if (! is_string($encryptedBlob)) {
            throw new \RuntimeException('Failed to read encrypted employee document blob');
        }

        $employee = $classified
            ? Employee::withTrashed()->where('tenant_id', $document->tenant_id)->find($document->employee_id)
            : $document->employee;
        if ($employee === null) {
            throw new \RuntimeException('Employee document is missing its employee relation');
        }

        return $this->cipher->open(
            $employee->tenant_id,
            'employee-document:'.$employee->id,
            $document->file_path,
            $encryptedBlob,
        );
    }

    /**
     * Delete the stored employee document binary.
     */
    public function delete(EmployeeDocument $document): void
    {
        if ($document->getAttribute('evidence_class') !== null) {
            throw new \LogicException('Classified personnel evidence requires authorized storage custody for physical destruction.');
        }
        $storage = Storage::disk('local');

        if ($storage->exists($document->file_path) && $storage->delete($document->file_path) === false) {
            throw new \RuntimeException('Failed to delete encrypted employee document');
        }
    }

    /** A write error might follow a committed insert. Delete only with confirmed absence. */
    public function deleteUnreferenced(string $path, \Throwable $failure): void
    {
        $this->publication->reconcile($path, static function () use ($path, $failure): void {
            $references = EmployeeDocument::withTrashed()->useWritePdo()->where('file_path', $path);
            if (Schema::hasColumn('employee_documents', 'privacy_object_version')) {
                $references->orWhere('privacy_object_version', hash('sha256', $path));
            }
            if (! $references->exists()
                && Storage::disk('local')->delete($path) === false) {
                throw new \RuntimeException('Failed to remove unreferenced encrypted employee document', previous: $failure);
            }
        });
    }

    public static function safeFilename(string $fileName): string
    {
        $sanitized = preg_replace('/[\x00-\x1F\x7F]+/', '', $fileName) ?? '';
        $sanitized = trim(str_replace(['\\', '/', '"', ';'], '_', $sanitized));

        return $sanitized === '' ? 'document' : $sanitized;
    }
}
