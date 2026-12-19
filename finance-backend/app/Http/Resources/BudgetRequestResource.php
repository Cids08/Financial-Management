<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $latest = $this->relationLoaded('supportingDocuments') ? $this->supportingDocuments->first() : null;
        return [
            'id' => $this->id,
            'request_code' => $this->request_code,
            'department_id' => $this->department_id,
            'department_name' => $this->whenLoaded('department', fn () => $this->department?->department_name),
            'request_type' => $this->request_type,
            'fiscal_year' => $this->fiscal_year,
            'requested_amount' => (float) $this->requested_amount,
            'purpose' => $this->purpose,
            'remarks' => $this->remarks,
            'status' => $this->status,
            'source' => $this->source,
            'external_ref' => $this->external_ref,
            'submitted_by' => $this->submitted_by,
            'submitted_by_name' => $this->whenLoaded('submitter', fn () => $this->submitter ? ($this->submitter->fullName() ?: $this->submitter->email) : null),
            'reviewed_by' => $this->reviewed_by,
            'reviewed_by_name' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? ($this->reviewer->fullName() ?: $this->reviewer->email) : null),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'review_notes' => $this->review_notes,
            'approved_budget_id' => $this->approved_budget_id,
            'has_plan' => $this->has_plan,
            'plan_file_name' => $this->has_plan ? ($latest?->original_name) : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
