<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBudgetRequestSubmissionRequest;
use App\Http\Resources\BudgetRequestResource;
use App\Models\BudgetRequest;
use App\Models\SupportingDocument;
use App\Services\BudgetRequestService;
use App\Support\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BudgetRequestController extends Controller
{
    public function __construct(private BudgetRequestService $requests) {}

    public function stats()
    {
        return response()->json(['success' => true, 'data' => $this->requests->stats()]);
    }

    public function index(Request $request)
    {
        $items = $this->requests->paginate(
            $request->only(['status', 'request_type', 'fiscal_year', 'department_id', 'search', 'archived']),
            (int) $request->input('per_page', 20)
        );

        return response()->json([
            'success' => true,
            'data' => BudgetRequestResource::collection($items),
            'meta' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'total' => $items->total()],
        ]);
    }

    public function store(StoreBudgetRequestSubmissionRequest $request)
    {
        $item = $this->requests->create($request->validated(), $request->user()->id);
        return response()->json(['success' => true, 'message' => 'Budget request submitted.', 'data' => new BudgetRequestResource($item->load(['department','submitter']))], 201);
    }

    public function update(StoreBudgetRequestSubmissionRequest $request, BudgetRequest $budgetRequest)
    {
        try {
            $item = $this->requests->update($budgetRequest, $request->validated());
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }
        return response()->json(['success' => true, 'message' => 'Budget request updated.', 'data' => new BudgetRequestResource($item)]);
    }

    public function show(BudgetRequest $budgetRequest)
    {
        return response()->json(['success' => true, 'data' => new BudgetRequestResource($budgetRequest->load(['department','submitter','reviewer','approvedBudget']))]);
    }

    public function uploadPlan(Request $request, BudgetRequest $budgetRequest)
    {
        $request->validate(['plan' => ['required', 'file', 'mimes:pdf,doc,docx,xls,xlsx', 'max:10240']]);
        $doc = $this->requests->attachPlan($budgetRequest, $request->file('plan'), $request->user()->id);
        return response()->json(['success' => true, 'message' => 'Budget plan attached.', 'data' => $doc], 201);
    }

    public function viewPlan(BudgetRequest $budgetRequest)
    {
        $doc = $budgetRequest->supportingDocuments()->latest('uploaded_at')->first();
        abort_unless($doc && $doc->storage_path, 404, 'No budget plan found.');
        return response()->json(['success' => true, 'data' => [
            'id' => $doc->id,
            'url' => FileStorage::signedUrl($doc->storage_path),
            'originalName' => $doc->original_name,
            'mimeType' => $doc->mime_type,
            'expires_in' => FileStorage::DOCUMENT_TTL_SECONDS,
        ]]);
    }

    public function downloadPlan(BudgetRequest $budgetRequest)
    {
        $doc = $budgetRequest->supportingDocuments()->latest('uploaded_at')->first();
        abort_unless($doc && $doc->storage_path, 404, 'No budget plan found.');
        return response()->json(['success' => true, 'data' => ['url' => FileStorage::signedUrl($doc->storage_path)]]);
    }

    public function planHistory(BudgetRequest $budgetRequest)
    {
        $documents = $budgetRequest->supportingDocuments()
            ->with('uploader')
            ->latest('uploaded_at')
            ->get();

        return response()->json([
            'success' => true,
            'message' => '',
            'data' => $documents->map(fn ($doc) => [
                'id' => $doc->id,
                'original_name' => $doc->original_name,
                'file_size' => $doc->file_size,
                'uploaded_at' => $doc->uploaded_at?->toIso8601String(),
                'uploaded_by_name' => $doc->uploader
                    ? trim(($doc->uploader->first_name ?? '').' '.($doc->uploader->last_name ?? ''))
                    : null,
                'has_file' => (bool) $doc->storage_path,
            ]),
        ]);
    }

    public function downloadPlanVersion(BudgetRequest $budgetRequest, SupportingDocument $document)
    {
        $this->authorizePlanVersion($budgetRequest, $document);
        return response()->json(['success' => true, 'data' => ['url' => FileStorage::signedUrl($document->storage_path)]]);
    }

    public function viewPlanVersion(BudgetRequest $budgetRequest, SupportingDocument $document)
    {
        $this->authorizePlanVersion($budgetRequest, $document);
        return response()->json(['success' => true, 'data' => [
            'id' => $document->id,
            'url' => FileStorage::signedUrl($document->storage_path),
            'originalName' => $document->original_name,
            'mimeType' => $document->mime_type,
            'expires_in' => FileStorage::DOCUMENT_TTL_SECONDS,
        ]]);
    }

    private function authorizePlanVersion(BudgetRequest $budgetRequest, SupportingDocument $document): void
    {
        abort_unless($document->reference_type === 'budget_request' && $document->reference_id === $budgetRequest->id, 404, 'This document does not belong to this budget request.');
        abort_unless($document->storage_path, 404, 'No file stored for this plan version.');
    }

    public function markUnderReview(Request $request, BudgetRequest $budgetRequest)
    {
        try {
            $item = $this->requests->markUnderReview($budgetRequest, $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }
        return response()->json(['success' => true, 'message' => 'Request marked under review.', 'data' => new BudgetRequestResource($item)]);
    }

    public function review(Request $request, BudgetRequest $budgetRequest)
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:Under Review,Returned,Rejected'],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $item = $this->requests->review($budgetRequest, $data['status'], $data['review_notes'] ?? null, $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }
        return response()->json(['success' => true, 'message' => 'Budget request updated.', 'data' => new BudgetRequestResource($item)]);
    }

    public function approve(Request $request, BudgetRequest $budgetRequest)
    {
        $data = $request->validate([
            'budget_name' => ['required', 'string', 'max:255'],
            'budget_type' => ['required', 'string', 'max:100'],
            'allocated_amount' => ['required', 'numeric', 'min:'.config('business.min_invoice_amount')],
            'warning_percentage' => ['nullable', 'numeric', 'min:1', 'max:100'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'review_notes' => ['nullable', 'string', 'max:2000'],
            'account_allocations' => ['required', 'array', 'min:1'],
            'account_allocations.*.account_id' => ['required', 'integer', 'distinct'],
            'account_allocations.*.allocated_amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
        ]);
        try {
            $item = $this->requests->approveAndCreateBudget($budgetRequest, $data, $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }
        return response()->json(['success' => true, 'message' => 'Budget request approved and budget created for monitoring.', 'data' => new BudgetRequestResource($item)]);
    }

    public function sync(Request $request)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.external_ref' => ['nullable', 'string', 'max:100'],
            'items.*.department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'items.*.department_name' => ['nullable', 'string', 'max:255'],
            'items.*.request_type' => ['required', 'string', 'in:Budget Plan,Emergency Budget'],
            'items.*.fiscal_year' => ['required', 'digits:4', 'integer'],
            'items.*.requested_amount' => ['required', 'numeric', 'min:0'],
            'items.*.purpose' => ['nullable', 'string', 'max:500'],
            'items.*.remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        $result = $this->requests->syncFromPayload($data['items'], $request->user()->id);
        return response()->json(['success' => true, 'message' => 'Budget requests synced.', 'data' => $result]);
    }

    public function archive(BudgetRequest $budgetRequest)
    {
        try {
            $this->requests->archive($budgetRequest);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }
        return response()->json(['success' => true, 'message' => 'Budget request archived.']);
    }

    public function restore(Request $request, int $budgetRequest)
    {
        $item = BudgetRequest::onlyTrashed()->findOrFail($budgetRequest);
        $item = $this->requests->restore($item);
        return response()->json(['success' => true, 'message' => 'Budget request restored.', 'data' => new BudgetRequestResource($item)]);
    }
}
