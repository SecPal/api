<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Models;

use App\Services\GlobalIdentity\IdentityDisplay;
use DateTimeInterface;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laragear\TwoFactor\Contracts\TwoFactorAuthenticatable;
use Laragear\TwoFactor\TwoFactorAuthentication;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\NewAccessToken;
use LogicException;
use SensitiveParameter;

/**
 * User model with UUID primary key.
 *
 * Uses UUID for primary key (defined in initial migration).
 * All foreign key references use UUID type for consistency.
 *
 * @property string $id UUID primary key
 * @property string $name
 * @property int $email_version
 * @property string $password
 * @property ?\Illuminate\Support\Carbon $email_verified_at
 * @property string|null $remember_token
 * @property string|null $preferred_locale
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property-read \Laragear\TwoFactor\Models\TwoFactorAuthentication $twoFactorAuth
 */
class User extends Authenticatable implements MustVerifyEmailContract, TwoFactorAuthenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, MustVerifyEmail, Notifiable, TwoFactorAuthentication;

    public const API_ACCESS_ABILITY = 'api-access';

    /** Response-only data. Never an Eloquent attribute or relation. */
    private ?string $preparedDisplayEmail = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'password',
        'preferred_locale',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'email_enc',
        'email_idx',
        'email_normalization_version',
        'email_idx_key_version',
        'email_version',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_version' => 'integer',
            'password' => 'hashed',
        ];
    }

    public function emailForDisplay(): string
    {
        return app(IdentityDisplay::class)->address($this->id, $this->email_version);
    }

    public function prepareDisplayEmail(#[SensitiveParameter] string $email): void
    {
        $this->preparedDisplayEmail = $email;
    }

    public function preparedDisplayEmail(): string
    {
        return $this->preparedDisplayEmail ?? throw new LogicException('User email display data was not prepared.');
    }

    public function getEmailForVerification(): string
    {
        return $this->emailForDisplay();
    }

    public function sendEmailVerificationNotification(): void
    {
        app(\App\Services\GlobalIdentity\IdentityLifecycle::class)->request(
            $this,
            \App\Services\GlobalIdentity\GlobalIdentityOperationType::EmailVerification,
        );
    }

    /** @return MorphOne<GlobalIdentityTwoFactorAuthentication, $this> */
    public function twoFactorAuth(): MorphOne
    {
        return $this->morphOne(GlobalIdentityTwoFactorAuthentication::class, 'authenticatable')
            ->withDefault(static function (GlobalIdentityTwoFactorAuthentication $model): void {
                /** @var array<string, mixed> $configuration */
                $configuration = config()->array('two-factor.totp');
                $model->fill($configuration);
            });
    }

    public function getTwoFactorUserIdentifier(): string
    {
        return $this->id;
    }

    /**
     * @return HasMany<PasskeyCredential, $this>
     */
    public function passkeyCredentials(): HasMany
    {
        return $this->hasMany(PasskeyCredential::class);
    }

    /**
     * Issue a personal access token with the default SecPal API ability set.
     */
    public function issueApiToken(string $name): NewAccessToken
    {
        return $this->createToken($name, [self::API_ACCESS_ABILITY]);
    }

    /**
     * Determine whether the user has a prepared but not yet confirmed MFA enrollment.
     */
    public function hasPendingTwoFactorEnrollment(): bool
    {
        return $this->twoFactorAuth->exists && $this->twoFactorAuth->isDisabled();
    }

    /**
     * Return the number of unused recovery codes currently available.
     */
    public function getRemainingTwoFactorRecoveryCodesCount(): int
    {
        return (int) $this->getRecoveryCodes()
            ->where('used_at', null)
            ->count();
    }

    /**
     * Return when the current recovery-code batch was generated.
     */
    public function getTwoFactorRecoveryCodesGeneratedAt(): ?DateTimeInterface
    {
        return $this->twoFactorAuth->recovery_codes_generated_at;
    }
}
