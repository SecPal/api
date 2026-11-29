<!--
SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
SPDX-License-Identifier: CC0-1.0
-->

# Encryption Patterns in SecPal

This document defines the encryption patterns used in SecPal for protecting sensitive data at rest.

## Table of Contents

- [Overview](#overview)
- [Encryption Architecture](#encryption-architecture)
- [Global Identity Key Wrapping](#global-identity-key-wrapping)
- [Global User Email](#global-user-email)
- [Identity Operation Delivery](#identity-operation-delivery)
- [Pattern 1: Field-Level Encryption with Blind Indexes](#pattern-1-field-level-encryption-with-blind-indexes)
- [Pattern 2: JSON Encryption](#pattern-2-json-encryption)
- [When NOT to Encrypt](#when-not-to-encrypt)
- [Decision Tree](#decision-tree)
- [Implementation Guide](#implementation-guide)
- [Security Considerations](#security-considerations)
- [Key Rotation](#key-rotation)
- [Testing Encrypted Fields](#testing-encrypted-fields)

---

## Overview

SecPal uses **tenant-specific encryption** to protect sensitive employee and customer data.
Each functional tenant has one separately identified key record in `tenant_keys`.
The key record references `tenants.id`.

**Key Principles:**

- ✅ **Encrypt at application layer** (before writing to database)
- ✅ **Tenant isolation** (each tenant has unique DEK)
- ✅ **Key rotation support** (DEK can be rotated without data migration)
- ✅ **Searchability** (via blind indexes using HMAC-SHA256)
- ✅ **Zero trust** (assume database compromise, encryption protects data)

**What we encrypt:**

- Personal identifiable information (PII): names, addresses, dates of birth
- Financial data: salaries, hourly rates, bank details
- Sensitive IDs: tax IDs, social security numbers
- Dynamic form data: emergency contacts, health information

---

## Encryption Architecture

### Key Management

```text
Tenant (functional identifier)
└── TenantKey (independent UUID)
    ├── DEK (Data Encryption Key) - used for field encryption
    └── IDX (Index Key) - used for HMAC blind indexes
```

The filesystem KEK wraps both working keys with libsodium XChaCha20-Poly1305.
The authenticated context binds the wrap format, key purpose and functional
tenant ID. Key resolution uses `TenantKey::forTenant($tenantId)`.

**Encryption Flow:**

```text
Plaintext → Encrypt with DEK → Store as JSON {ciphertext, nonce}
```

**Decryption Flow:**

```text
JSON {ciphertext, nonce} → Decrypt with DEK → Plaintext
```

**Search Flow (Blind Indexes):**

```text
Search term → HMAC-SHA256(IDX, lowercase(term)) → Compare with *_idx column
```

### Storage Format

**Field-Level Encryption:**

```json
{
  "ciphertext": "base64_encoded_ciphertext",
  "nonce": "base64_encoded_nonce"
}
```

**JSON Encryption:**

- Laravel's `encrypted:array` cast handles encryption transparently
- Uses Laravel's application encryption key (`APP_KEY`)
- Suitable for dynamic structures without search requirements

---

## Global Identity Key Wrapping

[ADR-015](https://github.com/SecPal/.github/blob/main/docs/adr/20260720-global-identity-key-security-adr015.md)
defines the global identity hierarchy. The API foundation uses
`GlobalIdentityKeyWrapper` to wrap 32-byte working keys with native libsodium
XChaCha20-Poly1305-IETF. The caller supplies the working key's expected purpose,
stable ID and version on both wrap and unwrap. Wrap also takes an explicit root
reference, and unwrap opens only the root ID and version in the envelope. The
envelope carries the format version, algorithm, root reference, a fresh 24-byte
nonce and the combined ciphertext and tag. The wrapper passes binary values.
Production uses PHP's OS-backed secure random engine. Tests can supply a
deterministic engine to exercise wrapping and retries.
Custody providers with non-exportable roots can implement the wrapping
contract directly.

V1 authenticates the wrapping format version, algorithm, working key purpose,
working key ID, working key version, root ID and root version in that order. Each
UTF-8 field is prefixed by its byte length as an unsigned 32-bit big-endian
integer. Numeric versions use canonical unsigned decimal text. The fixed
synthetic vector in `GlobalIdentityKeyTest.php` pins the encoding and ciphertext.

### File custody

- Pass the provider a canonical, absolute, symlink-free path to a dedicated
  directory outside the repository, web root, deployment and database. Keep its
  parent path under trusted OS administration. The directory belongs to the
  operating account and has mode `0700` or read-only access via mode `0500`.
- Each file is named `<root-id>.<version>.key`. IDs use 1–64 lower-case ASCII
  letters, digits, underscores or hyphens and start with a letter or digit.
  Versions are positive integers. The file contains exactly 32 binary bytes,
  belongs to the operating account and has mode `0600` or `0400`.
  The provider opens the path in nonblocking mode and checks that the
  directory entry and opened descriptor identify the same regular file
  before reading bytes.
- An authorized provisioning process calls `provision` with the exact root
  reference. It generates the key with the OS CSPRNG, flushes a protected
  temporary file, publishes it with a same-directory hard link and syncs the
  directory. The custody filesystem must support POSIX permissions, atomic
  hard-link creation and directory synchronization.
  A competing publisher receives a failure for the same reference. Provision
  through a writeable custody mount and give application processes a read-only
  mount where practical. Keep published versions immutable and retain the
  versions required by active data and backups.
- An interrupted provision may leave an owner-only `.root-*` file. After
  confirming that no provisioner is using it, the custody operator can remove
  the temporary entry. If cleanup or synchronization fails after publication,
  the name may already exist. Check the exact version and establish durable
  custody before activating it.

Provider errors identify the failed operation without including paths, key
material or underlying exception text. An unavailable exact root or an
unauthenticated envelope aborts the operation. Provisioning is explicit and
independent of application boot. Set `GLOBAL_IDENTITY_ROOT_DIRECTORY` to the
authorized custody directory when using the Laravel working-key registry.

### Working-key registry

`GlobalIdentityWorkingKeyRegistry::initialize` takes an already provisioned
root reference. It commits all required purposes in one PostgreSQL transaction.
The registry stores the purpose, stable key ID and version, lifecycle and
timestamps, exact root reference, wrapping metadata, and the binary nonce and
wrapped key. A retry authenticates the existing active entries against the
supplied root.

Use `withActiveKey` for bounded cryptography and associated database writes in
the callback. The registry holds a shared transaction-scoped lock through
commit. Keep network calls and other external I/O out of the callback. Store the
supplied working-key reference with the result. For an existing encrypted
record, use `withKey` with the expected purpose and stored key reference. It
resolves only the exact version and its recorded root. Both methods provide key
bytes only for the callback and clear the registry's local copy afterward.
Mark the callback's key parameter with `#[SensitiveParameter]`.

`stage` verifies and stores one candidate for the next working-key version.
Retries authenticate and return the same candidate. `activate` verifies it before atomically moving the current key to
`decrypt-only` and the candidate to `write-active`. Candidate and retired
versions are unavailable to consumers. These registry primitives have no
command or HTTP entry point. Operational rotation and retirement are tracked
in [#3116](https://github.com/SecPal/api/issues/3116), and custody and restore
qualification are tracked in
[SecPal/deployment#527](https://github.com/SecPal/deployment/issues/527).

## Global User Email

`GlobalEmailSchema::apply` installs the encrypted email fields and PostgreSQL
constraints through the ordinary clean migration. Seeders and test fixtures use
`GlobalIdentityAccounts` to create and find User identities. Existing-installation
conversion has a separate operational scope.

`GlobalEmailRepository` preserves the validated original address in the
authenticated envelope. Exact lookup returns the User ID from the binary
HMAC and its normalization and key versions. Display and delivery use a
callback for an explicitly authorized User ID and expected email version.
Delivery converts the domain to ASCII A-labels and preserves local-part case.
The delivery protocol uses `checkEmailVersionForDispatch` in its final
transaction before committing permission to send. That check locks the
version row until commitment. Transport runs after the transaction commits.

The write policy supplies an explicit set of accepted lookup key versions for
normalization V1 and identifies the write version. Writes hold the registry
lease and take PostgreSQL transaction-scoped locks for all accepted candidates
in stable order. An independently wrapped HMAC key separates pending
reservations from the user lookup index. During mixed lookup-key versions, the
rotation table keeps alternate binary indexes for the same User. The caller
owns operation state and expiry. Hold the applicable operation lock when
consuming or releasing a reservation. The rotation and recovery workflow
belongs to [#3116](https://github.com/SecPal/api/issues/3116).

## Identity Operation Delivery

The shared protocol stores the SHA-256 verifier of an independently generated
256-bit token. A temporary authenticated envelope retains the exact token for
the worker. The token and any stored recipient use separate working-key
purposes. Both authenticate the immutable operation context using the shared
V1 envelope and length-delimited encoder. Each optional operation identifier
has a distinct absent marker.

The caller creates the operation within its business transaction and
dispatches `DeliverGlobalIdentityOperation` with the operation UUID. The job
runs after commitment. Integrations consume a token inside the transaction that
applies its business effect. The protocol checks the verifier, the current
subject and the operation lifetime before recording consumption.

Delivery claims an attempt under a row lock. Recipient resolution and
rendering occur after the claim commits. The worker rechecks the attempt, lease,
fence and subject in the short dispatch transaction. After that transaction
commits, the transport receives the message and the full V1 idempotency key
when supported. Provider-reference lookup takes precedence over supported key
lookup. Repetition of an ambiguous attempt requires an authoritative absent
result and explicit provider support within the first dispatch's idempotency
window. Reconciliation uses the provider account bound to the attempt. Key
lookup and repetition require a key authorized at the original dispatch.
A late result cannot revive an invalidated operation.

The isolated restore entry point quarantines the restored operations first.
The recovery owner supplies the backup epoch and sequence and observes the
latest journal sequence independently. The journal authenticator verifies a
checkpoint bound to the exact contiguous entries. Verified terminal entries
tombstone matching operations. An absent terminal entry alone leaves the
restored operation quarantined, since later dispatch may be unobserved.

The deployment custody and restore rehearsal belong to
[SecPal/deployment#527](https://github.com/SecPal/deployment/issues/527).

## Global Identity bootstrap and development fixture

The migration role runs the ordinary schema migration. A separately authorized
provisioner creates the exact versioned Global Identity root outside the checkout,
database and writable container layer. The application configuration
`GLOBAL_IDENTITY_ROOT_DIRECTORY` names the absolute in-container directory. Use an
immutable regular `<root-id>.<version>.key` containing 32 random bytes. The
directory and file must report the reader's effective UID with modes `0500` or
`0700` and `0400` or `0600`, respectively. Keep the root independent of the
Tenant KEK, `APP_KEY`, and PostgreSQL credentials.

After the migration, run the explicit registry bootstrap from the authorized
one-shot API context with the exact root mounted read-only. The bootstrap
context can read identity state and create the wrapped working-key records.

```bash
php artisan identity:bootstrap development 1 --force --no-interaction
```

For a private `local`, `testing` or `demo` environment, the API command below
prepares the synthetic `test@example.com` login and its development permissions.
Pass the synthetic password through a private standard-input stream. The command
expects a single line with 8 to 72 bytes.

```bash
php artisan identity:seed-preview --no-interaction < /run/secpal/preview/test-account-password
```

For the API container identity `10001:10001`, map the isolated host owner into
that identity in the rootless user namespace. Mount the root directory at
`/run/secpal/identity` read-only with the qualified SELinux label. Shared API/worker
bind mounts on the isolated host use the maintained `:ro,z` convention where
required by the runtime definitions. The bootstrap context, PHP-FPM, and workers
that process identity operations receive the mount. The scheduler also needs
it when running employee-retention deletion that anonymizes a linked User.
Nginx, PostgreSQL and
workers without identity operations have no root access. Keep the fixture input
private to the one-shot command. Normal application startup consumes existing
authority. Missing authority fails closed.

`GLOBAL_IDENTITY_MAILER` selects a dedicated non-logging transport for identity
mail. Use a confined SMTP sink for a development preview. Tests may use the
in-memory array transport in a test environment.

### Global Identity rotation and incident recovery

Run `php artisan identity:rotation OPERATION_UUID ACTION --batch=100` in the
authorized maintenance context. Its `GlobalIdentityRotationAuthority`
supplies the exact approved source and target references for each action. It
validates current backup, recovery, approval and monitoring evidence before
the API takes database locks. Missing authority stops the command. Production
custody and the authoritative RecoverySet remain with the deployment owner.

Start creates the durable checkpoint. Advance processes up to the specified
batch limit and status reports the current phase and count. Pause and resume
keep the current checkpoint while authorized incident work proceeds. Complete
requires the verification phase and fresh authority approval. Index completion
continues with bounded cleanup of the previous projection. Retire requires
fresh retention approval and zero live references, and keeps the wrapped
record in the registry. The deployment recovery owner handles root retention.

Root rewrap authenticates each exact old wrapper and wraps the same working key
under the approved target root with a fresh nonce. Resume a paused root rewrap
before starting another root rewrap. Keep both versioned root
files available throughout the transition and for every backup that references
them. Restore a missing exact authority through its recovery owner. Permanent
loss of the final required root makes the corresponding data unrecoverable.

During blind-index rotation the registry selects both lookup versions.
Backfill verifies each old index and stores its new projection before promotion.
New writes protect both versions and pending reservations retain their claimed
address. Extend old-only reservations through their authorized operation before
cleanup, or let the operation expire. Cleanup switches new writes to the active
version before deleting the remaining old representations in batches.
Reservation-key activation waits for the previous reservation references to drain.

Delivery compromise fences the affected version immediately, then revokes
and clears the affected proofs before activating a replacement key. An approved
reissue uses a fresh operation, verifier and envelope and records its incident
reference. An approved pending email-change replacement keeps its existing
address reservation through the revocation and transfers it in the replacement
transaction. A previously delivered proof can remain usable for confirmed key
loss without compromise. Recover the exact required key where authorized.
If exact recovery is unavailable, the approved loss operation clears the
affected undelivered proofs and can reissue eligible operations.
The invitation owner revalidates a replacement and supplies the authorized
recipient through the invitation operation subject.

Account-scoped incident batches take their account fences in stable order,
then lock the source operations before revalidating their replacement
checkpoints. Reservation changes take the shared registry lease before
locking a reservation.
The same account lifecycle invalidates live proofs and cancels pending
replacements, including their recipient envelopes and email reservations.
The invitation domain determines whether each tenant invitation remains current.

## Pattern 1: Field-Level Encryption with Blind Indexes

**Use when:**

- ✅ Known sensitive field (schema-defined column)
- ✅ Need to search/filter by this field
- ✅ Field contains PII or financial data
- ✅ Need audit trail of who accessed decrypted data

**Examples:**

- `Employee.first_name_enc` (with `first_name_idx` for search)
- `Employee.last_name_enc` (with `last_name_idx` for search)
- `Employee.date_of_birth_enc` (with `date_of_birth_idx` for age queries)
- `Employee.hourly_rate_enc` (no search needed, no blind index)
- `Employee.tax_id_enc` (no search needed, no blind index)

### Implementation Steps

#### Step 1: Migration

```php
Schema::table('employees', function (Blueprint $table) {
    // Encrypted field (stores JSON with ciphertext + nonce)
    $table->text('field_name_enc');

    // Blind index for search (HMAC-SHA256, base64 encoded)
    $table->string('field_name_idx', 64)->nullable();

    // Index for fast lookups
    $table->index('field_name_idx');
});
```

#### Step 2: Model Cast

```php
use App\Casts\EncryptedWithDek;

class Employee extends Model
{
    protected $fillable = [
        'field_name_enc',
        'field_name_idx',
    ];

    protected $hidden = [
        'field_name_enc', // Never expose encrypted data
        'field_name_idx', // Never expose blind index
    ];

    protected function casts(): array
    {
        return [
            'field_name_enc' => EncryptedWithDek::class,
        ];
    }

    // Accessor for decrypted value
    public function getFieldNameAttribute(): ?string
    {
        return $this->field_name_enc; // Cast handles decryption
    }
}
```

#### Step 3: Observer for Blind Index

```php
namespace App\Observers;

use App\Models\Employee;
use App\Models\TenantKey;

class EmployeeObserver
{
    public function creating(Employee $employee): void
    {
        $this->updateBlindIndexes($employee);
    }

    public function updating(Employee $employee): void
    {
        if ($employee->isDirty(['field_name_enc'])) {
            $this->updateBlindIndexes($employee);
        }
    }

    private function updateBlindIndexes(Employee $employee): void
    {
        $tenantKey = TenantKey::forTenant($employee->tenant_id);

        if ($employee->field_name_enc !== null) {
            // Decrypt via accessor (Cast handles it)
            $plaintext = $employee->field_name;

            // Generate HMAC-SHA256 blind index (lowercase for case-insensitive search)
            $rawIdx = $tenantKey->generateBlindIndex(mb_strtolower($plaintext));

            // Store as base64
            $employee->field_name_idx = base64_encode($rawIdx);
        }
    }
}
```

#### Step 4: Searching by Encrypted Field

```php
// Search by first name
$searchTerm = 'John';
$tenantKey = TenantKey::forTenant($tenantId);
$blindIndex = base64_encode($tenantKey->generateBlindIndex(mb_strtolower($searchTerm)));

$employees = Employee::where('first_name_idx', $blindIndex)->get();
```

### Security Properties

✅ **Encrypted at rest** (database compromise does not reveal plaintext)
✅ **Searchable** (via blind indexes)
✅ **Case-insensitive search** (lowercased before HMAC)
✅ **Tenant-isolated** (each tenant has unique IDX key)
✅ **Key rotation support** (DEK can be rotated, indexes regenerated)
⚠️ **Equality search only** (no LIKE, no range queries)
⚠️ **Rainbow table risk** (mitigated by tenant-specific IDX key + HMAC)

---

## Pattern 2: JSON Encryption

**Use when:**

- ✅ Dynamic/flexible data structure (different forms, varying schemas)
- ✅ No search requirements (only full-document retrieval)
- ✅ Need quick implementation (MVP, prototyping)
- ✅ Data is only accessed by ID (never filtered/searched)

**Examples:**

- `OnboardingFormSubmission.form_data` (employee's onboarding answers)
- Future: `CustomFieldValues.data` (tenant-specific custom fields)

### Implementation Steps

#### Step 1: Migration

```php
Schema::table('onboarding_form_submissions', function (Blueprint $table) {
    // TEXT column for encrypted data (Laravel's encrypted:array cast)
    $table->text('form_data')->nullable();
});
```

#### Step 2: Model Cast

```php
class OnboardingFormSubmission extends Model
{
    protected $fillable = [
        'form_data',
    ];

    protected $hidden = [
        'form_data', // Never expose encrypted data in API responses
    ];

    protected function casts(): array
    {
        return [
            'form_data' => 'encrypted:array', // Laravel's encrypted cast
        ];
    }
}
```

**That's it!** Laravel handles encryption/decryption transparently.

### Usage

```php
// Store encrypted data
$submission = OnboardingFormSubmission::create([
    'form_data' => [
        'emergency_contact_name' => 'Jane Doe',
        'emergency_contact_phone' => '+49 123 456789',
        'bank_iban' => 'DE89 3704 0044 0532 0130 00',
    ],
]);

// Retrieve (automatically decrypted)
$data = $submission->form_data;
echo $data['emergency_contact_name']; // "Jane Doe"
```

### Security Properties

✅ **Encrypted at rest** (database compromise does not reveal plaintext)
✅ **Simple implementation** (no observers, no blind indexes)
✅ **Flexible schema** (JSON can have any structure)
❌ **Not searchable** (cannot filter by nested fields)
❌ **All-or-nothing** (entire JSON encrypted as one blob)
⚠️ **Uses APP_KEY** (shared across all tenants, not tenant-specific)

### When to Upgrade to Field-Level

Consider migrating from JSON encryption to field-level when:

- 🔍 You need to search within the data
- 📊 You need to aggregate/report on specific fields
- 🔒 You need tenant-specific encryption (not APP_KEY)

**Migration Path:**

```php
// Before (JSON encryption)
'form_data' => 'encrypted:array'

// After (Field-level encryption)
$table->text('emergency_contact_name_enc');
$table->string('emergency_contact_name_idx', 64)->nullable();
```

---

## When NOT to Encrypt

**Do NOT encrypt:**

❌ **Non-sensitive reference data**

- Qualification names (system-wide, public information)
- Onboarding form template names (metadata, not PII)
- Status enums (`active`, `terminated`)
- Timestamps (`created_at`, `updated_at`)

❌ **System-generated IDs**

- `employee_number` (public-facing, not sensitive)
- UUIDs (already random, not PII)

❌ **Foreign keys**

- `tenant_id`, `user_id`, `employee_id`
- Needed for joins and relationships

❌ **Publicly known information**

- Company names (tenants)
- Job titles/positions (not PII unless very specific)

**Why?**

- Encryption adds performance overhead
- Encrypted fields cannot use database indexes efficiently
- No security benefit for non-sensitive data

---

## Decision Tree

```text
Is the data sensitive? (PII, financial, health)
│
├─ NO → Don't encrypt
│
└─ YES → Is it a known field with stable schema?
    │
    ├─ YES → Do you need to search/filter by this field?
    │   │
    │   ├─ YES → Pattern 1: Field-Level with Blind Index
    │   │         (first_name_enc, last_name_enc)
    │   │
    │   └─ NO → Pattern 1: Field-Level without Blind Index
    │             (hourly_rate_enc, tax_id_enc)
    │
    └─ NO (dynamic/flexible data) → Pattern 2: JSON Encryption
                                    (form_data, custom_fields)
```

---

## Implementation Guide

### Checklist for New Encrypted Fields

- [ ] **Migration**: Add `field_name_enc` column (text)
- [ ] **Migration**: Add `field_name_idx` column if searchable (varchar 64)
- [ ] **Migration**: Add index on `field_name_idx` if searchable
- [ ] **Model**: Add `field_name_enc` to `$fillable`
- [ ] **Model**: Add `field_name_enc` to `$hidden` (never expose)
- [ ] **Model**: Add `field_name_idx` to `$hidden` if exists
- [ ] **Model**: Add cast `'field_name_enc' => EncryptedWithDek::class`
- [ ] **Model**: Add accessor `getFieldNameAttribute()` if needed
- [ ] **Observer**: Update blind index in `creating` and `updating` if searchable
- [ ] **Observer**: Register in `AppServiceProvider::boot()`
- [ ] **Factory**: Use plaintext values (Cast handles encryption)
- [ ] **Tests**: Test encryption/decryption
- [ ] **Tests**: Test blind index search if applicable
- [ ] **Tests**: Verify encrypted data in database (raw query)

### Example: Adding `middle_name` to Employee

```php
// 1. Migration
Schema::table('employees', function (Blueprint $table) {
    $table->text('middle_name_enc')->nullable()->after('last_name_enc');
    $table->string('middle_name_idx', 64)->nullable()->after('middle_name_enc');
    $table->index('middle_name_idx');
});

// 2. Model
class Employee extends Model
{
    protected $fillable = [
        'middle_name_enc',
        'middle_name_idx',
    ];

    protected $hidden = [
        'middle_name_enc',
        'middle_name_idx',
    ];

    protected function casts(): array
    {
        return [
            'middle_name_enc' => EncryptedWithDek::class,
        ];
    }

    public function getMiddleNameAttribute(): ?string
    {
        return $this->middle_name_enc;
    }
}

// 3. Observer (extend EmployeeObserver)
private function updateBlindIndexes(Employee $employee): void
{
    // ... existing code ...

    if ($employee->middle_name_enc !== null) {
        $plaintext = $employee->middle_name;
        $rawIdx = $tenantKey->generateBlindIndex(mb_strtolower($plaintext));
        $employee->middle_name_idx = base64_encode($rawIdx);
    }
}

// 4. Tests
test('middle_name is encrypted at rest', function () {
    $employee = Employee::factory()->create(['middle_name' => 'Alexander']);

    $raw = DB::table('employees')->where('id', $employee->id)->first();

    expect($raw->middle_name_enc)->toContain('ciphertext')
        ->and($raw->middle_name_idx)->not->toBeNull()
        ->and($employee->middle_name)->toBe('Alexander');
});
```

---

## Security Considerations

### Threat Model

**Protects against:**

- ✅ Database dump theft (encrypted data is useless without KEK/DEK)
- ✅ SQL injection (even if attacker reads data, it's encrypted)
- ✅ Rogue DBA access (DBAs cannot read plaintext)
- ✅ Backup compromise (backups contain encrypted data)

**Does NOT protect against:**

- ❌ Application-level compromise (attacker has access to decrypted data in memory)
- ❌ Key theft (if KEK/DEK are stolen, encryption is broken)
- ❌ Side-channel attacks (timing, cache, spectre/meltdown)

### Best Practices

✅ **Use strong keys**: DEK is 256-bit, generated via `sodium_crypto_secretbox_keygen()`
✅ **Unique nonce per encryption**: Prevents replay attacks
✅ **HMAC for blind indexes**: Prevents rainbow table attacks
✅ **Lowercase before HMAC**: Enables case-insensitive search
✅ **Tenant-specific keys**: Prevents cross-tenant data leakage
✅ **Key rotation**: DEK can be rotated via `php artisan keys:rotate-dek`
✅ **Hide encrypted fields**: Never expose `_enc` or `_idx` columns in API responses

⚠️ **Avoid logging decrypted data**: Log IDs/references, not plaintext
⚠️ **Limit decryption scope**: Only decrypt when needed (don't decrypt all employees at once)
⚠️ **Audit decryption**: Log who accessed sensitive data (future feature)

### Encryption Algorithm

**Symmetric encryption:**

- Algorithm: **XChaCha20-Poly1305** (via libsodium)
- Key size: 256 bits
- Nonce size: 192 bits (XChaCha20 extended nonce)
- Authentication: Poly1305 MAC (AEAD - Authenticated Encryption with Associated Data)

**Blind index:**

- Algorithm: **HMAC-SHA256**
- Key: Tenant-specific IDX key (256 bits)
- Output: 256 bits (32 bytes), base64 encoded to 44 characters

**Why XChaCha20-Poly1305?**

- ✅ Faster than AES on non-AES-NI hardware
- ✅ Constant-time (no timing side-channels)
- ✅ Extended nonce (192 bits) prevents nonce reuse
- ✅ AEAD (authenticated encryption, prevents tampering)
- ✅ Modern standard (used by Google, Cloudflare, WireGuard)

---

## Key Rotation

### When to Rotate Keys

- 🔄 **Annually** (compliance requirement)
- 🚨 **Suspected compromise** (key may have been exposed)
- 👤 **Employee departure** (admin with key access leaves)
- 📜 **Compliance audit** (show key rotation capability)

### Tenant data maintenance

```bash
php artisan idx:rebuild 123 --dry-run
php artisan keys:rotate-dek 123 --dry-run
php artisan keys:rotate-dek 123
```

Pass a functional Tenant ID. Each dry run uses the maintenance lease and
authenticates the relevant existing inputs without writing. The index rebuild
uses the same normalization as application lookups and updates the existing
Person indexes and Employee contact-email index in one database transaction.
Employee contact-email search accepts a complete, normalized address within
the authorized Tenant. The index reveals equality within that tenant and never
serves as a global User identity lookup. Employee-number search uses the
existing non-sensitive technical reference.

Run maintenance with tenant writes and other key operations paused. DEK
rotation is supported for tenants whose encrypted records are limited to Person.
Employee, document, onboarding, site, customer-establishment, push registration
and applicable employment-terms references block unsafe DEK replacement. The
guard includes soft-deleted data and applies in dry-run mode.

The command authenticates the current tenant DEK and each Person ciphertext. It
commits the new ciphertexts and wrapped DEK in a single database transaction. A
failure before commit rolls back both. After an interrupted run or a lost
acknowledgement, inspect the committed DEK version and authenticate the records
with a dry run before deciding whether another operation is necessary. Record
the initial version before maintenance. The IDX key and existing blind indexes
remain valid.

The existing externally approved Tenant KEK rewrap preserves every tenant DEK
and IDX key. It leaves encrypted rows and files byte-for-byte intact. A
restored database needs the exact KEK generation identified by its committed
registry, plus the corresponding encrypted file store. Authenticate the
restored inventory with `php artisan app:validate-setup` and open representative
records and files within the restore environment. Historical-generation
retention and approval for operational recovery follow the existing deployment
contract.

Onboarding answers, review notes and sensitive Employee arrays use the same
Tenant DEK as encrypted scalar fields. The new field envelopes authenticate
the Tenant, record identity, table and field. The two employee file stores authenticate
the Tenant, the employee document or submission purpose, the owner, and the
opaque storage path. Upload validation bounds in-memory processing, and the
application writes only ciphertext to the persistent file store. Keep the
runtime's PHP upload temporary directory isolated and disposable.

Publication and cleanup take the same PostgreSQL lock for the generated file
path. Cleanup checks the authoritative row after any earlier publication
transaction has settled. If PostgreSQL cannot confirm the outcome, retain the
ciphertext until the referenced path can be reconciled.

---

## Testing Encrypted Fields

### Unit Test Example

```php
use App\Models\Employee;
use App\Models\TenantKey;
use Illuminate\Support\Facades\DB;

test('first_name is encrypted at rest', function () {
    $tenant = \App\Models\Tenant::factory()->create();
    $employee = Employee::factory()->create([
        'tenant_id' => $tenant->id,
        'first_name' => 'John',
    ]);

    // Read raw encrypted data from database
    $raw = DB::table('employees')->where('id', $employee->id)->first();

    // Verify encrypted storage
    expect($raw->first_name_enc)
        ->toBeString()
        ->toContain('ciphertext')
        ->toContain('nonce');

    // Verify blind index exists
    expect($raw->first_name_idx)
        ->toBeString()
        ->toHaveLength(44); // base64 encoded 32 bytes

    // Verify accessor decrypts correctly
    expect($employee->first_name)->toBe('John');
});

test('blind index enables case-insensitive search', function () {
    $tenant = \App\Models\Tenant::factory()->create();
    Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'John']);
    Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Jane']);

    // Search by first name (case-insensitive)
    $searchTerm = 'john'; // lowercase
    $blindIndex = base64_encode($tenant->generateBlindIndex(mb_strtolower($searchTerm)));

    $results = Employee::where('first_name_idx', $blindIndex)->get();

    expect($results)->toHaveCount(1)
        ->and($results->first()->first_name)->toBe('John');
});
```

---

## Related Documentation

- [GUARD_ARCHITECTURE.md](../GUARD_ARCHITECTURE.md) - Authentication guards and API design
- [TenantKey Model](../../app/Models/TenantKey.php) - Key management implementation
- [EncryptedWithDek Cast](../../app/Casts/EncryptedWithDek.php) - Custom cast implementation
- [EmployeeObserver](../../app/Observers/EmployeeObserver.php) - Blind index generation

---

## Questions?

If you're unsure which pattern to use, follow this rule:

### "When in doubt, use Field-Level Encryption with Blind Index."

It's more flexible than JSON encryption and can always be optimized later by removing the blind index if search is not needed.
