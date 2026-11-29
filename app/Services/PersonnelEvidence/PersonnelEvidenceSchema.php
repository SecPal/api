<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Install on the clean baseline as part of the coordinated functional cutover. */
final class PersonnelEvidenceSchema
{
    public function apply(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Personnel evidence requires PostgreSQL.');
        }

        DB::transaction(function (): void {
            Schema::table('employee_documents', function (Blueprint $table): void {
                $table->enum('evidence_class', array_column(EvidenceClassification::cases(), 'value'));
                $table->timestampTz('released_at', 6)->nullable();
                $table->timestampTz('erasure_requested_at', 6)->nullable();
                $table->timestampTz('content_unlinked_at', 6)->nullable();
                $table->timestampTz('metadata_minimized_at', 6)->nullable();
                $table->string('privacy_object_version', 64);
                $table->uuid('replaces_id')->nullable();
                $table->unique(['tenant_id', 'employee_id', 'id'], 'personnel_evidence_owner_unique');
                $table->foreign(['tenant_id', 'employee_id', 'replaces_id'], 'personnel_evidence_predecessor_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employee_documents')->restrictOnDelete();
                $table->dropForeign(['tenant_id', 'employee_id']);
                $table->foreign(['tenant_id', 'employee_id'], 'personnel_evidence_employee_fk')
                    ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
                $table->index(['tenant_id', 'employee_id', 'evidence_class'], 'personnel_evidence_class_index');
            });

            Schema::create('personnel_evidence_purposes', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id');
                $table->uuid('employee_id');
                $table->uuid('document_id');
                $table->uuid('employment_period_id')->nullable();
                $table->enum('rule', array_column(RetentionRule::cases(), 'value'));
                $table->string('rule_version', 80);
                $table->string('legal_basis', 128);
                $table->uuid('applicability_reference');
                $table->uuid('specific_authority_reference')->nullable();
                $table->uuid('reviewed_by_membership_id');
                $table->date('source_reviewed_on');
                $table->timestampTz('event_at', 6)->nullable();
                $table->uuid('event_reference')->nullable();
                $table->timestampTz('review_due_at', 6);
                $table->timestampTz('closed_at', 6)->nullable();
                $table->uuid('closure_reference')->nullable();
                $table->uuid('closure_event_reference')->nullable();
                $table->foreign(['tenant_id', 'employee_id', 'document_id'], 'personnel_purpose_evidence_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employee_documents')->restrictOnDelete();
                $table->foreign(['tenant_id', 'employee_id', 'employment_period_id'], 'personnel_purpose_period_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employment_periods')->restrictOnDelete();
                $table->unique(['tenant_id', 'employee_id', 'document_id', 'id'], 'personnel_purpose_owner_unique');
                $table->index(['tenant_id', 'document_id']);
            });

            Schema::create('personnel_evidence_purpose_reviews', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id');
                $table->uuid('employee_id');
                $table->uuid('document_id');
                $table->uuid('purpose_id');
                $table->uuid('actor_membership_id');
                $table->uuid('authority_reference');
                $table->timestampTz('previous_review_due_at', 6);
                $table->timestampTz('review_due_at', 6);
                $table->timestampTz('recorded_at', 6);
                $table->foreign(['tenant_id', 'employee_id', 'document_id', 'purpose_id'], 'personnel_renewal_purpose_fk')
                    ->references(['tenant_id', 'employee_id', 'document_id', 'id'])->on('personnel_evidence_purposes')->restrictOnDelete();
            });

