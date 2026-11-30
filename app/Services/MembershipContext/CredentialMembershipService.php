<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use App\Enums\TenantMembershipState;
use App\Models\Activity;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\CredentialMembershipRepository;
use App\Services\TenantMembershipService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;
use Throwable;

/** Binding is applied only to framework-authenticated sessions and Sanctum credentials. */
final readonly class CredentialMembershipService
{
    public function __construct(
        private TenantMembershipService $memberships,
        private MembershipContextService $contexts,
        private CredentialMembershipRepository $credentials,
    ) {}

    /** @return array{User, PersonalAccessToken|Store} */
    public function requestCredential(Request $request, ?string $guard = null): array
    {
        $user = $request->user($guard);
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            return [$user, $token];
        }
        if ($request->hasSession() && $request->session() instanceof Store) {
            return [$user, $request->session()];
        }

        throw new AuthenticationException;
    }

    /** Revalidate the presented global credential inside the caller's account transaction. */
    public function assertRequestCredential(Request $request, User $expected, string $guard): void
    {
        [$user, $credential] = $this->requestCredential($request, $guard);
        if ($user->id !== $expected->id || DB::transactionLevel() === 0) {
            throw new AuthenticationException;
        }
        $this->binding($user, $credential);
    }

    /** @return array{token: string, membership_context: MembershipContext} */
    public function issueToken(User $user, string $name, ?Request $previousRequest = null): array
    {
        $previousCredential = $previousRequest === null ? null : $this->authenticatedPreviousToken($user, $previousRequest);

        return $this->memberships->forAccount($user->id, function () use ($user, $name, $previousCredential): array {
            $this->assertCurrentLogin($user);
            $context = $this->contexts->signIn(
                $user->id,
                $this->credentials->preference($user->id),
                $previousCredential === null ? null : fn (): ?string => $this->boundMembership($user, $previousCredential),
            );
            $token = $user->issueApiToken($name);
            $this->credentials->bindToken($token->accessToken, $context->selectedId);

            return ['token' => $token->plainTextToken, 'membership_context' => $context];
        });
    }

    public function bindSession(User $user, Store $session, bool $remember = false): MembershipContext
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('A browser login must own its transaction.');
        }
        $guard = $this->sessionGuard($session);
        $originalId = $session->getId();
        $attributes = $session->all();
        $loginStarted = false;
        try {
            return $this->memberships->forAccount($user->id, function () use ($user, $session, $guard, $remember, &$loginStarted): MembershipContext {
                $this->assertCurrentLogin($user);
                $context = $this->contexts->signIn(
                    $user->id,
                    $this->credentials->preference($user->id),
                    fn (): ?string => $this->boundMembership($user, $session),
                );
                $loginStarted = true;
                $guard->login($user, $remember);
                $session->save();
                $this->credentials->bindSession($session->getId(), $user->id, $context->selectedId);

                return $context;
            });
        } catch (Throwable $exception) {
            if ($loginStarted) {
                $session->setId($originalId);
                $session->flush();
                $session->replace($attributes);
                $session->setExists(false);
                Cookie::unqueue($guard->getRecallerName());
                $guard->forgetUser();
                Auth::forgetGuards();
                app()->forgetInstance('auth.driver');
            }

            throw $exception;
        }
    }

    /** @return array{token: string, membership_context: MembershipContext} */
    public function switchToken(User $user, PersonalAccessToken $presented, string $target): array
    {
        return $this->memberships->forAccount($user->id, function () use ($user, $presented, $target): array {
            $current = $this->credentials->token($user, $presented);
            $this->credentials->tokenBinding($current);
            $context = $this->contexts->select($user->id, $this->credentials->preference($user->id), $target);
            $this->credentials->tokenBinding($current->refresh());
            $replacement = $user->createToken($current->name, $current->abilities ?? throw new AuthenticationException, $current->expires_at);
            // Preserve the original absolute lifetime, including Sanctum's optional global TTL.
            $replacement->accessToken->forceFill(['created_at' => $current->created_at]);
            $this->credentials->bindToken($replacement->accessToken, $context->selectedId);
            $current->deleteOrFail();
            $this->auditSwitch($user, $target);

            return ['token' => $replacement->plainTextToken, 'membership_context' => $context];
        });
    }

    public function switchSession(User $user, Store $session, string $target): MembershipContext
    {
        $this->requireDatabaseSession($user, $session);
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('A session switch must own its transaction.');
        }
        $originalId = $session->getId();
        $attributes = $session->all();
        $rotated = false;
        try {
            return $this->memberships->forAccount($user->id, function () use ($user, $session, $target, $originalId, &$rotated): MembershipContext {
                $this->credentials->session($originalId, $user->id);
                $context = $this->contexts->select($user->id, $this->credentials->preference($user->id), $target);
                $this->credentials->session($originalId, $user->id);
                $rotated = true;
                // The same browser login keeps its CSRF token across a membership switch.
                $session->migrate(true);
                $session->save();
                $this->credentials->bindSession($session->getId(), $user->id, $context->selectedId);
                $this->auditSwitch($user, $target);

                return $context;
            });
        } catch (Throwable $exception) {
            if ($rotated) {
                $session->setId($originalId);
                $session->flush();
                $session->replace($attributes);
                $session->setExists(true);
            }

            throw $exception;
        }
    }

    public function readToken(User $user, PersonalAccessToken $presented): MembershipContext
    {
        return $this->memberships->forAccount($user->id, function () use ($user, $presented): MembershipContext {
            $token = $this->credentials->token($user, $presented);
            $binding = $this->credentials->tokenBinding($token);
            $context = $this->contexts->read($user->id, $this->credentials->preference($user->id), $binding['membership_id']);
            if ($binding['membership_id'] === null && $context->selectedId !== null) {
                $this->credentials->bindToken($token, $context->selectedId);
            } else {
                $this->credentials->tokenBinding($token->refresh());
            }

            return $context;
        });
    }

    public function readSession(User $user, Store $session): MembershipContext
    {
        $this->requireDatabaseSession($user, $session);

        return $this->memberships->forAccount($user->id, function () use ($user, $session): MembershipContext {
            $binding = $this->credentials->session($session->getId(), $user->id);
            $context = $this->contexts->read($user->id, $this->credentials->preference($user->id), $binding['membership_id']);
            if ($binding['membership_id'] === null && $context->selectedId !== null) {
                $this->credentials->bindSession($session->getId(), $user->id, $context->selectedId, $binding['generation']);
            } else {
                $this->credentials->session($session->getId(), $user->id);
            }

            return $context;
        });
    }

    /** Resolve the token deadline while the current credential is fenced. Browser session checks refresh their lifetime. */
    public function currentExpiry(User $user, PersonalAccessToken|Store $credential): ?CarbonImmutable
    {
        return $credential instanceof PersonalAccessToken
            ? $this->credentials->tokenExpiry($this->credentials->token($user, $credential))
            : null;
    }

    public function setPreference(User $user, PersonalAccessToken|Store $credential, MembershipPreference $preference): void
    {
        $this->memberships->forAccount($user->id, function () use ($user, $credential, $preference): void {
            $this->binding($user, $credential);
            $this->credentials->setPreference($user->id, $preference);
        });
    }

    /**
     * @template T
     *
     * @param  Closure(TenantMembership): bool  $allows
     * @param  Closure(TenantMembership, AuthorizationGeneration): T  $action
     * @return T
     */
    public function withCurrent(User $user, PersonalAccessToken|Store $credential, Closure $allows, Closure $action): mixed
    {
        return $this->memberships->forAccount($user->id, function () use ($user, $credential, $allows, $action): mixed {
            $binding = $this->binding($user, $credential);
            $current = $this->activeMembership($user->id, $binding['membership_id']);
            $allowed = $allows($current);
            if ($this->binding($user, $credential) !== $binding) {
                throw new AuthenticationException;
            }
            if (! $allowed) {
                throw new AuthorizationException;
            }
            $generation = new AuthorizationGeneration($user->id, $binding['generation'], $credential instanceof Store ? 'browser' : 'native');

            return $action($current, $generation);
        });
    }

    /**
     * @template T
     *
     * @param  Closure(TenantMembership): bool  $allows
     * @param  Closure(TenantMembership): T  $action
     * @return T
     */
    public function withGeneration(AuthorizationGeneration $generation, Closure $allows, Closure $action): mixed
    {
        if (! Str::isUuid($generation->userId) || ! Str::isUuid($generation->id)) {
            throw new AuthenticationException;
        }

        return $this->memberships->forAccount($generation->userId, function () use ($generation, $allows, $action): mixed {
            $binding = $this->generationBinding($generation);
            $current = $this->activeMembership($generation->userId, $binding['membership_id']);
            $allowed = $allows($current);
            if ($this->generationBinding($generation) !== $binding) {
                throw new AuthenticationException;
            }

            if (! $allowed) {
                throw new AuthorizationException;
            }

            return $action($current);
        });
    }

    private function authenticatedPreviousToken(User $user, Request $request): PersonalAccessToken
    {
        [$previousUser, $previousCredential] = $this->requestCredential($request, 'sanctum');
        $bearer = $request->bearerToken();
        $presented = $bearer === null ? null : PersonalAccessToken::findToken($bearer);
        if ($previousUser->id !== $user->id || ! $previousCredential instanceof PersonalAccessToken
            || $presented?->id !== $previousCredential->id || ! hash_equals($presented->token, $previousCredential->token)) {
            throw new AuthenticationException;
        }

        return $previousCredential;
    }

    private function boundMembership(User $user, Store|PersonalAccessToken $credential): ?string
    {
        try {
            return $this->binding($user, $credential)['membership_id'];
        } catch (AuthenticationException) {
            return null;
        }
    }

    /** @return array{generation: string, membership_id: ?string} */
    private function generationBinding(AuthorizationGeneration $generation): array
    {
        return match ($generation->transport) {
            'browser' => $this->credentials->sessionGeneration($generation->userId, $generation->id),
            'native' => $this->credentials->tokenGeneration(User::query()->findOrFail($generation->userId), $generation->id),
            default => throw new AuthenticationException,
        };
    }

    /** @return array{generation: string, membership_id: ?string} */
    private function binding(User $user, PersonalAccessToken|Store $credential): array
    {
        if ($credential instanceof Store) {
            $this->requireDatabaseSession($user, $credential);

            return $this->credentials->session($credential->getId(), $user->id);
        }

        return $this->credentials->tokenBinding($this->credentials->token($user, $credential));
    }

    private function activeMembership(string $userId, ?string $membershipId): TenantMembership
    {
        $bound = $membershipId === null
            ? null
            : TenantMembership::query()->where('user_id', $userId)->find($membershipId);
        if ($bound === null) {
            throw new AuthorizationException;
        }
        $current = $this->memberships->reconcile($bound->tenant_id, $userId);
        if ($current->id !== $bound->id || $current->state !== TenantMembershipState::Active) {
            throw new AuthorizationException;
        }

        return $current;
    }

    private function requireDatabaseSession(User $user, Store $session): void
    {
        $guard = $this->sessionGuard($session);
        if ($session->get($guard->getName()) !== $user->id || $guard->id() !== $user->id) {
            throw new AuthenticationException;
        }
    }

    private function sessionGuard(Store $session): SessionGuard
    {
        $guard = Auth::guard('web');
        $connection = config('session.connection') ?? DB::getDefaultConnection();
        if (! $guard instanceof SessionGuard || $guard->getSession() !== $session
            || ! $session->getHandler() instanceof DatabaseSessionHandler || $connection !== DB::getDefaultConnection()
            || config('session.table') !== 'sessions') {
            throw new AuthenticationException;
        }

        return $guard;
    }

    private function assertCurrentLogin(User $user): void
    {
        $current = User::query()->find($user->id);
        if ($current === null || $current->email_version !== $user->email_version
            || ! hash_equals($current->password, $user->password)) {
            throw new AuthenticationException;
        }
    }

    private function auditSwitch(User $user, string $target): void
    {
        $membership = TenantMembership::query()->where('user_id', $user->id)->findOrFail($target);
        if (DB::scalar('SHOW transaction_isolation') !== 'read committed') {
            throw new LogicException('Membership switching requires a current audit snapshot.');
        }
        Activity::acquireHashChainLock($membership->tenant_id, wait: false);
        $event = activity('authorization')->causedBy($user)->performedOn($membership)->event('membership.switched')
            ->tap(static function ($event) use ($membership): void {
                /** @var Activity $event */
                $event->tenant_id = $membership->tenant_id;
            })->log('Membership switched');
        if ($event === null) {
            throw new LogicException('Membership switch audit could not be persisted.');
        }
    }
}
