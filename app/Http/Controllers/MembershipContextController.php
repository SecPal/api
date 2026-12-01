<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\MembershipContext\CredentialMembershipService;
use App\Services\MembershipContext\MembershipPreference;
use App\Services\MembershipContext\MembershipUnavailable;
use App\Services\MembershipContext\NativeAdoptionConflict;
use App\Services\MembershipContext\NativeMembershipAdoption;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

final class MembershipContextController extends Controller
{
    public function __construct(
        private readonly CredentialMembershipService $credentials,
        private readonly NativeMembershipAdoption $adoption,
    ) {}

    public function show(Request $request): JsonResponse
    {
        [$user, $credential] = $this->credentials->requestCredential($request);
        if ($credential instanceof PersonalAccessToken) {
            [$context, $revision] = $this->adoption->read($user, $credential);
            $response = $this->noStore($context->wire());

            return $revision === null ? $response : $response->header('SecPal-Adoption-Revision', $revision);
        }

        return $this->noStore($this->credentials->readSession($user, $credential)->wire());
    }

    public function selectBrowser(Request $request): JsonResponse
    {
        [$user, $credential] = $this->credentials->requestCredential($request);
        if (! $credential instanceof Store) {
            throw new AuthenticationException;
        }

        try {
            $context = $this->credentials->switchSession($user, $credential, $this->membershipId($request));
        } catch (MembershipUnavailable) {
            return $this->unavailable();
        }

        return $this->noStore($context->wire());
    }

    public function prepareNative(Request $request): JsonResponse
    {
        [$user, $credential] = $this->credentials->requestCredential($request);
        if (! $credential instanceof PersonalAccessToken) {
            throw new AuthenticationException;
        }

        $body = $request->json()->all();
        if (array_diff(array_keys($body), ['membership_id', 'revision']) !== []) {
            throw ValidationException::withMessages(['membership_id' => ['The request contains unsupported fields.']]);
        }
        $values = Validator::make($body, ['membership_id' => ['required', 'uuid'], 'revision' => ['required', 'uuid']])->validate();
        $target = $values['membership_id'];
        $revision = $values['revision'];
        if (! is_string($target) || ! is_string($revision)) {
            throw ValidationException::withMessages(['membership_id' => ['A UUID string is required.']]);
        }

        try {
            return $this->noStore($this->adoption->prepare($user, $credential, strtolower($revision), strtolower($target)));
        } catch (MembershipUnavailable) {
            return $this->unavailable();
        } catch (NativeAdoptionConflict) {
            return $this->noStore(['message' => 'This credential adoption revision is unavailable.', 'code' => 'ADOPTION_CONFLICT'], 409);
        }
    }

    public function confirmNative(Request $request, string $revision): Response
    {
        $this->adoption->confirm(strtolower($revision), $request->bearerToken());

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function cancelNative(Request $request, string $revision): Response
    {
        $this->adoption->cancel(strtolower($revision), $request->bearerToken());

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function updatePreference(Request $request): Response
    {
        [$user, $credential] = $this->credentials->requestCredential($request);
        $value = $this->value($request, 'preference', ['required', Rule::enum(MembershipPreference::class)]);
        $this->credentials->setPreference($user, $credential, MembershipPreference::from($value));

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    private function membershipId(Request $request): string
    {
        return strtolower($this->value($request, 'membership_id', ['required', 'uuid']));
    }

    /** @param list<mixed> $rules */
    private function value(Request $request, string $key, array $rules): string
    {
        $body = $request->json()->all();
        if (array_diff(array_keys($body), [$key]) !== []) {
            throw ValidationException::withMessages([$key => ['The request contains unsupported fields.']]);
        }
        $validated = Validator::make($body, [$key => $rules])->validate();
        $value = $validated[$key] ?? null;

        return is_string($value) ? $value : throw ValidationException::withMessages([$key => ['A string is required.']]);
    }

    private function unavailable(): JsonResponse
    {
        return $this->noStore(['message' => 'This membership is unavailable.', 'code' => 'MEMBERSHIP_UNAVAILABLE'], 409);
    }

    /** @param array<string, mixed> $body */
    private function noStore(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
