<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Models\Organization;

use App\Casts\EncryptedWithDek;
use App\Models\Activity;
use App\Models\Concerns\EnforcesTenantRouteBinding;
use App\Models\Concerns\HasSitePresentation;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\TenantEncryptedModel;
use App\Support\SiteCoverage;
use Carbon\CarbonImmutable;
use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use RuntimeException;
use SensitiveParameter;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property string $id
 * @property int $tenant_id
 * @property string $customer_id
 * @property string $establishment_id
 * @property string $site_number
 * @property string $name
 * @property string $type
 * @property array<string, mixed> $address
 * @property bool $is_active
 * @property CarbonImmutable|null $valid_from
 * @property CarbonImmutable|null $valid_until
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property-read array<array-key, mixed>|null $contact
 * @property-read array<array-key, mixed>|null $metadata
 * @property-read string|null $access_instructions
 * @property-read string|null $notes
 * @property-read string $full_address
 * @property-read bool $is_expired
 */
#[UseFactory(SiteFactory::class)]
final class Site extends TenantEncryptedModel
{
    /** @use HasFactory<SiteFactory> */
    use EnforcesTenantRouteBinding, HasFactory, HasSitePresentation, HasUuids, LogsActivity, SoftDeletes {
        EnforcesTenantRouteBinding::resolveRouteBindingQuery insteadof HasUuids;
    }

    protected $table = 'sites';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id', 'customer_id', 'establishment_id', 'site_number', 'name', 'type',
        'address', 'is_active', 'valid_from', 'valid_until',
        'contact_plain', 'metadata_plain', 'access_instructions_plain', 'notes_plain',
    ];

    /** @var list<string> */
    protected $hidden = ['contact_enc', 'metadata_enc', 'access_instructions_enc', 'notes_enc'];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<CostCenter, $this> */
    public function costCenters(): HasMany
    {
        return $this->hasMany(CostCenter::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer', 'address' => 'array', 'is_active' => 'boolean',
            'valid_from' => 'immutable_date', 'valid_until' => 'immutable_date',
            'contact_enc' => EncryptedWithDek::class.':contact_enc',
            'metadata_enc' => EncryptedWithDek::class.':metadata_enc',
            'access_instructions_enc' => EncryptedWithDek::class.':access_instructions_enc',
            'notes_enc' => EncryptedWithDek::class.':notes_enc',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['site_number', 'name', 'type', 'address', 'is_active', 'valid_from', 'valid_until', 'customer_id', 'establishment_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('site_management');
    }

    public function beforeActivityLogged(Activity $activity, string $event): void
    {
        $properties = $activity->properties ?? [];
        $properties['subject_name'] = $this->name;
        $properties['subject_identifier'] = $this->site_number;
        $properties['subject_label'] = 'site';
        $activity->properties = $properties;
    }

    /** @return Attribute<bool, never> */
    protected function isExpired(): Attribute
    {
        return Attribute::get(fn (): bool => SiteCoverage::expired($this->valid_until, now()->startOfDay()));
    }

    /** @param array<array-key, mixed>|null $value */
    public function setContactPlainAttribute(#[SensitiveParameter] ?array $value): void
    {
        $this->setAttribute('contact_enc', $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR));
    }

    /** @param array<array-key, mixed>|null $value */
    public function setMetadataPlainAttribute(#[SensitiveParameter] ?array $value): void
    {
        $this->setAttribute('metadata_enc', $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR));
    }

    public function setAccessInstructionsPlainAttribute(#[SensitiveParameter] ?string $value): void
    {
        $this->setAttribute('access_instructions_enc', $value);
    }

    public function setNotesPlainAttribute(#[SensitiveParameter] ?string $value): void
    {
        $this->setAttribute('notes_enc', $value);
    }

    /** @return array<array-key, mixed>|null */
    public function getContactAttribute(): ?array
    {
        return $this->decryptedJson('contact_enc');
    }

    /** @return array<array-key, mixed>|null */
    public function getMetadataAttribute(): ?array
    {
        return $this->decryptedJson('metadata_enc');
    }

    public function getAccessInstructionsAttribute(): ?string
    {
        return $this->decryptedText('access_instructions_enc');
    }

    public function getNotesAttribute(): ?string
    {
        return $this->decryptedText('notes_enc');
    }

    /** @return array<array-key, mixed>|null */
    private function decryptedJson(string $attribute): ?array
    {
        $value = $this->decryptedText($attribute);
        if ($value === null) {
            return null;
        }

        $data = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Invalid encrypted site data.');
        }

        return $data;
    }

    private function decryptedText(string $attribute): ?string
    {
        $value = $this->getAttributeValue($attribute);
        if ($value !== null && ! is_string($value)) {
            throw new RuntimeException('Invalid encrypted site data.');
        }

        return $value;
    }
}
