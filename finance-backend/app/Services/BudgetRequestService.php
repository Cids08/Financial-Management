<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetRequest;
use App\Models\Department;
use App\Models\SupportingDocument;
use App\Support\FileStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BudgetRequestService
{
    public function stats(): array
    {
        $q = BudgetRequest::query()->whereNull('deleted_at');

        return [
            'total' => (clone $q)->count(),
            'submitted' => (clone $q)->where('status', BudgetRequest::STATUS_SUBMITTED)->count(),
            'under_review' => (clone $q)->where('status', BudgetRequest::STATUS_UNDER_REVIEW)->count(),
            'approved' => (clone $q)->where('status', BudgetRequest::STATUS_APPROVED)->count(),
            'returned' => (clone $q)->whereIn('status', [BudgetRequest::STATUS_RETURNED, BudgetRequest::STATUS_REJECTED])->count(),
        ];
    }

    public function paginate(array $filters, int $perPage = 20)
    {
        $query = BudgetRequest::query()
            ->with(['department', 'submitter', 'reviewer'])
            ->withCount(['supportingDocuments as supporting_documents_count'])
            ->with(['supportingDocuments' => fn ($q) => $q->latest('uploaded_at')->limit(1)]);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['request_type'])) {
            $query->where('request_type', $filters['request_type']);
        }
        if (! empty($filters['fiscal_year'])) {
            $query->where('fiscal_year', $filters['fiscal_year']);
        }
        if (! empty($filters['department_id'])) {
            $query->where('department_id', $filters['department_id']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($term) {
                $q->where('request_code', 'ilike', $term)
                    ->orWhere('purpose', 'ilike', $term)
                    ->orWhere('external_ref', 'ilike', $term)
                    ->orWhereHas('department', fn ($d) => $d->where('department_name', 'ilike', $term));
            });
        }

        if (! empty($filters['archived'])) {
            $query->onlyTrashed();
        }

        return $query->latest('created_at')->paginate($perPage);
    }

    public function archive(BudgetRequest $request): BudgetRequest
    {
        if ($request->status === BudgetRequest::STATUS_APPROVED) {
            throw ValidationException::withMessages(['status' => 'Approved requests cannot be archived.']);
        }
        $request->delete();
        return $request;
    }

    public function restore(BudgetRequest $request): BudgetRequest
    {
        $request->restore();
        return $request->fresh(['department','submitter','reviewer','supportingDocuments']);
    }

    public function create(array $data, int $userId): BudgetRequest
    {
        $data['submitted_by'] = $userId;
        $data['status'] = BudgetRequest::STATUS_SUBMITTED;
        $data['source'] = $data['source'] ?? BudgetRequest::SOURCE_INTERNAL;
        $data['request_code'] = $this->generateCode($data);

        return BudgetRequest::create($data);
    }

    public function update(BudgetRequest $request, array $data): BudgetRequest
    {
        if (! $request->isReviewable()) {
            throw ValidationException::withMessages(['status' => 'Only submitted or under-review requests can be edited.']);
        }

        $request->update(collect($data)->only([
            'department_id', 'request_type', 'fiscal_year', 'requested_amount', 'purpose', 'remarks',
        ])->all());

        return $request->fresh(['department', 'submitter', 'reviewer', 'supportingDocuments']);
    }

    public function attachPlan(BudgetRequest $request, UploadedFile $file, int $userId): SupportingDocument
    {
        $path = $file->store("budget-request-plans/{$request->id}", FileStorage::DISK);

        return SupportingDocument::create([
            'reference_type' => 'budget_request',
            'reference_id' => $request->id,
            'file_name' => basename($path),
            'original_name' => $file->getClientOriginalName(),
            'storage_path' => $path,
            'mime_type' => $file->getClientMimeType(),
            'file_size' => $file->getSize(),
            'uploaded_by' => $userId,
            'uploaded_at' => now(),
        ]);
    }

    public function markUnderReview(BudgetRequest $request, int $userId): BudgetRequest
    {
        if ($request->status !== BudgetRequest::STATUS_SUBMITTED) {
            throw ValidationException::withMessages(['status' => 'Only submitted requests can be marked under review.']);
        }

        $request->update([
            'status' => BudgetRequest::STATUS_UNDER_REVIEW,
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
        ]);

        return $request->fresh(['department', 'submitter', 'reviewer']);
    }

    public function review(BudgetRequest $request, string $status, ?string $notes, int $userId): BudgetRequest
    {
        if (! $request->isReviewable()) {
            throw ValidationException::withMessages(['status' => 'This request has already been finalized.']);
        }
        if (! in_array($status, [BudgetRequest::STATUS_RETURNED, BudgetRequest::STATUS_REJECTED, BudgetRequest::STATUS_UNDER_REVIEW], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid review action.']);
        }

        $request->update([
            'status' => $status,
            'review_notes' => $notes,
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
        ]);

        return $request->fresh(['department', 'submitter', 'reviewer']);
    }

    public function approveAndCreateBudget(BudgetRequest $request, array $budgetData, int $userId): BudgetRequest
    {
        if (! $request->isReviewable()) {
            throw ValidationException::withMessages(['status' => 'This request has already been finalized.']);
        }
        if (! $request->has_plan) {
            throw ValidationException::withMessages(['plan' => 'Attach the department budget plan before approval.']);
        }

        return DB::connection(config('database_domains.budget'))->transaction(function () use ($request, $budgetData, $userId) {
            $locked = BudgetRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $locked->isReviewable()) {
                throw ValidationException::withMessages(['status' => 'This request has already been finalized.']);
            }

            $payload = [
                'department_id' => $locked->department_id,
                'fiscal_year' => $locked->fiscal_year,
                'budget_name' => $budgetData['budget_name'],
                'budget_type' => $budgetData['budget_type'],
                'allocated_amount' => $budgetData['allocated_amount'] ?? $locked->requested_amount,
                'warning_percentage' => $budgetData['warning_percentage'] ?? null,
                'start_date' => $budgetData['start_date'],
                'end_date' => $budgetData['end_date'],
                'remarks' => $budgetData['remarks'] ?? $locked->purpose,
                'account_allocations' => $budgetData['account_allocations'] ?? [],
            ];

            $budget = app(BudgetService::class)->create($payload, $userId);

            $latestPlan = $locked->supportingDocuments()->latest('uploaded_at')->first();
            if ($latestPlan) {
                SupportingDocument::create([
                    'reference_type' => 'budget',
                    'reference_id' => $budget->id,
                    'file_name' => $latestPlan->file_name,
                    'original_name' => $latestPlan->original_name,
                    'storage_path' => $latestPlan->storage_path,
                    'mime_type' => $latestPlan->mime_type,
                    'file_size' => $latestPlan->file_size,
                    'uploaded_by' => $userId,
                    'uploaded_at' => now(),
                ]);
            }

            $budget = app(BudgetService::class)->approve($budget, $userId);

            $locked->update([
                'status' => BudgetRequest::STATUS_APPROVED,
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
                'review_notes' => $budgetData['review_notes'] ?? $locked->review_notes,
                'approved_budget_id' => $budget->id,
            ]);

            return $locked->fresh(['department', 'submitter', 'reviewer', 'approvedBudget']);
        });
    }

    public function syncFromPayload(array $rows, int $userId): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $externalRef = trim((string) ($row['external_ref'] ?? ''));
            $dept = null;
            if (! empty($row['department_id'])) {
                $dept = Department::find($row['department_id']);
            }
            if (! $dept && ! empty($row['department_name'])) {
                $dept = Department::where('department_name', 'ilike', trim($row['department_name']))->first();
            }
            if (! $dept) {
                $skipped++;
                continue;
            }

            $payload = [
                'department_id' => $dept->id,
                'request_type' => $row['request_type'] ?? BudgetRequest::TYPE_PLAN,
                'fiscal_year' => (int) ($row['fiscal_year'] ?? now()->year),
                'requested_amount' => $row['requested_amount'] ?? 0,
                'purpose' => $row['purpose'] ?? null,
                'remarks' => $row['remarks'] ?? null,
                'source' => BudgetRequest::SOURCE_EXTERNAL,
                'external_ref' => $externalRef ?: null,
                'submitted_by' => $userId,
                'status' => BudgetRequest::STATUS_SUBMITTED,
            ];

            if ($externalRef) {
                $existing = BudgetRequest::where('source', BudgetRequest::SOURCE_EXTERNAL)
                    ->where('external_ref', $externalRef)
                    ->first();
                if ($existing) {
                    if ($existing->isReviewable()) {
                        $existing->update(collect($payload)->except(['submitted_by', 'status', 'source', 'external_ref'])->all());
                        $updated++;
                    } else {
                        $skipped++;
                    }
                    continue;
                }
            }

            $payload['request_code'] = $this->generateCode($payload);
            BudgetRequest::create($payload);
            $created++;
        }

        return compact('created', 'updated', 'skipped');
    }

    private function generateCode(array $data): string
    {
        $fy = $data['fiscal_year'] ?? now()->year;
        $prefix = ($data['request_type'] ?? '') === BudgetRequest::TYPE_EMERGENCY ? 'EMR' : 'BPR';
        $base = "BR-{$fy}-{$prefix}";
        $code = $base.'-001';
        $n = 1;
        while (BudgetRequest::where('request_code', $code)->exists()) {
            $n++;
            $code = sprintf('%s-%03d', $base, $n);
        }

        return $code;
    }
}
