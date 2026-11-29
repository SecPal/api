<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Invitations;

use App\Contracts\TenantBootstrapAuthority;
use App\Exceptions\GlobalIdentityKeyException;
use App\Jobs\DeliverGlobalIdentityOperation;
use App\Models\Activity;
use App\Models\GlobalIdentityOperation;
use App\Models\TenantInvitation;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Repositories\TenantInvitationRepository;
use App\Repositories\TenantMembershipRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\GlobalIdentity\AccountLifecycleFence;
use App\Services\GlobalIdentity\GlobalEmailAddress;
use App\Services\GlobalIdentity\GlobalIdentityAccounts;
use App\Services\GlobalIdentity\GlobalIdentityOperationContext;
use App\Services\GlobalIdentity\GlobalIdentityOperationService;
use App\Services\GlobalIdentity\GlobalIdentityOperationType;
use App\Services\GlobalIdentity\GlobalIdentityTerminalReason;
use App\Services\GlobalIdentity\GlobalIdentityWorkingKeyPurpose;
use App\Services\GlobalIdentity\GlobalIdentityWorkingKeyRegistry;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Services\MembershipContext\MembershipRequestAuthorization;
use App\Services\TenantKekRegistry;
use App\Services\TenantMembershipService;
use App\Services\TenantProvisioner;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use LogicException;
use SensitiveParameter;

