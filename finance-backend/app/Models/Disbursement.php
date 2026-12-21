<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Disbursement extends Model
{
    public function getConnectionName()
    {
        return config('database_domains.financial', parent::getConnectionName());
    }

    use SoftDeletes;

    protected $fillable = [
        'source_type',
        'ap_id',
        'department_id',
        // Set at release time for payroll disbursements. Records WHICH budget
        // this payment actually consumed, so the utilization ledger can list
        // the transactions behind `budgets.used_amount`. Null for AP-sourced
        // disbursements, which have never moved a budget.
        'budget_id',
        'cash_account_id',
        'voucher_number',
        'payee',
        'payment_date',
        'released_date',
        'amount_paid',
        'currency',
        'payment_method',
        'reference_number',
        'status',
        'approved_by',
        'approved_at',
        'released_by',
        'has_attachment',
        'rejection_reason',
        'rejected_by',
        'rejected_at',
        'remarks',
        'created_by',
        'updated_by',
        'deleted_by',
        // EWT withholding fields — written at release time by
        // DisbursementService::releaseAp() (gross amount_paid settles the
        // AP liability; ewt_amount is accrued as EWT Payable; net_amount is
        // what actually leaves the cash account).
        'ewt_rate',
        'ewt_atc_code',
        'ewt_amount',
        'net_amount',
        // Payroll-only fields — null for source_type = 'ap'.
        'payroll_batch_number',
        'pay_period_start',
        'pay_period_end',
        'employee_count',
    ];

    protected $casts = [
        'payment_date' => 'date',
        'released_date' => 'date',
        'amount_paid' => 'decimal:2',
        'ewt_rate' => 'decimal:2',
        'ewt_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'has_attachment' => 'boolean',
        'pay_period_start' => 'date',
        'pay_period_end' => 'date',
        'employee_count' => 'integer',
    ];

    public function accountsPayable()
    {
        return $this->belongsTo(AccountsPayable::class, 'ap_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function budget()
    {
        return $this->belongsTo(Budget::class);
    }

    public function cashAccount()
    {
        return $this->belongsTo(CashAccount::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function releaser()
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /**
     * Supporting documents (proof of payment, signed voucher, etc), same
     * convention as Budget::supportingDocuments() — keyed by
     * reference_type = 'disbursement', not a real foreign key.
     *
     * NOTE: this table also has a literal has_attachment boolean column,
     * which is denormalized against this relation. DisbursementService
     * keeps that column in sync on attach — see attachDocument().
     */
    public function supportingDocuments()
    {
        return $this->hasMany(SupportingDocument::class, 'reference_id')
            ->where('reference_type', 'disbursement');
    }

    public function isPayroll(): bool
    {
        return $this->source_type === 'payroll';
    }

    // "Archive" is implemented as a plain soft delete on this table
    // (deleted_at / deleted_by) — there is no separate archived_at column.
    // trashed() already comes from SoftDeletes; this is just a readable
    // alias for it, matching the naming Resources/Controllers use elsewhere.
    public function isArchived(): bool
    {
        return $this->trashed();
    }
}