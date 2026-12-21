<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BudgetRequest extends Model
{
    use SoftDeletes;
    public function getConnectionName()
    {
        return config('database_domains.financial', parent::getConnectionName());
    }

    public const STATUS_SUBMITTED = 'Submitted';
    public const STATUS_UNDER_REVIEW = 'Under Review';
    public const STATUS_APPROVED = 'Approved';
    public const STATUS_RETURNED = 'Returned';
    public const STATUS_REJECTED = 'Rejected';

    public const TYPE_PLAN = 'Budget Plan';
    public const TYPE_EMERGENCY = 'Emergency Budget';

    public const SOURCE_INTERNAL = 'internal';
    public const SOURCE_EXTERNAL = 'external_sync';

    protected $fillable = [
        'department_id', 'request_code', 'request_type', 'fiscal_year', 'requested_amount',
        'purpose', 'remarks', 'status', 'source', 'external_ref', 'submitted_by',
        'reviewed_by', 'reviewed_at', 'review_notes', 'approved_budget_id',
    ];

    protected $casts = [
        'requested_amount' => 'decimal:2',
        'fiscal_year' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    protected $appends = ['has_plan'];

    public function supportingDocuments()
    {
        return $this->hasMany(SupportingDocument::class, 'reference_id')
            ->where('reference_type', 'budget_request');
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approvedBudget()
    {
        return $this->belongsTo(Budget::class, 'approved_budget_id');
    }

    public function getHasPlanAttribute(): bool
    {
        if (array_key_exists('supporting_documents_count', $this->attributes)) {
            return ((int) $this->attributes['supporting_documents_count']) > 0;
        }
        return $this->supportingDocuments()->exists();
    }

    public function isReviewable(): bool
    {
        return in_array($this->status, [self::STATUS_SUBMITTED, self::STATUS_UNDER_REVIEW], true);
    }
}
