<?php

namespace App\Http\Requests;

use App\Models\BudgetRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBudgetRequestSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('budgets.manage');
    }

    public function rules(): array
    {
        return [
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'request_type' => ['required', 'string', Rule::in([BudgetRequest::TYPE_PLAN, BudgetRequest::TYPE_EMERGENCY])],
            'fiscal_year' => ['required', 'digits:4', 'integer', 'min:'.now()->year, 'max:'.(now()->year + 5)],
            'requested_amount' => ['required', 'numeric', 'min:'.config('business.min_invoice_amount')],
            'purpose' => ['nullable', 'string', 'max:500'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'source' => ['nullable', 'string', Rule::in([BudgetRequest::SOURCE_INTERNAL, BudgetRequest::SOURCE_EXTERNAL])],
            'external_ref' => ['nullable', 'string', 'max:100'],
        ];
    }
}