final readonly class TenantInvitationService
{
    public function __construct(
        private TenantInvitationRepository $invitations,
        private GlobalIdentityOperationService $operations,
        private GlobalIdentityAccounts $accounts,
        private AccountLifecycleFence $lifecycle,
        private TenantMembershipRepository $membershipRecords,
        private TenantMembershipService $memberships,
        private AccessAssignmentService $access,
        private AccessAssignmentRepository $assignments,
        private CredentialMembershipService $credentials,
        private MembershipRequestAuthorization $authorization,
        private GlobalIdentityWorkingKeyRegistry $workingKeys,
        private TenantProvisioner $provisioner,
        private TenantKekRegistry $kek,
        private InvitationEmployeeLink $employeeLinks,
        private ?TenantBootstrapAuthority $bootstrapAuthority = null,
    ) {}

    public function bootstrap(string $approvalId, string $name): int
    {
        if (! GlobalIdentityOperationContext::isCanonicalId($approvalId) || $this->bootstrapAuthority === null) {
            throw new AuthorizationException;
        }
        $plan = $this->bootstrapAuthority->approvedPlan($approvalId);
        $name = Str::trim($name);
        if ($plan->approvalId !== $approvalId || $name === '' || $plan->name !== $name || ! $plan->expires->isFuture()
            || preg_match('/\A[a-zA-Z0-9._:-]{1,128}\z/', $plan->operator) !== 1 || $plan->grants === []) {
            throw new AuthorizationException;
        }
        $recipient = GlobalEmailAddress::parse($plan->recipient)->original();
        $intendedUser = $this->accounts->find($recipient)?->id;

        return $this->lifecycle->run($intendedUser === null ? [] : [$intendedUser], function () use ($plan, $name, $recipient, $intendedUser): int {
            if ($this->accounts->find($recipient)?->id !== $intendedUser) {
                throw new AuthorizationException;
            }
            $grants = [];
            foreach ($plan->grants as $input) {
                $this->assertBootstrapGrant($input);
                $grants[] = new InvitationGrant($input);
            }
            $key = $this->provisioner->create($name);
            $this->kek->verifyTenantInventory();
            $invitation = $this->issue($key->tenant_id, null, $plan->approvalId, $recipient, $intendedUser, $grants, $plan->expires);
            $this->audit($invitation, 'tenant.bootstrap.invited', null, ['approval_id' => $plan->approvalId, 'operator' => $plan->operator]);
            DeliverGlobalIdentityOperation::dispatchInvitation($invitation->id);

            return $key->tenant_id;
        });
    }

    /** @param list<array{right: array{kind: string, name: string}, scopes: list<array{kind: string, target_id?: string}>, valid_from: string, valid_until: ?string}> $grants */
    public function delegateFromRequest(Request $request, #[SensitiveParameter] string $recipient, array $grants, ?string $employeeId): TenantInvitation
    {
        $inviter = $this->requestIssuer($request);
        $inputs = array_map(fn (array $grant): AccessAssignmentInput => $this->access->inputFor($inviter, $employeeId, $grant), $grants);

        return $this->delegate($inviter, $recipient, $inputs, now()->toImmutable()->addDay(), $request, $employeeId);
    }

    /** @param list<AccessAssignmentInput> $grants */
    public function delegate(
        TenantMembership $inviter,
        #[SensitiveParameter] string $recipient,
        array $grants,
        CarbonImmutable $expires,
        ?Request $request = null,
        ?string $employeeId = null,
    ): TenantInvitation {
        $actorId = $inviter->user_id ?? throw new AuthorizationException;
        if (($grants === [] && $employeeId === null) || ! $expires->isFuture()) {
            throw new AuthorizationException;
        }
        $recipient = GlobalEmailAddress::parse($recipient)->original();
        $intendedUser = $this->accounts->find($recipient)?->id;
        $accounts = $intendedUser === null ? [$actorId] : [$actorId, $intendedUser];

        return $this->lifecycle->run($accounts, fn (): TenantInvitation => $this->withIssuer($request, $inviter,
            function (TenantMembership $issuer) use ($actorId, $recipient, $intendedUser, $grants, $expires, $employeeId): TenantInvitation {
                if ($this->accounts->find($recipient)?->id !== $intendedUser) {
                    throw new AuthorizationException;
                }
                if ($employeeId !== null) {
                    $this->employeeLinks->authorize($issuer, $employeeId, $intendedUser);
                }
                $planned = [];
                foreach ($grants as $input) {
                    $planned[] = new InvitationGrant($input, $this->access->authorizePlannedGrant($issuer, $input, $employeeId));
                }
                $bucket = 'tenant-invitation-recipient:'.$this->accounts->throttleDigest($recipient);
                if (RateLimiter::hit($bucket, 3600) > 5) {
                    throw new ThrottleRequestsException('Invitation limit reached.');
                }
                $invitation = $this->issue($issuer->tenant_id, $issuer->id, null, $recipient, $intendedUser, $planned, $expires, $employeeId);
                $this->audit($invitation, 'tenant.invitation.issued', User::query()->findOrFail($actorId));
                DeliverGlobalIdentityOperation::dispatchInvitation($invitation->id);

                return $invitation;
            },
        ), wait: DB::transactionLevel() === 0);
    }

    public function accept(
        string $id,
        #[SensitiveParameter] string $token,
        ?Request $request,
        #[SensitiveParameter] ?InvitationRegistration $registration,
        #[SensitiveParameter] ?EmployeeLinkProof $employeeProof = null,
    ): bool {
        $observed = $this->invitations->find($id);
        if ($observed === null) {
            return false;
        }
        // An eligible failed proof must commit its terminal outcome before the
        // caller can respond or roll back unrelated work.
        if ($observed->intended_employee_id !== null && DB::transactionLevel() !== 0) {
            return false;
        }
        $authenticated = $request?->user('sanctum');
        if (($authenticated !== null && ! $authenticated instanceof User)
            || ($authenticated === null && $request?->bearerToken() !== null)) {
            return false;
        }
        // The sorted account lock set must already include the operation's
        // immutable recipient before consumption can acquire its row.
        if ($observed->bound_to_user && ($authenticated === null || $observed->intended_user_id !== $authenticated->id)) {
            return false;
        }
        // The configured password verifier may use network I/O. Require an
        // eligible proof first, then keep verification outside all row locks.
        if ($registration !== null && ($authenticated !== null || $observed->bound_to_user
            || ! $this->operations->observesLiveProof($id, GlobalIdentityOperationType::Invitation, $token)
            || Validator::make(
                ['name' => Str::trim($registration->name), 'password' => $registration->password],
                ['name' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', Password::defaults()]],
            )->fails())) {
            return false;
        }
        $inviter = $observed->inviter_membership_id === null
            ? null : $this->membershipRecords->byId($observed->tenant_id, $observed->inviter_membership_id);
        $accountId = $authenticated->id ?? (string) Str::uuid7();
        $accounts = $inviter?->user_id === null ? [$accountId] : [$inviter->user_id, $accountId];
        try {
            return $this->lifecycle->run($accounts, fn (): bool => $this->operations->consumeInvitation(
                $id,
                $token,
                function (GlobalIdentityOperation $operation) use ($inviter, $request, $authenticated, $registration, $accountId, $employeeProof): GlobalIdentityTerminalReason {
                    $invitation = $this->invitations->current($operation->context(), lock: true) ?? throw new AuthorizationException;
                    if ($invitation->inviter_membership_id !== null) {
                        if ($inviter === null || $inviter->id !== $invitation->inviter_membership_id
                            || ! $this->access->allows($inviter, 'memberships.invite', AccessScope::tenant())) {
                            throw new AuthorizationException;
                        }
                    }
                    if ($authenticated !== null && $request !== null) {
                        $this->credentials->assertRequestCredential($request, $authenticated, 'sanctum');
                    }
                    $recipient = $invitation->bound_to_user ? null : $this->operations->openRecipient($operation);
                    $account = $this->assertIntendedAccount($invitation, $recipient, $authenticated, $registration);
                    if ($account === null) {
                        $this->accounts->assertRegistrationAvailable(($recipient ?? throw new AuthorizationException)->original());
                    }
                    $membership = $account === null ? null : $this->membershipRecords->find($invitation->tenant_id, $accountId);
                    $employeeId = $invitation->intended_employee_id;
                    $employee = $employeeId === null ? null : $this->employeeLinks->authorize(
                        $inviter ?? throw new AuthorizationException, $employeeId, $account?->id,
                    );
                    $grants = array_map(InvitationGrant::fromStorage(...), $invitation->grants);
                    foreach ($grants as $grant) {
                        if ($inviter === null) {
                            $this->assertBootstrapGrant($grant->input);
                        } elseif ($this->access->authorizePlannedGrant($inviter, $grant->input, $employeeId) !== $grant->rolePermissions) {
                            throw new AuthorizationException;
                        }
                    }
                    if ($grants === []
                        && ($employee === null || ! $this->employeeLinks->hasEmploymentBasis($employee))
                        && ($membership === null || ! $this->memberships->hasBasis($membership))) {
                        throw new AuthorizationException;
                    }
                    $needsProof = $employee !== null
                        && ($membership?->employee_id !== $employeeId || $membership->employee_link_verified_at === null);
                    if ($needsProof) {
                        $matches = $employeeProof?->matches($employee);
                        if ($matches === null) {
                            throw new AuthorizationException;
                        }
                        if (! $matches) {
                            $this->invitations->revoke($invitation, now()->toImmutable());
                            $this->audit($invitation, 'tenant.invitation.proof_rejected', $account);

                            return GlobalIdentityTerminalReason::Revoked;
                        }
                    }

                    $account ??= $this->register(
                        $accountId, $recipient ?? throw new AuthorizationException, $registration ?? throw new AuthorizationException,
                    );
                    if ($needsProof || $membership === null) {
                        $membership = $this->memberships->link($invitation->tenant_id, $account->id, $employeeId, $needsProof);
                    }
                    $ids = $this->applyGrants($membership, $inviter, $grants);
                    $this->invitations->accept($invitation, now()->toImmutable());
                    $this->audit($invitation, 'tenant.invitation.accepted', $account, ['membership_id' => $membership->id, 'assignments' => $ids]);

                    return GlobalIdentityTerminalReason::Consumed;
                },
            ), wait: DB::transactionLevel() === 0);
        } catch (AuthenticationException|AuthorizationException|GlobalIdentityKeyException) {
            return false;
        }
    }

    public function revokeFromRequest(Request $request, string $id): void
    {
        $this->revoke($this->requestIssuer($request), $id, $request);
    }

    public function revoke(TenantMembership $inviter, string $id, ?Request $request = null): void
    {
        $observed = $this->invitations->find($id);
        $actor = $inviter->user_id;
        if ($observed === null || $actor === null || $observed->tenant_id !== $inviter->tenant_id
            || $observed->inviter_membership_id !== $inviter->id) {
            return;
        }
        $accounts = $observed->intended_user_id === null ? [$actor] : [$actor, $observed->intended_user_id];
        try {
            $this->lifecycle->run($accounts, fn () => $this->withIssuer($request, $inviter, function (TenantMembership $issuer) use ($observed): void {
                // Incident replacement takes the same issuer fence before touching
                // the operation rows, so the original handle stays revocable.
                $latest = $this->invitations->latest($observed);
                $this->operations->invalidate($latest->id, GlobalIdentityTerminalReason::Revoked);
                $context = new GlobalIdentityOperationContext(
                    GlobalIdentityOperationType::Invitation, $latest->id, $latest->intended_user_id, null, $latest->id, $latest->tenant_id,
                );
                $invitation = $this->invitations->current($context, lock: true) ?? throw new AuthorizationException;
                $this->invitations->revoke($invitation, now()->toImmutable());
                $this->audit($invitation, 'tenant.invitation.revoked', User::query()->findOrFail($issuer->user_id));
            }), wait: DB::transactionLevel() === 0);
        } catch (AuthorizationException) {
            // The caller receives the same response for unavailable and already closed invitations.
        }
    }

    private function requestIssuer(Request $request): TenantMembership
    {
        return $this->authorization->runUser($request, 'memberships.invite', AccessScope::tenant(),
            static fn (TenantMembership $membership): TenantMembership => $membership);
    }

    /**
     * @template T
     *
     * @param  Closure(TenantMembership): T  $operation
     * @return T
     */
    private function withIssuer(?Request $request, TenantMembership $inviter, Closure $operation): mixed
    {
        if ($request === null) {
            if (! $this->access->allows($inviter, 'memberships.invite', AccessScope::tenant())) {
                throw new AuthorizationException;
            }

            return $operation($inviter);
        }

        return $this->authorization->runUser($request, 'memberships.invite', AccessScope::tenant(),
            static function (TenantMembership $issuer) use ($inviter, $operation): mixed {
                if ($issuer->id !== $inviter->id) {
                    throw new AuthorizationException;
                }

                return $operation($issuer);
            },
        );
    }

    private function assertIntendedAccount(
        TenantInvitation $invitation,
        #[SensitiveParameter] ?GlobalEmailAddress $recipient,
        ?User $authenticated,
        #[SensitiveParameter] ?InvitationRegistration $registration,
    ): ?User {
        $account = $authenticated === null ? null : User::query()->find($authenticated->id);
        if ($authenticated !== null && ($account === null || $account->email_version !== $authenticated->email_version
            || ! hash_equals($account->password, $authenticated->password) || $registration !== null)) {
            throw new AuthorizationException;
        }
        if ($invitation->bound_to_user) {
            return $account !== null && $account->id === $invitation->intended_user_id ? $account : throw new AuthorizationException;
        }
        $known = $this->accounts->find(($recipient ?? throw new AuthorizationException)->original());
        if ($known !== null || $account !== null) {
            return $known !== null && $account !== null && $known->id === $account->id ? $account : throw new AuthorizationException;
        }
        if ($registration === null) {
            throw new AuthorizationException;
        }

        return null;
    }

    private function register(
        string $accountId,
        #[SensitiveParameter] GlobalEmailAddress $recipient,
        #[SensitiveParameter] InvitationRegistration $registration,
    ): User {
        $new = (new User)->forceFill([
            'id' => $accountId,
            'name' => Str::trim($registration->name),
            'password' => Hash::make($registration->password),
            'email_verified_at' => now(),
        ]);

        return $this->accounts->create($new, $recipient->original());
    }

    /** @param list<InvitationGrant> $grants
     * @return list<string>
     */
    private function applyGrants(TenantMembership $membership, ?TenantMembership $inviter, array $grants): array
    {
        if ($inviter !== null) {
            return array_map(
                fn (InvitationGrant $grant): string => $this->access->grant($inviter, $membership, $grant->input, $grant->rolePermissions)->id,
                $grants,
            );
        }
        $accountId = $membership->user_id ?? throw new AuthorizationException;
        $ids = [];
        $this->memberships->change($membership->tenant_id, $accountId, function (TenantMembership $current) use ($grants, &$ids): void {
            foreach ($grants as $grant) {
                $this->assertBootstrapGrant($grant->input);
                $ids[] = $this->assignments->issue($current, null, $grant->input, [])->id;
            }
        });

        return $ids;
    }

    private function assertBootstrapGrant(AccessAssignmentInput $input): void
    {
        if ($input->permission === null || ! AccessPermissionCatalog::permitsAll([$input->permission], $input->targets)
            || array_any($input->targets, static fn (AccessScope $scope): bool => $scope->type !== AccessScopeType::Tenant)
            || ($input->until !== null && ! $input->until->isFuture())) {
            throw new AuthorizationException;
        }
    }

    /** @param array<string, mixed> $properties */
    private function audit(TenantInvitation $invitation, string $event, ?User $actor, array $properties = []): void
    {
        if (DB::scalar('SHOW transaction_isolation') !== 'read committed') {
            throw new LogicException('Invitation audit requires READ COMMITTED.');
        }
        Activity::acquireHashChainLock($invitation->tenant_id, wait: false);
        $logger = activity('authorization')->performedOn($invitation)->event($event)->withProperties($properties);
        $actor === null ? $logger->causedByAnonymous() : $logger->causedBy($actor);
        if ($logger->tap(static function (Activity $activity) use ($invitation): void {
            $activity->tenant_id = $invitation->tenant_id;
        })->log($event) === null) {
            throw new LogicException('Invitation audit is unavailable.');
        }
    }

    /** @param list<InvitationGrant> $grants */
    private function issue(
        int $tenantId,
        ?string $inviter,
        ?string $approval,
        #[SensitiveParameter] string $recipient,
        ?string $intendedUser,
        array $grants,
        CarbonImmutable $expires,
        ?string $employeeId = null,
    ): TenantInvitation {
        // Both recipient forms require working invitation address custody.
        $this->workingKeys->withActiveKey(GlobalIdentityWorkingKeyPurpose::InvitationAddressEncryption, static fn (): bool => true);
        $id = (string) Str::uuid7();
        $invitation = $this->invitations->insert($id, $tenantId, $inviter, $approval, $intendedUser, $grants, $expires, $employeeId);
        $context = new GlobalIdentityOperationContext(GlobalIdentityOperationType::Invitation, $id, $intendedUser, null, $id, $tenantId);
        $this->operations->create($context, $expires, $intendedUser === null ? $recipient : null);

        return $invitation;
    }
}
