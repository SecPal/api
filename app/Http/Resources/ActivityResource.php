<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Resources;

use App\Models\Activity;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API Resource for Activity model.
 *
 * Transforms activity log data with optional verification information.
 * Supports eager loading of causer and subject.
 *
 * @see Activity
 * @see \App\Http\Controllers\Api\V1\ActivityLogController
 * @see SecPal/api#394 PR-11: ActivityLogController with scoped filtering
 * @see SecPal/api#385 Epic: Activity Logging & Audit Trail Strategy
 */
class ActivityResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        /** @var Activity $activity */
        $activity = $this->resource;
        $subject = $activity->relationLoaded('subject') ? $activity->getRelation('subject') : null;
        $causer = $activity->relationLoaded('causer') ? $activity->getRelation('causer') : null;

        return [
            'id' => (string) $activity->id,
            'tenant_id' => (string) $activity->tenant_id,

            // Core activity data
            'log_name' => $activity->log_name,
            'description' => $activity->description,
            'event' => $activity->event,

            // Subject (what was changed)
            'subject_type' => $activity->subject_type,
            'subject_id' => $activity->subject_id,
            'subject' => $this->when(
                $subject instanceof Model,
                static function () use ($activity, $subject): array {
                    return [
                        'type' => class_basename($activity->subject_type ?? ''),
                        'id' => $activity->subject_id,
                        // Include basic identification fields if available
                        'name' => $subject instanceof Model && ! $subject instanceof Employee ? $subject->getAttribute('name') : null,
                    ];
                }
            ),

            // Causer (who made the change)
            'causer_type' => $activity->causer_type,
            'causer_id' => $activity->causer_id,
            'causer' => $this->when(
                $causer instanceof Model,
                static function () use ($activity, $causer): array {
                    return [
                        'type' => class_basename($activity->causer_type ?? ''),
                        'id' => $activity->causer_id,
                        'name' => $causer instanceof Model ? $causer->getAttribute('name') : null,
                    ];
                }
            ),

            // Properties (change details)
            'properties' => $activity->properties,
            'batch_uuid' => $activity->batch_uuid,

            // Request metadata
            'ip_address' => $activity->ip_address,
            'user_agent' => $activity->user_agent,

            // Forensic fields (hash chain)
            'previous_hash' => $activity->previous_hash,
            'event_hash' => $activity->event_hash,

            // Merkle tree data
            'merkle_root' => $activity->merkle_root,
            'merkle_batch_id' => $activity->merkle_batch_id,
            'merkle_proof' => $activity->merkle_proof,

            // OpenTimestamp data
            'ots_submitted_at' => \App\Support\ApiTimestamp::nullable($activity->ots_submitted_at),
            'ots_confirmed_at' => \App\Support\ApiTimestamp::nullable($activity->ots_confirmed_at),
            'has_ots_proof' => $activity->ots_proof !== null,

            // Orphaned genesis handling
            'is_orphaned_genesis' => $activity->is_orphaned_genesis,
            'orphaned_reason' => $activity->orphaned_reason,
            'orphaned_at' => \App\Support\ApiTimestamp::nullable($activity->orphaned_at),

            // Timestamps
            'created_at' => \App\Support\ApiTimestamp::format($activity->created_at),
            'updated_at' => \App\Support\ApiTimestamp::format($activity->updated_at),

            // Verification data (only included when explicitly requested)
            // WARNING: Verification methods perform cryptographic operations.
            // Use include_verification=1 sparingly, especially with large result sets,
            // as it calls 4 verification methods per activity (chain, chain_link, merkle, OTS).
            'verification' => $this->when(
                $request->boolean('include_verification'),
                static function () use ($activity): array {
                    return [
                        'chain_valid' => $activity->verifyChain(),
                        'chain_link_valid' => $activity->verifyChainLink(),
                        'merkle_valid' => $activity->verifyMerkleProof(),
                        'ots_valid' => $activity->verifyOpenTimestamp(),
                    ];
                }
            ),
        ];
    }
}
