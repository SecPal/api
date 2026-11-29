<?php

// SPDX-FileCopyrightText: 2025 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Database\Factories;

use App\Models\Employee;
use App\Services\PersonnelEvidence\EvidenceClassification;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\EmployeeDocument>
 */
class EmployeeDocumentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'tenant_id' => fn (array $attributes): int => Employee::withTrashed()->whereKey($attributes['employee_id'])->firstOrFail()->tenant_id,
            'uploaded_by' => null,
            'title' => fake()->sentence(3),
            'evidence_class' => EvidenceClassification::Qualification->value,
            'file_name' => fake()->word().'.pdf',
            'file_path' => 'employee_documents/'.fake()->uuid().'.enc',
            'mime_type' => 'application/pdf',
            'file_size' => fake()->numberBetween(10000, 5000000), // 10KB to 5MB
            'expiry_date' => fake()->optional()->dateTimeBetween('now', '+2 years'),
            'status' => 'valid',
        ];
    }

    /**
     * Contract document.
     */
    public function contract(): static
    {
        return $this->state(fn (array $attributes) => [
            'evidence_class' => EvidenceClassification::Agreement->value,
            'file_name' => 'Arbeitsvertrag_'.fake()->lastName().'.pdf',
        ]);
    }

    /**
     * Certificate document.
     */
    public function certificate(): static
    {
        return $this->state(fn (array $attributes) => [
            'evidence_class' => EvidenceClassification::Qualification->value,
            'expiry_date' => fake()->dateTimeBetween('+1 year', '+3 years'),
        ]);
    }
}
