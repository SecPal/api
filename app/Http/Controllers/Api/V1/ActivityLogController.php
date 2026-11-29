<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexActivityLogRequest;
use App\Http\Resources\ActivityResource;
use App\Models\Activity;
use App\Models\TenantMembership;
use App\Policies\ActivityPolicy;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Support\LikePattern;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function __construct(
        private readonly CredentialMembershipService $credentials,
        private readonly ActivityPolicy $policy,
    ) {}

    public function index(IndexActivityLogRequest $request): JsonResponse
    {
        return $this->within($request, function (Builder $query) use ($request): JsonResponse {
            $this->applyFilters($query, $request);
            $activities = $query->with(['causer', 'subject'])
                ->orderByDesc('created_at')->orderByDesc('id')
                ->paginate($request->integer('per_page', 15));

            return ActivityResource::collection($activities)->response($request);
        });
    }

    public function show(Request $request, string $activity): JsonResponse
    {
        return $this->within($request, fn (Builder $query): JsonResponse => (new ActivityResource(
            $this->findActivity($query->with(['causer', 'subject']), $activity),
        ))->response($request));
    }

    public function verify(Request $request, string $activity): JsonResponse
    {
        return $this->within($request, function (Builder $query) use ($activity): JsonResponse {
            $activity = $this->findActivity($query, $activity);

            return response()->json([
                'data' => [
                    'activity_id' => (string) $activity->id,
                    'verification' => [
                        'chain_valid' => $activity->verifyChain(),
                        'chain_link_valid' => $activity->verifyChainLink(),
                        'merkle_valid' => $activity->verifyMerkleProof(),
                        'ots_valid' => $activity->verifyOpenTimestamp(),
                    ],
                    'details' => [
                        'event_hash' => $activity->event_hash,
                        'previous_hash' => $activity->previous_hash,
                        'merkle_root' => $activity->merkle_root,
                        'merkle_batch_id' => $activity->merkle_batch_id,
                        'ots_confirmed_at' => \App\Support\ApiTimestamp::nullable($activity->ots_confirmed_at),
                        'is_orphaned_genesis' => $activity->is_orphaned_genesis,
                        'orphaned_reason' => $activity->orphaned_reason,
                    ],
                ],
            ]);
        });
    }

    /** @param Closure(Builder<Activity>): JsonResponse $action */
    private function within(Request $request, Closure $action): JsonResponse
    {
        [$user, $credential] = $this->credentials->requestCredential($request);

        return $this->credentials->withCurrent($user, $credential, static fn (): bool => true,
            fn (TenantMembership $membership): JsonResponse => $action($this->policy->visibleTo($membership)));
    }

    /** @param Builder<Activity> $query */
    private function findActivity(Builder $query, string $id): Activity
    {
        abort_unless(
            preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 &&
                (strlen($id) < 19 || strcmp($id, '9223372036854775807') <= 0),
            404,
        );

        return $query->whereKey($id)->firstOrFail();
    }

    /**
     * Apply user-provided filters to the query.
     *
     * @param  Builder<Activity>  $query
     */
    protected function applyFilters(Builder $query, IndexActivityLogRequest $request): void
    {
        // Date range filter
        if ($request->has('from_date')) {
            $query->where('created_at', '>=', $request->date('from_date'));
        }

        if ($request->has('to_date')) {
            $toDate = $request->date('to_date');
            if ($toDate !== null) {
                $query->where('created_at', '<=', $toDate->endOfDay());
            }
        }

        // Log name filter (exact match)
        if ($request->has('log_name')) {
            $query->where('log_name', $request->string('log_name')->toString());
        }

        // Search in description and persisted subject metadata (case-insensitive)
        if ($request->filled('search')) {
            $search = LikePattern::escape($request->string('search')->toString());
            $query->where(function ($searchQuery) use ($search): void {
                $like = "%{$search}%";

                $searchQuery->where('description', 'ilike', $like)
                    ->orWhereRaw("coalesce(properties ->> 'subject_name', '') ilike ?", [$like])
                    ->orWhereRaw("coalesce(properties ->> 'subject_identifier', '') ilike ?", [$like])
                    ->orWhereRaw("coalesce(attribute_changes -> 'attributes' ->> 'name', '') ilike ?", [$like])
                    ->orWhereRaw("coalesce(attribute_changes -> 'attributes' ->> 'customer_number', '') ilike ?", [$like])
                    ->orWhereRaw("coalesce(attribute_changes -> 'attributes' ->> 'site_number', '') ilike ?", [$like])
                    ->orWhereRaw("coalesce(attribute_changes -> 'old' ->> 'name', '') ilike ?", [$like])
                    ->orWhereRaw("coalesce(attribute_changes -> 'old' ->> 'customer_number', '') ilike ?", [$like])
                    ->orWhereRaw("coalesce(attribute_changes -> 'old' ->> 'site_number', '') ilike ?", [$like]);
            });
        }

        // Causer filter
        if ($request->has('causer_type')) {
            $query->where('causer_type', $request->string('causer_type')->toString());
        }

        if ($request->has('causer_id')) {
            $query->where('causer_id', $request->string('causer_id')->toString());
        }

        // Subject filter
        if ($request->has('subject_type')) {
            $query->where('subject_type', $request->string('subject_type')->toString());
        }

        if ($request->has('subject_id')) {
            $query->where('subject_id', $request->string('subject_id')->toString());
        }
    }
}
