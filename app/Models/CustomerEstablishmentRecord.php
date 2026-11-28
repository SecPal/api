<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 * @property int $tenant_id
 * @property string $customer_id
 * @property string $establishment_id
 * @property string|null $contact_name
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $comments
 * @property string|null $contact_name_enc
 * @property string|null $phone_enc
 * @property string|null $email_enc
 * @property string|null $comments_enc
 * @property-write string|null $contact_name_plain
 * @property-write string|null $phone_plain
 * @property-write string|null $email_plain
 * @property-write string|null $comments_plain
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read Customer $customer
 */
abstract class CustomerEstablishmentRecord extends TenantEncryptedModel
{
    use SoftDeletes;

    protected $table = 'customer_establishments';

    protected const LINK_ATTRIBUTES = [
        'tenant_id', 'customer_id', 'establishment_id',
        'contact_name_plain', 'phone_plain', 'email_plain', 'comments_plain',
    ];

    protected const PRIVATE_COLUMNS = ['contact_name_enc', 'phone_enc', 'email_enc', 'comments_enc'];

    /** @var list<string> */
    protected $fillable = self::LINK_ATTRIBUTES;

    /** @var list<string> */
    protected $hidden = self::PRIVATE_COLUMNS;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'contact_name_enc' => \App\Casts\EncryptedWithDek::class,
            'phone_enc' => \App\Casts\EncryptedWithDek::class,
            'email_enc' => \App\Casts\EncryptedWithDek::class,
            'comments_enc' => \App\Casts\EncryptedWithDek::class,
        ];
    }

    public function getContactNameAttribute(): ?string
    {
        return $this->decryptedString('contact_name_enc');
    }

    public function setContactNameAttribute(?string $value): void
    {
        $this->setAttribute('contact_name_plain', $value);
    }

    public function setContactNamePlainAttribute(?string $value): void
    {
        $this->setAttribute('contact_name_enc', $value);
    }

    public function getPhoneAttribute(): ?string
    {
        return $this->decryptedString('phone_enc');
    }

    public function setPhoneAttribute(?string $value): void
    {
        $this->setAttribute('phone_plain', $value);
    }

    public function setPhonePlainAttribute(?string $value): void
    {
        $this->setAttribute('phone_enc', $value);
    }

    public function getEmailAttribute(): ?string
    {
        return $this->decryptedString('email_enc');
    }

    public function setEmailAttribute(?string $value): void
    {
        $this->setAttribute('email_plain', $value);
    }

    public function setEmailPlainAttribute(?string $value): void
    {
        $this->setAttribute('email_enc', $value);
    }

    public function getCommentsAttribute(): ?string
    {
        return $this->decryptedString('comments_enc');
    }

    public function setCommentsAttribute(?string $value): void
    {
        $this->setAttribute('comments_plain', $value);
    }

    public function setCommentsPlainAttribute(?string $value): void
    {
        $this->setAttribute('comments_enc', $value);
    }

    private function decryptedString(string $attribute): ?string
    {
        $value = $this->getAttributeValue($attribute);

        if ($value !== null && ! is_string($value)) {
            throw new \RuntimeException("Decrypted {$attribute} must be a string or null.");
        }

        return $value;
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