            Schema::create('personnel_evidence_holds', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id');
                $table->uuid('employee_id');
                $table->uuid('document_id');
                $table->uuid('placed_by_membership_id');
                $table->text('authority_enc')->nullable();
                $table->boolean('restricts_processing');
                $table->timestampTz('created_at', 6);
                $table->timestampTz('review_due_at', 6);
                $table->timestampTz('released_at', 6)->nullable();
                $table->uuid('released_by_membership_id')->nullable();
                $table->uuid('release_reference')->nullable();
                $table->foreign(['tenant_id', 'employee_id', 'document_id'], 'personnel_hold_evidence_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employee_documents')->restrictOnDelete();
                $table->index(['tenant_id', 'document_id', 'released_at']);
            });

            Schema::create('personnel_evidence_observations', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id');
                $table->uuid('employee_id');
                $table->uuid('document_id');
                $table->enum('observation', array_column(EvidenceObservation::cases(), 'value'));
                $table->enum('signature_form', array_column(EvidenceSignature::cases(), 'value'))->nullable();
                $table->uuid('observation_reference');
                $table->uuid('recorded_by_membership_id');
                $table->timestampTz('observed_at', 6);
                $table->timestampTz('recorded_at', 6);
                $table->foreign(['tenant_id', 'employee_id', 'document_id'], 'personnel_observation_evidence_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employee_documents')->restrictOnDelete();
                $table->unique(['document_id', 'observation', 'observation_reference'], 'personnel_observation_reference_unique');
            });

            Schema::create('personnel_employment_end_boundaries', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id');
                $table->uuid('employee_id');
                $table->uuid('period_id');
                $table->uuid('evidence_id');
                $table->foreignUuid('governing_terms_id')->nullable()->constrained('employment_terms_versions')->restrictOnDelete();
                $table->uuid('actor_membership_id');
                $table->enum('basis', array_column(EmploymentEndBasis::cases(), 'value'));
                $table->uuid('authority_reference');
                $table->timestampTz('effective_at', 6);
                $table->timestampTz('recorded_at', 6);
                $table->unique(['tenant_id', 'employee_id', 'period_id', 'evidence_id', 'id'], 'personnel_boundary_owner_unique');
                $table->foreign(['tenant_id', 'employee_id', 'period_id'], 'personnel_boundary_period_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employment_periods')->restrictOnDelete();
                $table->foreign(['tenant_id', 'employee_id', 'evidence_id'], 'personnel_boundary_evidence_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employee_documents')->restrictOnDelete();
            });

            Schema::create('personnel_employment_end_approvals', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id');
                $table->uuid('employee_id');
                $table->uuid('period_id');
                $table->uuid('evidence_id');
                $table->uuid('boundary_id');
                $table->uuid('previous_approval_id')->nullable();
                $table->uuid('actor_membership_id');
                $table->enum('basis', array_column(EmploymentEndBasis::cases(), 'value'));
                $table->uuid('authority_reference');
                $table->timestampTz('effective_at', 6);
                $table->timestampTz('recorded_at', 6);
                $table->jsonb('observations');
                $table->text('reason_enc');
                $table->unique(['tenant_id', 'employee_id', 'period_id', 'id'], 'personnel_end_approval_owner_unique');
                $table->foreign(['tenant_id', 'employee_id', 'period_id'], 'personnel_end_period_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employment_periods')->restrictOnDelete();
                $table->foreign(['tenant_id', 'employee_id', 'evidence_id'], 'personnel_end_evidence_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('employee_documents')->restrictOnDelete();
                $table->foreign(['tenant_id', 'employee_id', 'period_id', 'evidence_id', 'boundary_id'], 'personnel_end_boundary_fk')
                    ->references(['tenant_id', 'employee_id', 'period_id', 'evidence_id', 'id'])
                    ->on('personnel_employment_end_boundaries')->restrictOnDelete();
                $table->foreign(['tenant_id', 'employee_id', 'period_id', 'previous_approval_id'], 'personnel_end_previous_fk')
                    ->references(['tenant_id', 'employee_id', 'period_id', 'id'])->on('personnel_employment_end_approvals')->restrictOnDelete();
            });
            Schema::table('employment_period_ends', function (Blueprint $table): void {
                $table->foreign(['tenant_id', 'employee_id', 'employment_period_id', 'verification_id'], 'employment_end_verified_fk')
                    ->references(['tenant_id', 'employee_id', 'period_id', 'id'])->on('personnel_employment_end_approvals')->restrictOnDelete();
            });

            Schema::create('personnel_bwr_evidence', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id');
                $table->uuid('employee_id');
                $table->enum('kind', array_column(BwrEvidenceKind::cases(), 'value'));
                $table->uuid('upload_id')->nullable();
                $table->uuid('actor_membership_id');
                $table->uuid('external_reference');
                $table->timestampTz('observed_at', 6);
                $table->timestampTz('recorded_at', 6);
                $table->string('registration_state', 20)->nullable();
                $table->text('bwr_identifier_enc')->nullable();
                $table->unique(['tenant_id', 'employee_id', 'id'], 'personnel_bwr_evidence_owner_unique');
                $table->unique(['tenant_id', 'employee_id', 'kind', 'external_reference'], 'personnel_bwr_evidence_reference_unique');
                $table->foreign(['tenant_id', 'employee_id'], 'personnel_bwr_evidence_employee_fk')
                    ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
                $table->foreign(['tenant_id', 'employee_id', 'upload_id'], 'personnel_bwr_evidence_upload_fk')
                    ->references(['tenant_id', 'employee_id', 'id'])->on('personnel_bwr_evidence')->restrictOnDelete();
            });

            Schema::create('personnel_privacy_state', function (Blueprint $table): void {
                $table->boolean('singleton')->primary()->default(true);
                $table->boolean('quarantined')->default(false);
                $table->uuid('stream')->nullable();
                $table->string('reconciled_checkpoint', 64)->nullable();
            });
            DB::table('personnel_privacy_state')->insert(['singleton' => true]);
            Schema::create('personnel_privacy_decisions', function (Blueprint $table): void {
                $table->unsignedBigInteger('sequence')->primary();
                $table->uuid('stream');
                $table->foreignId('tenant_id');
                $table->uuid('document_id');
                $table->text('canonical_decision');
                $table->timestampTz('acknowledged_at', 6)->nullable();
                $table->foreign('document_id', 'personnel_privacy_evidence_fk')
                    ->references('id')->on('employee_documents')->restrictOnDelete();
                $table->index(['tenant_id', 'document_id', 'acknowledged_at']);
            });

            DB::unprepared(<<<'SQL'
                ALTER TABLE employee_documents
                    ALTER COLUMN title_enc DROP NOT NULL,
                    ALTER COLUMN document_type DROP NOT NULL,
                    ALTER COLUMN file_name_enc DROP NOT NULL,
                    ALTER COLUMN file_path DROP NOT NULL,
                    ALTER COLUMN mime_type DROP NOT NULL,
                    ALTER COLUMN file_size DROP NOT NULL,
                    ADD CONSTRAINT personnel_evidence_content_state CHECK (
                        (content_unlinked_at IS NULL
                            AND file_path IS NOT NULL AND mime_type IS NOT NULL AND file_size IS NOT NULL)
                        OR (content_unlinked_at IS NOT NULL AND erasure_requested_at IS NOT NULL
                            AND content_unlinked_at >= erasure_requested_at
                            AND title_enc IS NULL AND description_enc IS NULL AND file_name_enc IS NULL
                            AND file_path IS NULL AND mime_type IS NULL AND file_size IS NULL
                            AND uploaded_by IS NULL)
                    ),
                    ADD CONSTRAINT personnel_evidence_agreement_release CHECK (released_at IS NULL OR evidence_class = 'agreement'),
                    ADD CONSTRAINT personnel_evidence_bwr_upload_excluded CHECK (evidence_class <> 'bwr_upload'),
                    ADD CONSTRAINT personnel_evidence_minimization CHECK (
                        content_unlinked_at IS NOT NULL OR (
                            (metadata_minimized_at IS NULL AND title_enc IS NOT NULL AND file_name_enc IS NOT NULL)
                            OR (metadata_minimized_at IS NOT NULL AND title_enc IS NULL
                                AND file_name_enc IS NULL AND description_enc IS NULL)
                        )
                    );

                ALTER TABLE personnel_evidence_purposes
                    ADD CONSTRAINT personnel_purpose_event CHECK ((event_at IS NULL) = (event_reference IS NULL)),
                    ADD CONSTRAINT personnel_purpose_period CHECK (
                        (rule IN ('guard_employment_end', 'work_authorization_copy', 'claim_defense_review')) = (employment_period_id IS NOT NULL)
                    ),
                    ADD CONSTRAINT personnel_purpose_closure CHECK (
                        (closed_at IS NULL) = (closure_reference IS NULL)
                        AND (closed_at IS NULL) = (closure_event_reference IS NULL)
                    );

                ALTER TABLE personnel_evidence_holds
                    ADD CONSTRAINT personnel_hold_review CHECK (review_due_at > created_at),
                    ADD CONSTRAINT personnel_hold_release CHECK (
                        (released_at IS NULL AND released_by_membership_id IS NULL AND release_reference IS NULL)
                        OR (released_at IS NOT NULL AND released_at >= created_at
                            AND released_by_membership_id IS NOT NULL AND release_reference IS NOT NULL)
                    );

                ALTER TABLE personnel_evidence_observations
                    ADD CONSTRAINT personnel_evidence_observation_signature CHECK ((observation = 'signature') = (signature_form IS NOT NULL)),
                    ADD CONSTRAINT personnel_evidence_observation_time CHECK (observed_at <= recorded_at);

                CREATE FUNCTION protect_personnel_evidence() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                BEGIN
                    IF TG_OP <> 'UPDATE' THEN
                        RAISE EXCEPTION 'Personnel evidence records are retained' USING ERRCODE = '23514';
                    END IF;
                    IF (OLD.id, OLD.tenant_id, OLD.employee_id, OLD.evidence_class, OLD.replaces_id, OLD.deleted_at, OLD.privacy_object_version)
                        IS DISTINCT FROM (NEW.id, NEW.tenant_id, NEW.employee_id, NEW.evidence_class, NEW.replaces_id, NEW.deleted_at, NEW.privacy_object_version)
                        OR (OLD.erasure_requested_at IS NOT NULL
                            AND OLD.erasure_requested_at IS DISTINCT FROM NEW.erasure_requested_at)
                        OR (OLD.content_unlinked_at IS NOT NULL AND OLD.content_unlinked_at IS DISTINCT FROM NEW.content_unlinked_at)
                        OR (OLD.erasure_requested_at IS NULL AND NEW.content_unlinked_at IS NOT NULL)
                        OR (OLD.metadata_minimized_at IS NOT NULL
                            AND OLD.metadata_minimized_at IS DISTINCT FROM NEW.metadata_minimized_at)
                        OR (NEW.content_unlinked_at IS NULL AND
                            (OLD.file_path, OLD.mime_type, OLD.file_size) IS DISTINCT FROM (NEW.file_path, NEW.mime_type, NEW.file_size))
                        OR (NEW.content_unlinked_at IS NULL AND NEW.metadata_minimized_at IS NULL AND
                            (OLD.file_name_enc, OLD.title_enc, OLD.description_enc)
                            IS DISTINCT FROM (NEW.file_name_enc, NEW.title_enc, NEW.description_enc)) THEN
                        RAISE EXCEPTION 'Personnel evidence content is immutable' USING ERRCODE = '23514';
                    END IF;

                    RETURN NEW;
                END;
                $$;

                CREATE FUNCTION bind_personnel_object_version() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                BEGIN
                    NEW.privacy_object_version := encode(sha256(convert_to(NEW.file_path, 'UTF8')), 'hex');
                    RETURN NEW;
                END;
                $$;

                CREATE TRIGGER personnel_object_version
                    BEFORE INSERT ON employee_documents
                    FOR EACH ROW EXECUTE FUNCTION bind_personnel_object_version();

                CREATE TRIGGER personnel_evidence_lifecycle
                    BEFORE UPDATE OR DELETE ON employee_documents
                    FOR EACH ROW EXECUTE FUNCTION protect_personnel_evidence();
                CREATE TRIGGER personnel_evidence_no_truncate
                    BEFORE TRUNCATE ON employee_documents
                    FOR EACH STATEMENT EXECUTE FUNCTION protect_personnel_evidence();

                CREATE FUNCTION protect_personnel_observations() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                BEGIN
                    RAISE EXCEPTION 'Personnel evidence observations are immutable' USING ERRCODE = '23514';
                END;
                $$;

                CREATE TRIGGER personnel_observations_immutable
                    BEFORE UPDATE OR DELETE ON personnel_evidence_observations
                    FOR EACH ROW EXECUTE FUNCTION protect_personnel_observations();
                CREATE TRIGGER personnel_observations_no_truncate
                    BEFORE TRUNCATE ON personnel_evidence_observations
                    FOR EACH STATEMENT EXECUTE FUNCTION protect_personnel_observations();
                CREATE TRIGGER personnel_bwr_evidence_immutable
                    BEFORE UPDATE OR DELETE ON personnel_bwr_evidence
                    FOR EACH ROW EXECUTE FUNCTION protect_personnel_observations();
                CREATE TRIGGER personnel_purpose_reviews_immutable
                    BEFORE UPDATE OR DELETE ON personnel_evidence_purpose_reviews
                    FOR EACH ROW EXECUTE FUNCTION protect_personnel_observations();
                CREATE TRIGGER personnel_end_approvals_immutable
                    BEFORE UPDATE OR DELETE ON personnel_employment_end_approvals
                    FOR EACH ROW EXECUTE FUNCTION protect_personnel_observations();
                CREATE TRIGGER personnel_end_boundaries_immutable
                    BEFORE UPDATE OR DELETE ON personnel_employment_end_boundaries
                    FOR EACH ROW EXECUTE FUNCTION protect_personnel_observations();
                CREATE TRIGGER personnel_end_approvals_no_truncate
                    BEFORE TRUNCATE ON personnel_employment_end_approvals
                    FOR EACH STATEMENT EXECUTE FUNCTION protect_personnel_observations();

                CREATE FUNCTION require_verified_personnel_end() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                BEGIN
                    IF NEW.valid_until IS NOT NULL AND NEW.end_verification IS NULL THEN
                        RAISE EXCEPTION 'The employment end requires an authorized evidence decision' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                $$;

                CREATE TRIGGER personnel_employment_end_verified
                    BEFORE INSERT OR UPDATE OF valid_until, end_verification ON employment_periods
                    FOR EACH ROW EXECUTE FUNCTION require_verified_personnel_end();

                CREATE FUNCTION protect_personnel_privacy_handoff() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                BEGIN
                    IF TG_OP <> 'UPDATE' THEN
                        RAISE EXCEPTION 'Personnel privacy order is retained' USING ERRCODE = '23514';
                    END IF;
                    IF (OLD.sequence, OLD.stream, OLD.tenant_id, OLD.document_id, OLD.canonical_decision)
                        IS DISTINCT FROM (NEW.sequence, NEW.stream, NEW.tenant_id, NEW.document_id, NEW.canonical_decision)
                        OR (OLD.acknowledged_at IS NOT NULL AND OLD.acknowledged_at IS DISTINCT FROM NEW.acknowledged_at) THEN
                        RAISE EXCEPTION 'Personnel privacy decisions are immutable' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                $$;

                CREATE TRIGGER personnel_privacy_handoff_immutable
                    BEFORE UPDATE OR DELETE ON personnel_privacy_decisions
                    FOR EACH ROW EXECUTE FUNCTION protect_personnel_privacy_handoff();
                CREATE TRIGGER personnel_privacy_handoff_no_truncate
                    BEFORE TRUNCATE ON personnel_privacy_decisions
                    FOR EACH STATEMENT EXECUTE FUNCTION protect_personnel_privacy_handoff();
                SQL);
        });
    }
}
