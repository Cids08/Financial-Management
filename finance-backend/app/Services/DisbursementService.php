<?php

namespace App\Services;

use App\Models\AccountsPayable;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\CashAccount;
use App\Models\ChartOfAccount;
use App\Models\Disbursement;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Notification;
use App\Models\SupportingDocument;
use App\Support\FileStorage;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DisbursementService
{
    use \App\Concerns\LocksReferencePrefix;
    /**
     * Repairs the disbursement ledger: syncs status for disbursements that
     * already have journal entries posted, prunes duplicate GL postings
     * caused by multiple release clicks, restores the cash leg those
     * duplicates were double-counting, unwinds payroll budget charges, and
     * rebuilds linked AP paid/remaining balances from the journal rather
     * than by incrementing.
     *
     * IT WRITES TO THE LEDGER. It is deliberately NOT called from any read path.
     *
     * It used to be called from stats() and paginate(), which back GET
     * /api/disbursements/stats and GET /api/disbursements. That made every
     * list page load — and every crawler, prefetch, retry and second tab — a
     * financial write: entries deleted, cash balances incremented, AP
     * balances rewritten. Two concurrent reads could each observe the same
     * duplicate and both credit cash. The whole method is also wrapped in a
     * single try/catch that swallowed every failure into a log line, so a
     * half-applied repair looked like a clean page render.
     *
     * Run it on purpose instead:
     *   php artisan ledger:reconcile            (dry run, reports what it would do)
     *   php artisan ledger:reconcile --apply    (writes)
     *
     * The logic itself is idempotent, so running it repeatedly is safe — which
     * is what made the read-path call look harmless. Idempotent is not free.
     */
    public function reconcileReleasedDisbursements(): void
    {
        try {
            // Migrate any legacy lowercase 'disbursement' records to 'Disbursement'
            JournalEntryLine::where('reference_type', 'disbursement')
                ->update(['reference_type' => 'Disbursement']);

            $releasedDisbursementIds = JournalEntryLine::whereIn('reference_type', ['disbursement', 'Disbursement', 'Disbursements'])
                ->distinct()
                ->pluck('reference_id')
                ->filter();

            if ($releasedDisbursementIds->isEmpty()) {
                return;
            }

            $reconciledApIds = [];

            foreach ($releasedDisbursementIds as $disbursementId) {
                $disbursement = Disbursement::find($disbursementId);
                if (! $disbursement) {
                    continue;
                }

                // Find all unique journal entries posted for this disbursement
                $journalEntryIds = JournalEntryLine::whereIn('reference_type', ['disbursement', 'Disbursement', 'Disbursements'])
                    ->where('reference_id', $disbursementId)
                    ->distinct()
                    ->pluck('journal_entry_id')
                    ->sort()
                    ->values();

                // Prune duplicate entries if user clicked release multiple times
                if ($journalEntryIds->count() > 1) {
                    $keepId = $journalEntryIds->first();
                    $duplicateIds = $journalEntryIds->slice(1);

                    foreach ($duplicateIds as $dupId) {
                        // Restore ONLY the cash leg of the deleted entry.
                        //
                        // This used to sum every credit line in the entry and
                        // credit the cash account with the total. An AP
                        // release with withholding tax carries two credit
                        // lines — net cash out *and* the EWT payable — so
                        // pruning one duplicate inflated cash by the EWT as
                        // well. The deleted entry removes both sides from the
                        // ledger, so only the cash account, whose balance is
                        // a denormalised running total outside the journal,
                        // needs anything put back.
                        $cashAcc = $disbursement->cash_account_id
                            ? CashAccount::find($disbursement->cash_account_id)
                            : null;

                        $cashChartId = $cashAcc?->chart_of_account_id;

                        if ($cashAcc && $cashChartId) {
                            $cashCredit = (float) JournalEntryLine::where('journal_entry_id', $dupId)
                                ->where('account_id', $cashChartId)
                                ->where('credit', '>', 0)
                                ->sum('credit');

                            if ($cashCredit > 0) {
                                $cashAcc->increment('current_balance', $cashCredit);
                            }
                        }

                        if ($disbursement->isPayroll() && $disbursement->department_id) {
                            // Unwind the SAME budget the forward release
                            // charged. The old lookup here re-resolved the
                            // budget with a looser query than the release path
                            // used (no payment-date window, no Operational
                            // preference), so it could decrement a different
                            // budget than it incremented. Rows released before
                            // budget_id existed still fall back to the guess.
                            $chargedBudget = $disbursement->budget_id
                                ? Budget::find($disbursement->budget_id)
                                : Budget::where('department_id', $disbursement->department_id)
                                    ->where('status', Budget::STATUS_ACTIVE)
                                    ->first();

                            if ($chargedBudget) {
                                $chargedBudget->decrement('used_amount', $disbursement->amount_paid);
                                $chargedBudget->increment('remaining_amount', $disbursement->amount_paid);
                            }
                        }

                        JournalEntryLine::where('journal_entry_id', $dupId)->delete();
                        JournalEntry::where('id', $dupId)->delete();
                    }
                }

                // Ensure disbursement status is Released in the database
                if ($disbursement->status !== 'Released') {
                    $disbursement->update([
                        'status' => 'Released',
                        'released_date' => $disbursement->released_date ?? now()->toDateString(),
                    ]);
                }

                if ($disbursement->ap_id) {
                    $reconciledApIds[$disbursement->ap_id] = true;
                }
            }

            // Repair each linked AP bill from the journal-derived truth instead
            // of incrementing paid_amount.
            //
            // The old code only acted when the bill's status was not
            // Paid/Partially Paid, and releaseAp() left a partially-paid bill
            // on 'Pending'. Every subsequent GET /disbursements (or
            // /disbursements/stats) therefore added the same disbursement's
            // amount_paid a second time, and the AccountsPayable::saved hook
            // rewrote suppliers.current_balance from the result — so simply
            // listing disbursements corrupted AR/AP aging, supplier balances
            // and the dashboards. Recomputing the total from the set of
            // disbursements that actually carry a posted journal entry makes
            // this idempotent and self-healing for rows already corrupted.
            foreach (array_keys($reconciledApIds) as $apId) {
                $ap = AccountsPayable::find($apId);

                if (! $ap) {
                    continue;
                }

                $releasedTotal = (float) Disbursement::withTrashed()
                    ->where('ap_id', $apId)
                    ->where('status', 'Released')
                    ->sum('amount_paid');

                $originalAmount = (float) $ap->original_amount;
                $newPaid = min($releasedTotal, $originalAmount);
                $newRemaining = max(0, $originalAmount - $newPaid);

                // Overdue and Cancelled are owned by other rules:
                // AccountsPayableService derives Overdue from the due date,
                // and Cancelled is a void. Recomputing them here would hide
                // an overdue bill from the overdue dashboard, or quietly
                // un-void one, on a ledger repair that has nothing to do with
                // either. Only the fully-paid conclusion is safe to override.
                $desiredStatus = match (true) {
                    $newRemaining <= 0 => 'Paid',
                    in_array($ap->status, ['Overdue', 'Cancelled'], true) => $ap->status,
                    $newPaid > 0 => 'Partially Paid',
                    default => $ap->status,
                };

                // Nothing to repair — skip the write (and its saved-hook
                // supplier balance recalculation).
                if (round((float) $ap->paid_amount, 2) === round($newPaid, 2)
                    && round((float) $ap->remaining_balance, 2) === round($newRemaining, 2)
                    && $ap->status === $desiredStatus
                ) {
                    continue;
                }

                $ap->update([
                    'paid_amount' => $newPaid,
                    'remaining_balance' => $newRemaining,
                    'status' => $desiredStatus,
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Disbursement reconciliation: ' . $e->getMessage());
        }
    }

    public function stats(): array
    {
        $active = Disbursement::query()->whereNull('deleted_at');

        return [
            'total' => (clone $active)->count(),
            'pending' => (clone $active)->where('status', 'Pending')->count(),
            'approved' => (clone $active)->where('status', 'Approved')->count(),
            'released' => (clone $active)->where('status', 'Released')->count(),
            'total_paid' => (float) (clone $active)->where('status', 'Released')->sum('amount_paid'),
            'archived' => Disbursement::onlyTrashed()->count(),
            'payroll_pending' => (clone $active)->where('source_type', 'payroll')->where('status', 'Pending')->count(),
        ];
    }

    public function paginate(array $filters, int $perPage = 20)
    {
        $query = Disbursement::query()
            ->with(['accountsPayable', 'department', 'cashAccount', 'creator.title', 'approver.title', 'releaser.title'])
            ->withCount(['supportingDocuments as supporting_documents_count']);

        // Archived toggle — mirrors Expenses/Budgets: default excludes
        // trashed rows, ?archived=1 shows ONLY trashed rows.
        if (! empty($filters['archived'])) {
            $query->onlyTrashed();
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['ap_id'])) {
            $query->where('ap_id', $filters['ap_id']);
        }

        // 'ap' | 'payroll'. Accounts Payable disbursements are created and
        // managed here; payroll disbursements are created by the Payroll
        // module and only move through approve/reject/release on this
        // screen — see the guards in update()/archive()/attachDocument().
        if (! empty($filters['source_type'])) {
            $query->where('source_type', $filters['source_type']);
        }

        if (! empty($filters['department_id'])) {
            $query->where('department_id', $filters['department_id']);
        }

        // Payment-date range — a disbursement with a null payment_date
        // (still awaiting payment) is excluded whenever either bound is
        // set, matching the frontend's previous client-side behavior.
        if (! empty($filters['date_from'])) {
            $query->whereNotNull('payment_date')->where('payment_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereNotNull('payment_date')->where('payment_date', '<=', $filters['date_to']);
        }

        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($term) {
                $q->where('voucher_number', 'ilike', $term)
                    ->orWhere('payee', 'ilike', $term)
                    ->orWhere('reference_number', 'ilike', $term)
                    ->orWhere('payroll_batch_number', 'ilike', $term);
            });
        }

        $records = $query
            ->orderByRaw("
                CASE 
                    WHEN status = 'Pending' THEN 1
                    WHEN status = 'Approved' THEN 2
                    WHEN status = 'Released' THEN 3
                    ELSE 4
                END ASC
            ")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        // Page-wide eager load of the Active budget(s) for every payroll
        // department on this page, instead of DisbursementResource firing
        // one budget query per payroll row (has_active_budget + active_budget
        // used to be 2-3 N+1 queries per row). Payroll rows all land the
        // same department_id, so this is ~1 query per page, not per row.
        $payrollDeptIds = collect($records->items())
            ->filter(fn ($d) => $d->source_type === 'payroll' && $d->department_id)
            ->pluck('department_id')
            ->unique()
            ->values();

        if ($payrollDeptIds->isNotEmpty()) {
            $activeBudgets = Budget::whereIn('department_id', $payrollDeptIds)
                ->where('status', 'Active')
                ->orderBy('start_date')
                ->get()
                ->groupBy('department_id');

            foreach ($records as $d) {
                if ($d->source_type === 'payroll' && $d->department_id) {
                    $d->setRelation('activeBudgets', $activeBudgets->get($d->department_id, collect()));
                }
            }
        }

        return $records;
    }

    /**
     * Generates the next sequential voucher number, e.g. DV-0001, DV-0002.
     * Backs onto a real Postgres sequence (disbursement_voucher_seq — see
     * its migration) rather than reading MAX(voucher_number) under a lock;
     * see that migration's comment for why a locked aggregate read isn't
     * actually safe against concurrent creates here.
     */
    private function generateVoucherNumber(): string
    {
        $next = DB::selectOne("SELECT nextval('disbursement_voucher_seq') AS next_val")->next_val;

        return 'DV-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * PREVIEW ONLY — shows the frontend what the next voucher number will
     * probably be (e.g. for display in the Add Disbursement form before
     * saving), WITHOUT calling nextval() and consuming it. Reads the
     * sequence's own last_value/is_called columns directly, which
     * Postgres exposes because a sequence can be queried like a one-row
     * table.
     *
     * This is a preview, not a reservation: if two disbursements were
     * somehow created in the exact window between this preview and the
     * real create() call, the actual assigned number could differ by one.
     * create() is still the only source of truth — it always calls
     * generateVoucherNumber() itself regardless of what was last
     * previewed.
     */
    public function previewNextVoucherNumber(): string
    {
        $row = DB::selectOne(
            "SELECT CASE WHEN is_called THEN last_value + 1 ELSE last_value END AS next_val
             FROM disbursement_voucher_seq"
        );

        return 'DV-'.str_pad((string) $row->next_val, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Manual creation via the Disbursements screen is Accounts Payable
     * only — source_type is forced to 'ap' regardless of what's in $data,
     * so this endpoint can never be used to fabricate a payroll record.
     * Payroll requests are expected to arrive through
     * createPayrollRequest() below, called by the Payroll module.
     *
     * voucher_number is likewise always generated here, never taken from
     * $data — StoreDisbursementRequest no longer even accepts it from the
     * client, so this is the single source of truth for it.
     */
    public function create(array $data, int $userId): Disbursement
    {
        return DB::transaction(function () use ($data, $userId) {
            $ap = AccountsPayable::lockForUpdate()->findOrFail($data['ap_id']);

            // FIX: previously missing entirely. AccountsPayableService::
            // approve() is what posts the bill's accrual journal entry
            // (Dr Expense / Cr Accounts Payable) — before that, there is
            // no liability on the books for a disbursement to settle.
            // Without this check, release() would later post Dr AP
            // Control / Cr Cash for a liability that was never accrued,
            // which can drive the AP control account negative or leave a
            // cash payout with no corresponding accrual behind it.
            if ($ap->approved_by === null) {
                throw ValidationException::withMessages([
                    'ap_id' => "Bill {$ap->invoice_number} must be approved before a disbursement can be created against it.",
                ]);
            }

            $pendingDisbursements = (float) Disbursement::query()
                ->where('ap_id', $ap->id)
                ->whereIn('status', ['Pending', 'Approved'])
                ->lockForUpdate()
                ->sum('amount_paid');
            $availableToPay = max(0, (float) $ap->remaining_balance - $pendingDisbursements);

            if ((float) $data['amount_paid'] > $availableToPay) {
                throw ValidationException::withMessages([
                    'amount_paid' => sprintf(
                        'Payment amount (%.2f) exceeds available payable balance (%.2f). Remaining: %.2f, pending/approved disbursements: %.2f.',
                        (float) $data['amount_paid'],
                        $availableToPay,
                        (float) ($ap->remaining_balance ?? 0),
                        $pendingDisbursements
                    ),
                ]);
            }

            $referenceNumber = !empty($data['reference_number'])
                ? $data['reference_number']
                : self::generateReferenceNumber();

            $disbursement = Disbursement::create([
                ...$data,
                'reference_number' => $referenceNumber,
                'voucher_number' => $this->generateVoucherNumber(),
                'source_type' => 'ap',
                'status' => 'Pending',
                'created_by' => $userId,
            ]);

            AuditLog::create([
                'user_id' => $userId,
                'module' => 'Disbursements',
                'action' => 'create',
                'record_id' => $disbursement->id,
                'activity_description' => "Created disbursement {$disbursement->voucher_number} for {$disbursement->payee}.",
                'new_values' => $disbursement->only(['ap_id', 'payee', 'amount_paid', 'status']),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $disbursement;
        });
    }

    /**
     * Entry point for the (future) Payroll module — a requesting
     * department's payroll run lands here as a Pending disbursement with
     * no linked AP record. No AP balance check applies since there's no
     * payable being settled. Not yet wired to a route; add one
     * (permission-gated to the Payroll module's service account/role, not
     * disbursements.manage) when that integration exists.
     *
     * voucher_number is generated the same way as create() — shares the
     * same sequence/prefix as AP disbursements since they're the same
     * underlying voucher_number column. If payroll vouchers should get a
     * visually distinct prefix (e.g. PR-0001 instead of DV-0001), that's
     * a one-line change here, but nothing in the schema currently
     * distinguishes them beyond source_type.
     */
    public function createPayrollRequest(array $data, int $requestedByUserId): Disbursement
    {
        return DB::transaction(function () use ($data, $requestedByUserId) {
            $disbursement = Disbursement::create([
                ...$data,
                'voucher_number' => $this->generateVoucherNumber(),
                'source_type' => 'payroll',
                'ap_id' => null,
                'status' => 'Pending',
                'created_by' => $requestedByUserId,
            ]);

            AuditLog::create([
                'user_id' => $requestedByUserId,
                'module' => 'Disbursements',
                'action' => 'create',
                'record_id' => $disbursement->id,
                'activity_description' => "Payroll request {$disbursement->voucher_number} submitted for {$disbursement->payee} ({$disbursement->employee_count} employees).",
                'new_values' => $disbursement->only(['payroll_batch_number', 'department_id', 'amount_paid', 'employee_count', 'status']),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $disbursement;
        });
    }

    public function update(Disbursement $disbursement, array $data, int $userId): Disbursement
    {
        if ($disbursement->status !== 'Pending') {
            throw ValidationException::withMessages([
                'status' => 'Only a pending disbursement can be edited.',
            ]);
        }

        if ($disbursement->isPayroll()) {
            throw ValidationException::withMessages([
                'source_type' => 'Payroll requests cannot be edited here — only approved, rejected, or released.',
            ]);
        }
        return DB::transaction(function () use ($disbursement, $data, $userId) {
            $disbursement = Disbursement::lockForUpdate()->findOrFail($disbursement->id);
            $original = $disbursement->only(['payee', 'amount_paid', 'cash_account_id', 'department_id', 'ap_id', 'payment_date', 'payment_method', 'reference_number', 'remarks']);
            $newValues = array_intersect_key($data, $original);

            $apId = $data['ap_id'] ?? $disbursement->ap_id;
            $amountPaid = array_key_exists('amount_paid', $data) ? (float) $data['amount_paid'] : (float) $disbursement->amount_paid;
            if ($apId) {
                $ap = AccountsPayable::lockForUpdate()->findOrFail($apId);
                if ($ap->approved_by === null) {
                    throw ValidationException::withMessages([
                        'ap_id' => "Bill {$ap->invoice_number} must be approved before a disbursement can be created against it.",
                    ]);
                }
                $pendingDisbursements = (float) Disbursement::query()
                    ->where('ap_id', $ap->id)
                    ->whereIn('status', ['Pending', 'Approved'])
                    ->where('id', '!=', $disbursement->id)
                    ->lockForUpdate()
                    ->sum('amount_paid');
                $availableToPay = max(0, (float) $ap->remaining_balance - $pendingDisbursements);
                if ($amountPaid > $availableToPay) {
                    throw ValidationException::withMessages([
                        'amount_paid' => sprintf(
                            'Payment amount (%.2f) exceeds available payable balance (%.2f). Remaining: %.2f, other pending/approved disbursements: %.2f.',
                            $amountPaid,
                            $availableToPay,
                            (float) ($ap->remaining_balance ?? 0),
                            $pendingDisbursements
                        ),
                    ]);
                }
            }

            $disbursement->update($data);

            AuditLog::create([
                'user_id' => $userId,
                'module' => 'Disbursements',
                'action' => 'update',
                'record_id' => $disbursement->id,
                'activity_description' => "Updated disbursement {$disbursement->voucher_number}.",
                'old_values' => $original,
                'new_values' => $disbursement->only(array_keys($newValues)),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $disbursement->fresh();
        });
    }

    /**
     * Authorization step. Does NOT move money yet — release() does that.
     * Splitting these mirrors the two real-world signatures on a check:
     * being authorized to pay vs. the payment actually going out. Applies
     * identically to AP and payroll disbursements.
     */
    public function approve(Disbursement $disbursement, int $approverId): Disbursement
    {
        if ($disbursement->status !== 'Pending') {
            throw ValidationException::withMessages([
                'status' => 'Only a pending disbursement can be approved.',
            ]);
        }

        if ($disbursement->created_by === $approverId) {
            throw ValidationException::withMessages([
                'status' => 'The creator of a disbursement cannot approve their own voucher (separation of duties).',
            ]);
        }

        return DB::transaction(function () use ($disbursement, $approverId) {
            $disbursement->update([
                'status' => 'Approved',
                'approved_by' => $approverId,
                'approved_at' => now(),
            ]);

            AuditLog::create([
                'user_id' => $approverId,
                'module' => 'Disbursements',
                'action' => 'approve',
                'record_id' => $disbursement->id,
                'activity_description' => sprintf(
                    'Approved %s %s for %s (%.2f). Awaiting release.',
                    $disbursement->isPayroll() ? 'payroll disbursement' : 'disbursement',
                    $disbursement->voucher_number,
                    $disbursement->payee,
                    (float) $disbursement->amount_paid
                ),
                'new_values' => ['status' => 'Approved'],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            $this->notifyCreator($disbursement, 'Disbursement approved', sprintf(
                'Your disbursement %s for %s was approved and is awaiting release.',
                $disbursement->voucher_number,
                $disbursement->payee
            ), 'Success');

            return $disbursement->fresh();
        });
    }

    public function reject(Disbursement $disbursement, int $approverId, ?string $reason = null): Disbursement
    {
        if ($disbursement->status !== 'Pending') {
            throw ValidationException::withMessages([
                'status' => 'Only a pending disbursement can be rejected.',
            ]);
        }

        if ($disbursement->created_by === $approverId) {
            throw ValidationException::withMessages([
                'status' => 'The creator of a disbursement cannot reject their own voucher (separation of duties).',
            ]);
        }

        return DB::transaction(function () use ($disbursement, $approverId, $reason) {
            $disbursement->update([
                'status' => 'Rejected',
                'approved_by' => $approverId,
                'approved_at' => now(),
                'remarks' => $reason ?? $disbursement->remarks,
            ]);

            AuditLog::create([
                'user_id' => $approverId,
                'module' => 'Disbursements',
                'action' => 'reject',
                'record_id' => $disbursement->id,
                'activity_description' => $reason
                    ? "Rejected disbursement {$disbursement->voucher_number}. Reason: {$reason}"
                    : "Rejected disbursement {$disbursement->voucher_number}.",
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            $this->notifyCreator($disbursement, 'Disbursement rejected', sprintf(
                'Your disbursement %s for %s was rejected.%s',
                $disbursement->voucher_number,
                $disbursement->payee,
                $reason ? " Reason: {$reason}" : ''
            ), 'Warning');

            return $disbursement->fresh();
        });
    }

    /**
     * The actual payment event. Branches on source_type since AP and
     * payroll settle against different ledgers:
     *  - AP: settles the linked AccountsPayable balance (paid_amount /
     *    remaining_balance / status) and debits the AP control account.
     *  - Payroll: no AccountsPayable record exists, so that side is
     *    skipped entirely; debits a payroll control account instead.
     * Both branches move cash and post a journal entry the same way.
     */
    public function release(Disbursement $disbursement, int $releasedById): Disbursement
    {
        // Everything below runs inside one transaction that starts by locking
        // the disbursement row itself. The status guard used to read the
        // caller-supplied (unlocked) model *before* DB::transaction() opened,
        // while releaseAp() locked only the AP bill and the cash account —
        // never the disbursement. Two concurrent PATCH /disbursements/{id}/release
        // calls therefore both passed the guard and each posted a payment, a
        // cash debit and a journal entry for the same voucher. releaseAp() /
        // releasePayroll() still open their own DB::transaction(); Laravel nests
        // those as savepoints, so this outer lock is held until the outermost
        // commit.
        return DB::transaction(function () use ($disbursement, $releasedById) {
            $locked = Disbursement::lockForUpdate()->findOrFail($disbursement->getKey());

            if ($locked->status !== 'Approved') {
                throw ValidationException::withMessages([
                    'status' => 'Only an approved disbursement can be released.',
                ]);
            }

            if ($locked->created_by === $releasedById) {
                throw ValidationException::withMessages([
                    'status' => 'The creator of a disbursement cannot release their own voucher (separation of duties).',
                ]);
            }

            // AP supplier payments require an uploaded proof-of-payment document OR
            // the linked AP bill's attached invoice document before funds are released.
            // Payroll disbursements are exempt. Re-read from the locked row rather
            // than the stale caller-supplied model so a document removed between
            // the request and this lock cannot slip through.
            $hasProof = (bool) (
                $locked->has_attachment
                || $locked->supportingDocuments()->exists()
                || ($locked->accountsPayable && ($locked->accountsPayable->has_attachment || $locked->accountsPayable->supportingDocuments()->exists()))
            );

            if (! $locked->isPayroll() && ! $hasProof) {
                throw ValidationException::withMessages([
                    'proof' => 'A proof of payment (e.g. bank transfer slip, check voucher scan, or official receipt) '
                        . 'must be attached to this disbursement before it can be released. '
                        . 'Upload the payment document using the Paperclip button, then release.',
                ]);
            }

            $released = $locked->isPayroll()
                ? $this->releasePayroll($locked, $releasedById)
                : $this->releaseAp($locked, $releasedById);

            $this->notifyCreator($released, 'Disbursement released', sprintf(
                '%.2f was released to %s (%s).',
                (float) $released->amount_paid,
                $released->payee,
                $released->voucher_number
            ), 'Success');

            return $released;
        });
    }

    /**
     * IMPORTANT: the AP control account id is still read from
     * config('accounting.accounts.accounts_payable_control') — that's a
     * single global setting, reasonable to configure once. The cash-side
     * account, however, now comes directly off the cash account itself
     * (cash_accounts.chart_of_account_id — see the migration adding it)
     * instead of a config('accounting.accounts.cash_account_map') entry
     * that had to be hand-maintained every time a new cash account was
     * created.
     */
    private function releaseAp(Disbursement $disbursement, int $releasedById): Disbursement
    {
        $apAccountId = config('accounting.accounts.accounts_payable_control');

        if (! $apAccountId || ! ChartOfAccount::where('id', $apAccountId)->exists()) {
            $apAccount = ChartOfAccount::where('account_name', 'Accounts Payable')
                ->orWhere('account_code', '2000')
                ->orWhere('account_type', 'Liability')
                ->first();
            $apAccountId = $apAccount?->id;
        }

        if (! $apAccountId) {
            throw ValidationException::withMessages([
                'config' => 'Chart-of-accounts mapping is not configured. '
                    .'Please ensure an Accounts Payable or Liability account exists in chart_of_accounts.',
            ]);
        }

        $ewtPayableAccountId = $this->resolveEwtPayableAccountId($apAccountId);

        return DB::transaction(function () use ($disbursement, $releasedById, $apAccountId, $ewtPayableAccountId) {
            $ap = AccountsPayable::lockForUpdate()->findOrFail($disbursement->ap_id);
            $cashAccount = CashAccount::lockForUpdate()->findOrFail($disbursement->cash_account_id);

            if (! $cashAccount->chart_of_account_id) {
                $fallbackAccount = ChartOfAccount::where('account_name', 'like', '%Cash%')
                    ->orWhere('account_code', '1010')
                    ->orWhere('account_type', 'Asset')
                    ->first();
                if ($fallbackAccount) {
                    $cashAccount->update(['chart_of_account_id' => $fallbackAccount->id]);
                    $cashAccount->refresh();
                } else {
                    throw ValidationException::withMessages([
                        'cash_account_id' => "Cash account \"{$cashAccount->account_name}\" has no linked chart-of-accounts entry — set one on the cash account before releasing payments from it.",
                    ]);
                }
            }

            $cashAccountChartId = $cashAccount->chart_of_account_id;

            // Expanded Withholding Tax at source: the full bill amount settles
            // the AP liability, but the tax withheld (1% goods / 2% services)
            // is retained from the payout, leaving net_amount to actually exit
            // the cash account. The retained tax accrues as an EWT Payable
            // liability in the journal until it is remitted to the BIR.
            $grossAmount = (float) $disbursement->amount_paid;
            $ewt = $this->resolveEwt($disbursement, $grossAmount);
            $ewtAmount = $ewt['amount'];
            $netAmount = $ewt['net'];

            $newPaid = $ap->paid_amount + $grossAmount;
            $newRemaining = $ap->original_amount - $newPaid;

            if ($newRemaining < 0) {
                throw ValidationException::withMessages([
                    'amount_paid' => 'Releasing this payment would overpay the linked payable.',
                ]);
            }

            // Only the NET amount leaves the cash account — the withheld tax
            // stays in the bank until remitted to the BIR.
            if ($netAmount > $cashAccount->current_balance) {
                throw ValidationException::withMessages([
                    'amount_paid' => 'Releasing this payment would overdraw the selected cash account.',
                ]);
            }

            $ap->update([
                'paid_amount' => $newPaid,
                'remaining_balance' => $newRemaining,
                // A partial release must land on 'Partially Paid', not stay on
                // whatever it was ('Pending' after approve()). Leaving it there
                // made reconcileReleasedDisbursements() treat the bill as
                // unsettled and add this same disbursement's amount_paid a
                // second time on the next GET /disbursements.
                'status' => $newRemaining <= 0 ? 'Paid' : 'Partially Paid',
            ]);

            $cashBalanceBefore = $cashAccount->current_balance;

            $cashAccount->update([
                'current_balance' => $cashAccount->current_balance - $netAmount,
            ]);

            $transactionNo = 'DV-'.$disbursement->voucher_number;
            if (JournalEntry::where('transaction_no', $transactionNo)->exists()) {
                $transactionNo .= '-' . now()->format('YmdHis');
            }

            $journalEntry = JournalEntry::create([
                'transaction_no' => $transactionNo,
                'transaction_date' => now()->toDateString(),
                'description' => "Disbursement {$disbursement->voucher_number} — {$disbursement->payee}",
                'status' => 'Posted',
                'posted_by' => $releasedById,
                'posted_at' => now(),
                'created_by' => $releasedById,
            ]);

            // Debit reduces the AP liability, credit reduces the cash asset —
            // standard payment-of-a-payable double entry. When EWT is
            // withheld at source, the journal splits the credit side:
            // net cash out + creditable tax withheld (EWT Payable liability).
            $lines = [
                [
                    'journal_entry_id' => $journalEntry->id,
                    'account_id' => $apAccountId,
                    'debit' => $grossAmount,
                    'credit' => 0,
                    'reference_type' => 'Disbursement',
                    'reference_id' => $disbursement->id,
                    'remarks' => 'AP settlement',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'journal_entry_id' => $journalEntry->id,
                    'account_id' => $cashAccountChartId,
                    'debit' => 0,
                    'credit' => $netAmount,
                    'reference_type' => 'Disbursement',
                    'reference_id' => $disbursement->id,
                    'remarks' => 'Cash paid out (net of EWT)',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ];

            if ($ewtAmount > 0) {
                $lines[] = [
                    'journal_entry_id' => $journalEntry->id,
                    'account_id' => $ewtPayableAccountId,
                    'debit' => 0,
                    'credit' => $ewtAmount,
                    'reference_type' => 'Disbursement',
                    'reference_id' => $disbursement->id,
                    'remarks' => 'Expanded Withholding Tax withheld ('.$ewt['atc'].' @ '.rtrim(rtrim(number_format($ewt['rate'], 2, '.', ''), '0'), '.').'%)',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            JournalEntryLine::insert($lines);

            $disbursement->update([
                'status' => 'Released',
                'released_date' => now()->toDateString(),
                'released_by' => $releasedById,
                'ewt_rate' => $ewt['rate'],
                'ewt_atc_code' => $ewt['atc'],
                'ewt_amount' => $ewtAmount,
                'net_amount' => $netAmount,
            ]);

            // The single most consequential log entry in this service —
            // real cash left a real account. Captures the full financial
            // picture (amounts, accounts, resulting balances, journal
            // entry reference) directly in the log so this is fully
            // reconstructable later without joining across four tables.
            AuditLog::create([
                'user_id' => $releasedById,
                'module' => 'Disbursements',
                'action' => 'release',
                'record_id' => $disbursement->id,
                'activity_description' => sprintf(
                    'Released disbursement %s: %.2f paid to %s from "%s" (%.2f gross minus %.2f EWT withheld). AP #%d now %.2f remaining%s. Journal entry %s posted.',
                    $disbursement->voucher_number,
                    $netAmount,
                    $disbursement->payee,
                    $cashAccount->account_name,
                    $grossAmount,
                    $ewtAmount,
                    $ap->id,
                    $newRemaining,
                    $newRemaining <= 0 ? ' — PAID IN FULL' : '',
                    $journalEntry->transaction_no
                ),
                'new_values' => [
                    'amount_paid' => (float) $grossAmount,
                    'ewt_rate' => (float) $ewt['rate'],
                    'ewt_atc_code' => $ewt['atc'],
                    'ewt_amount' => (float) $ewtAmount,
                    'net_amount' => (float) $netAmount,
                    'ap_id' => $ap->id,
                    'ap_remaining_balance' => $newRemaining,
                    'cash_account_id' => $cashAccount->id,
                    'cash_balance_before' => (float) $cashBalanceBefore,
                    'cash_balance_after' => (float) $cashAccount->current_balance,
                    'journal_entry_id' => $journalEntry->id,
                    'journal_entry_no' => $journalEntry->transaction_no,
                ],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $disbursement->fresh();
        });
    }

    /**
     * Same shape as releaseAp() but with no AccountsPayable to settle —
     * debits a payroll control account (e.g. "Salaries and Wages Payable")
     * instead of the AP control account, and skips every AP-specific step.
     *
     * Set config('accounting.accounts.payroll_disbursement_control') to
     * the chart-of-accounts id for that account before releasing any
     * payroll disbursement — a single global setting, unlike the cash
     * side below which now comes from the cash account's own
     * chart_of_account_id.
     */
    private function releasePayroll(Disbursement $disbursement, int $releasedById): Disbursement
    {
        $payrollAccountId = config('accounting.accounts.payroll_disbursement_control');

        if (! $payrollAccountId || ! ChartOfAccount::where('id', $payrollAccountId)->exists()) {
            $payrollAccount = ChartOfAccount::where('account_name', 'Accrued Payroll')
                ->orWhere('account_code', '2200')
                ->orWhere('account_type', 'Liability')
                ->first();
            $payrollAccountId = $payrollAccount?->id;
        }

        if (! $payrollAccountId) {
            throw ValidationException::withMessages([
                'config' => 'Chart-of-accounts mapping is not configured. '
                    .'Please ensure an Accrued Payroll or Liability account exists in chart_of_accounts.',
            ]);
        }

        return DB::transaction(function () use ($disbursement, $releasedById, $payrollAccountId) {
            $cashAccount = CashAccount::lockForUpdate()->findOrFail($disbursement->cash_account_id);

            if (! $cashAccount->chart_of_account_id) {
                $fallbackAccount = ChartOfAccount::where('account_name', 'like', '%Cash%')
                    ->orWhere('account_code', '1010')
                    ->orWhere('account_type', 'Asset')
                    ->first();
                if ($fallbackAccount) {
                    $cashAccount->update(['chart_of_account_id' => $fallbackAccount->id]);
                    $cashAccount->refresh();
                } else {
                    throw ValidationException::withMessages([
                        'cash_account_id' => "Cash account \"{$cashAccount->account_name}\" has no linked chart-of-accounts entry — set one on the cash account before releasing payments from it.",
                    ]);
                }
            }

            $cashAccountChartId = $cashAccount->chart_of_account_id;

            if ($disbursement->amount_paid > $cashAccount->current_balance) {
                throw ValidationException::withMessages([
                    'amount_paid' => 'Releasing this payroll payment would overdraw the selected cash account.',
                ]);
            }

            // ── Strict Budget Alignment Guard ────────────────────────────
            // A payroll disbursement CANNOT be released without an approved
            // Active budget for the department. This ensures every single peso
            // disbursed aligns with and is accounted for against an authorized budget.
            $deptName = $disbursement->department?->department_name ?? "Department #{$disbursement->department_id}";
            $paymentDateStr = $disbursement->payment_date ? date('Y-m-d', strtotime((string) $disbursement->payment_date)) : now()->toDateString();

            $budget = null;
            if ($disbursement->department_id) {
                $budget = Budget::where('department_id', $disbursement->department_id)
                    ->where('status', Budget::STATUS_ACTIVE)
                    ->where('start_date', '<=', $paymentDateStr)
                    ->where('end_date', '>=', $paymentDateStr)
                    ->orderByRaw("CASE WHEN budget_type = 'Operational' THEN 0 ELSE 1 END")
                    ->lockForUpdate()
                    ->first()
                    ?? Budget::where('department_id', $disbursement->department_id)
                        ->where('status', Budget::STATUS_ACTIVE)
                        ->orderByRaw("CASE WHEN budget_type = 'Operational' THEN 0 ELSE 1 END")
                        ->lockForUpdate()
                        ->first();
            }

            if (! $budget) {
                throw ValidationException::withMessages([
                    'budget' => "Cannot release payroll disbursement {$disbursement->voucher_number}: No approved Active budget found for {$deptName}. An active budget must be created and approved before payroll funds can be released.",
                ]);
            }

            $cashBalanceBefore = $cashAccount->current_balance;

            $cashAccount->update([
                'current_balance' => $cashAccount->current_balance - $disbursement->amount_paid,
            ]);

            $transactionNo = 'DV-'.$disbursement->voucher_number;
            if (JournalEntry::where('transaction_no', $transactionNo)->exists()) {
                $transactionNo .= '-' . now()->format('YmdHis');
            }

            $journalEntry = JournalEntry::create([
                'transaction_no' => $transactionNo,
                'transaction_date' => now()->toDateString(),
                'description' => "Payroll disbursement {$disbursement->voucher_number} — {$disbursement->payee} ({$deptName})",
                'status' => 'Posted',
                'posted_by' => $releasedById,
                'posted_at' => now(),
                'created_by' => $releasedById,
            ]);

            JournalEntryLine::insert([
                [
                    'journal_entry_id' => $journalEntry->id,
                    'account_id' => $payrollAccountId,
                    'debit' => $disbursement->amount_paid,
                    'credit' => 0,
                    'budget_id' => $budget->id,
                    'department_id' => $budget->department_id,
                    'reference_type' => 'Disbursement',
                    'reference_id' => $disbursement->id,
                    'remarks' => 'Payroll settlement',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'journal_entry_id' => $journalEntry->id,
                    'account_id' => $cashAccountChartId,
                    'debit' => 0,
                    'credit' => $disbursement->amount_paid,
                    'reference_type' => 'Disbursement',
                    'reference_id' => $disbursement->id,
                    'budget_id' => $budget->id,
                    'department_id' => $budget->department_id,
                    'remarks' => 'Cash paid out',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);

            $disbursement->update([
                'status' => 'Released',
                'released_date' => now()->toDateString(),
                'released_by' => $releasedById,
                // Record WHICH budget this payroll run consumed. Without this
                // the link is guesswork, and `budgets.used_amount` can't be
                // explained by any list of transactions. Resolved just above by
                // $budget; persisted here so the utilization ledger can show
                // the real drivers instead of a bare total.
                'budget_id' => $budget->id,
            ]);

            // ── Budget Utilization Deduction ─────────────────────────────
            // Deduct the payroll amount from the locked active budget.
            $newUsed      = Money::add((string) $budget->used_amount, (string) $disbursement->amount_paid, 2);
            $newRemaining = Money::sub((string) $budget->allocated_amount, $newUsed, 2);

            $budget->update([
                'used_amount'      => $newUsed,
                'remaining_amount' => $newRemaining,
            ]);

            $budgetUpdated = true;

            // Warn the budget creator if utilization crossed the threshold
            if ($budget->warning_percentage && $budget->allocated_amount > 0) {
                $usedPct = ((float) $newUsed / (float) $budget->allocated_amount) * 100;
                if ($usedPct >= (float) $budget->warning_percentage && $budget->created_by) {
                    \Illuminate\Support\Facades\Log::info(
                        "Budget {$budget->budget_code} for {$deptName} "
                        . "is now {$usedPct}% utilized after payroll release {$disbursement->voucher_number}."
                    );
                    Notification::create([
                        'user_id' => $budget->created_by,
                        'title'   => 'Budget Utilization Warning',
                        'message' => sprintf(
                            'Budget "%s" (%s) for %s is now %.1f%% utilized after payroll release %s (₱%s). Remaining: ₱%s.',
                            $budget->budget_name,
                            $budget->budget_code,
                            $deptName,
                            $usedPct,
                            $disbursement->voucher_number,
                            number_format((float) $disbursement->amount_paid, 2),
                            number_format((float) $newRemaining, 2)
                        ),
                        'type'    => 'Warning',
                        'is_read' => false,
                    ]);
                }
            }
            // ────────────────────────────────────────────────────────────

            AuditLog::create([
                'user_id' => $releasedById,
                'module' => 'Disbursements',
                'action' => 'release',
                'record_id' => $disbursement->id,
                'activity_description' => sprintf(
                    'Released payroll disbursement %s: %.2f paid to %s from "%s" for %s (%d employees, period %s–%s). Journal entry %s posted.',
                    $disbursement->voucher_number,
                    (float) $disbursement->amount_paid,
                    $disbursement->payee,
                    $cashAccount->account_name,
                    $disbursement->department?->department_name,
                    $disbursement->employee_count,
                    optional($disbursement->pay_period_start)->toDateString(),
                    optional($disbursement->pay_period_end)->toDateString(),
                    $journalEntry->transaction_no
                ),
                'new_values' => [
                    'amount_paid' => (float) $disbursement->amount_paid,
                    'department_id' => $disbursement->department_id,
                    'payroll_batch_number' => $disbursement->payroll_batch_number,
                    'employee_count' => $disbursement->employee_count,
                    'cash_account_id' => $cashAccount->id,
                    'cash_balance_before' => (float) $cashBalanceBefore,
                    'cash_balance_after' => (float) $cashAccount->current_balance,
                    'journal_entry_id' => $journalEntry->id,
                    'journal_entry_no' => $journalEntry->transaction_no,
                    'budget_id' => $budget?->id,
                    'budget_updated' => $budgetUpdated,
                ],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $disbursement->fresh();
        });
    }

    public function attachDocument(Disbursement $disbursement, \Illuminate\Http\UploadedFile $file, int $userId): SupportingDocument
    {
        if ($disbursement->isPayroll()) {
            throw ValidationException::withMessages([
                'source_type' => 'Proof of payment is not attached to payroll requests here.',
            ]);
        }

        if (in_array($disbursement->status, ['Released', 'Rejected', 'Cancelled'], true)) {
            $msg = "Proof of payment cannot be attached to a {$disbursement->status} disbursement.";
            throw ValidationException::create($msg, ['source_type' => $msg]);
        }

        $path = $file->store("disbursement-proofs/{$disbursement->id}", FileStorage::DISK);

        $document = SupportingDocument::create([
            'reference_type' => 'disbursement',
            'reference_id' => $disbursement->id,
            'file_name' => basename($path),
            'original_name' => $file->getClientOriginalName(),
            'storage_path' => $path,
            'mime_type' => $file->getClientMimeType(),
            'file_size' => $file->getSize(),
            'uploaded_by' => $userId,
            'uploaded_at' => now(),
        ]);

        // Keep the denormalized has_attachment column in sync — see the
        // NOTE on Disbursement::supportingDocuments().
        $disbursement->update(['has_attachment' => true]);

        AuditLog::create([
            'user_id' => $userId,
            'module' => 'Disbursements',
            'action' => 'attach_proof',
            'record_id' => $disbursement->id,
            'activity_description' => "Attached proof of payment \"{$file->getClientOriginalName()}\" to {$disbursement->voucher_number}.",
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $document;
    }

    /**
     * Return all proof-of-payment documents uploaded for a disbursement, newest first.
     * Matches AccountsPayableService::getDocumentHistory() and CollectionService::getProofHistory().
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, SupportingDocument>
     */
    public function getProofHistory(Disbursement $disbursement): \Illuminate\Database\Eloquent\Collection
    {
        return SupportingDocument::query()
            ->with('uploader:id,first_name,last_name')
            ->where('reference_type', 'disbursement')
            ->where('reference_id', $disbursement->id)
            ->orderByDesc('uploaded_at')
            ->orderByDesc('id')
            ->get()
            ->map(function (SupportingDocument $doc) {
                $doc->uploaded_by_name = $doc->uploader
                    ? trim("{$doc->uploader->first_name} {$doc->uploader->last_name}")
                    : null;
                $doc->has_file = (bool) $doc->storage_path;
                return $doc;
            });
    }

    public function archive(Disbursement $disbursement, int $userId): Disbursement
    {
        if (! in_array($disbursement->status, ['Released', 'Rejected'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Only completed disbursements (Released or Rejected) can be archived. Pending and approved vouchers must complete the payment workflow.',
            ]);
        }

        $disbursement->deleted_by = $userId;
        $disbursement->save();
        $disbursement->delete();

        AuditLog::create([
            'user_id' => $userId,
            'module' => 'Disbursements',
            'action' => 'archive',
            'record_id' => $disbursement->id,
            'activity_description' => "Archived disbursement {$disbursement->voucher_number}.",
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $disbursement;
    }

    public function restore(Disbursement $disbursement, int $userId): Disbursement
    {
        $disbursement->deleted_by = null;
        $disbursement->restore();

        AuditLog::create([
            'user_id' => $userId,
            'module' => 'Disbursements',
            'action' => 'restore',
            'record_id' => $disbursement->id,
            'activity_description' => "Restored disbursement {$disbursement->voucher_number}.",
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $disbursement->fresh();
    }

    /**
     * Notifies whoever created the disbursement (or payroll request) on
     * approve/reject/release. FIX: `type` was previously hardcoded to
     * 'disbursement' — a module name — but the notifications.type column
     * is a CHECK constraint restricted to severity levels only ('Info',
     * 'Success', 'Warning', 'Error'; see disbursements status-check bug
     * fixed earlier — same category of issue). The frontend's
     * NOTIFICATION_TYPE_META (src/utils/notificationTypes.js) already
     * moved to severity-based keys and explicitly documents that
     * module-specific keys "will never be written by new code" — this
     * brings the backend in line with that, not the other way around.
     * Routing is coarse as a result (all 'Success' notifications link to
     * /transactions/collections, per that file's own note) — a known,
     * already-accepted tradeoff, not something introduced here.
     */
    private function notifyCreator(Disbursement $disbursement, string $title, string $message, string $type = 'Info'): void
    {
        if (! $disbursement->created_by) {
            return;
        }

        Notification::create([
            'user_id' => $disbursement->created_by,
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'is_read' => false,
        ]);
    }

    public static function generateReferenceNumber(): string
    {
        // Serialise concurrent generators — see the note on
        // AccountsReceivableService::generateReferenceNo().
        self::lockReferencePrefix('fms.reference.disbursements');

        $last = Disbursement::withTrashed()
            ->where('reference_number', 'like', 'REF-DIS-%')
            ->orderByDesc('id')
            ->value('reference_number');

        $nextNum = 1;
        if ($last && preg_match('/REF-DIS-(\d+)/i', $last, $matches)) {
            $nextNum = (int) $matches[1] + 1;
        } else {
            $count = Disbursement::withTrashed()->count();
            $nextNum = $count + 1;
        }

        while (Disbursement::withTrashed()->where('reference_number', sprintf('REF-DIS-%03d', $nextNum))->exists()) {
            $nextNum++;
        }

        return sprintf('REF-DIS-%03d', $nextNum);
    }

    /**
     * Compile rich data for Check & Disbursement Voucher generation.
     */
    public function getPrintableVoucher(Disbursement $disbursement): array
    {
        $disbursement->loadMissing([
            'accountsPayable.supplier',
            'accountsPayable.account',
            'department',
            'cashAccount',
            'creator',
            'creator.title',
            'approver',
            'approver.title',
            'releaser',
            'releaser.title',
        ]);

        $ap = $disbursement->accountsPayable;
        $supplier = $ap?->supplier;
        $cashAccount = $disbursement->cashAccount;

        // Fetch actual posted journal entry lines if released
        $accountingEntries = [];
        $journalEntry = JournalEntry::where('transaction_no', 'DV-'.$disbursement->voucher_number)->first();
        if ($journalEntry) {
            $lines = JournalEntryLine::with('account')
                ->where('journal_entry_id', $journalEntry->id)
                ->get();

            foreach ($lines as $line) {
                $accountingEntries[] = [
                    'account_code' => $line->account?->account_code ?? '—',
                    'account_name' => $line->account?->account_name ?? ($line->remarks ?? 'Accounting Entry'),
                    'debit'        => (float) $line->debit,
                    'credit'       => (float) $line->credit,
                    'remarks'      => $line->remarks,
                ];
            }
        }

        // If no journal entry posted yet, project standard balanced double entry
        if (empty($accountingEntries)) {
            $apAccount = $ap?->account ?? ChartOfAccount::where('account_code', '2000')->orWhere('account_name', 'Accounts Payable')->first();
            $cashCoa = $cashAccount?->chart_of_account_id
                ? ChartOfAccount::find($cashAccount->chart_of_account_id)
                : ChartOfAccount::where('account_code', '1001')->orWhere('account_type', 'Asset')->first();

            $accountingEntries[] = [
                'account_code' => $apAccount?->account_code ?? '2000',
                'account_name' => $apAccount?->account_name ?? 'Accounts Payable',
                'debit'        => (float) $disbursement->amount_paid,
                'credit'       => 0,
                'remarks'      => $disbursement->isPayroll() ? 'Payroll clearing' : 'AP settlement',
            ];

            $accountingEntries[] = [
                'account_code' => $cashCoa?->account_code ?? '1001',
                'account_name' => $cashCoa?->account_name ?? ($cashAccount?->account_name ?? 'Cash in Bank'),
                'debit'        => 0,
                'credit'       => (float) $disbursement->amount_paid,
                'remarks'      => 'Cash disbursement',
            ];
        }

        $fmtDate = fn ($d) => $d ? date('Y-m-d', strtotime((string) $d)) : null;

        return [
            'voucher' => [
                'id'                   => $disbursement->id,
                'voucher_number'       => $disbursement->voucher_number,
                'source_type'          => $disbursement->source_type,
                'is_payroll'           => $disbursement->isPayroll(),
                'status'               => $disbursement->status,
                'payment_method'       => $disbursement->payment_method,
                'payment_date'         => $fmtDate($disbursement->payment_date),
                'released_date'        => $fmtDate($disbursement->released_date),
                'amount_paid'          => (float) $disbursement->amount_paid,
                'ewt_rate'             => $disbursement->ewt_rate !== null ? (float) $disbursement->ewt_rate : null,
                'ewt_atc_code'         => $disbursement->ewt_atc_code ?? null,
                'ewt_amount'           => $disbursement->ewt_amount !== null ? (float) $disbursement->ewt_amount : null,
                'net_amount'           => $disbursement->net_amount !== null ? (float) $disbursement->net_amount : null,
                'currency'             => $disbursement->currency ?? 'PHP',
                'reference_number'     => $disbursement->reference_number,
                'remarks'              => $disbursement->remarks,
                'payee'                => $disbursement->payee,
                'payroll_batch_number' => $disbursement->payroll_batch_number,
                'pay_period_start'     => $fmtDate($disbursement->pay_period_start),
                'pay_period_end'       => $fmtDate($disbursement->pay_period_end),
                'employee_count'       => $disbursement->employee_count,
            ],
            'supplier' => $supplier ? [
                'id'             => $supplier->id,
                'supplier_code'  => $supplier->supplier_code,
                'supplier_name'  => $supplier->supplier_name,
                'tin'            => $supplier->tin ?? '000-000-000-000',
                'address'        => $supplier->address ?? '',
                'contact_person' => $supplier->contact_person,
                'contact_number' => $supplier->contact_number,
                'email'          => $supplier->email,
            ] : null,
            'bill' => $ap ? [
                'id'                => $ap->id,
                'invoice_number'    => $ap->invoice_number,
                'invoice_date'      => $fmtDate($ap->invoice_date),
                'due_date'          => $fmtDate($ap->due_date),
                'original_amount'   => (float) $ap->original_amount,
                'paid_amount'       => (float) $ap->paid_amount,
                'remaining_balance' => (float) $ap->remaining_balance,
                'purchase_order_no' => $ap->purchase_order_no,
                'description'       => $ap->description,
            ] : null,
            'cash_account' => $cashAccount ? [
                'id'             => $cashAccount->id,
                'account_name'   => $cashAccount->account_name,
                'bank_name'      => $cashAccount->bank_name,
                'account_number' => $cashAccount->account_number,
                'account_type'   => $cashAccount->account_type,
            ] : null,
            'department' => $disbursement->department ? [
                'id'              => $disbursement->department->id,
                'department_name' => $disbursement->department->department_name,
            ] : null,
            'signatories' => [
                'prepared_by' => trim(($disbursement->creator?->first_name ?? '').' '.($disbursement->creator?->last_name ?? '')) ?: 'Finance Staff',
                'prepared_by_position' => $disbursement->creator?->title?->name,
                'prepared_at' => $fmtDate($disbursement->created_at),
                'verified_by_position' => 'Finance Manager',
                'approved_by' => trim(($disbursement->approver?->first_name ?? '').' '.($disbursement->approver?->last_name ?? '')) ?: ($disbursement->status !== 'Pending' ? 'Finance Officer' : null),
                'approved_by_position' => $disbursement->approver?->title?->name,
                'approved_at' => $fmtDate($disbursement->approved_at),
                'released_by' => trim(($disbursement->releaser?->first_name ?? '').' '.($disbursement->releaser?->last_name ?? '')) ?: ($disbursement->status === 'Released' ? 'Disbursing Cashier' : null),
                'released_by_position' => $disbursement->releaser?->title?->name,
                'released_at' => $fmtDate($disbursement->released_date),
            ],
            'accounting_entries' => $accountingEntries,
        ];
    }

    /**
     * Determine the Expanded Withholding Tax (EWT) to retain at source when
     * an AP supplier disbursement is released.
     *
     * Rate source, in priority order:
     *   1. The supplier's master-data default_withholding_type — Goods = 1%
     *      (ATC WC100), Services = 2% (ATC WC157). This is the accurate,
     *      configured source (Suppliers page).
     *   2. While that is null, the existing remarks/payee heuristic
     *      (goods -> 1%, otherwise services 2%), keeping behavior identical
     *      to the BIR 2307 certificate's previous guessed ATC.
     *
     * Payroll disbursements are exempt from EWT — employee compensation
     * withholding belongs to the HR/payroll subsystem, not expanded
     * withholding on purchases.
     *
     * @return array{rate: float, atc: ?string, amount: float, net: float}
     */
    public function resolveEwt(Disbursement $disbursement, float $grossAmount): array
    {
        if ($disbursement->isPayroll() || $grossAmount <= 0) {
            return ['rate' => 0.0, 'atc' => null, 'amount' => 0.0, 'net' => $grossAmount];
        }

        $disbursement->loadMissing('accountsPayable.supplier');
        $supplierType = strtolower((string) ($disbursement->accountsPayable?->supplier?->default_withholding_type ?? ''));

        if ($supplierType === 'goods') {
            $rate = 1.0;
            $atc = 'WC100';
        } elseif ($supplierType === 'services') {
            $rate = 2.0;
            $atc = 'WC157';
        } else {
            $text = strtolower(($disbursement->remarks ?? '').' '.($disbursement->payee ?? ''));
            if (str_contains($text, 'goods') || str_contains($text, 'supply') || str_contains($text, 'item')) {
                $rate = 1.0;
                $atc = 'WC100';
            } else {
                $rate = 2.0;
                $atc = 'WC157';
            }
        }

        $amount = round($grossAmount * ($rate / 100), 2);
        $net = round($grossAmount - $amount, 2);

        return ['rate' => $rate, 'atc' => $atc, 'amount' => $amount, 'net' => $net];
    }

    /**
     * Resolve the chart-of-accounts entry for the Expanded Withholding Tax
     * Payable liability — credited when EWT is withheld at source and
     * debited when the tax is remitted to the BIR. Resolution order mirrors
     * the other control accounts:
     *   1. config('accounting.accounts.ewt_payable_control')
     *   2. a Liability account whose name hints withholding/EWT (or code 2030)
     *   3. the first Liability account other than the AP control itself
     *   4. a clear configuration error.
     */
    private function resolveEwtPayableAccountId(int $apAccountId): int
    {
        $configured = config('accounting.accounts.ewt_payable_control');

        if ($configured && ChartOfAccount::where('id', $configured)->exists()) {
            return (int) $configured;
        }

        $account = ChartOfAccount::where('account_name', 'like', '%Withholding%')
            ->orWhere('account_name', 'like', '%EWT%')
            ->orWhere('account_code', '2030')
            ->first();

        if (! $account) {
            $account = ChartOfAccount::where('account_type', 'Liability')
                ->where('id', '!=', $apAccountId)
                ->first();
        }

        if (! $account) {
            throw ValidationException::withMessages([
                'config' => 'Chart-of-accounts mapping is not configured for EWT. '
                    .'Please create an "Expanded Withholding Tax Payable" Liability account in chart_of_accounts (or set ACCOUNTING_EWT_PAYABLE_CONTROL_ID).',
            ]);
        }

        return (int) $account->id;
    }

    /**
     * Compile official BIR Form 2307 (Certificate of Creditable Tax Withheld at Source) data.
     */
    public function getBir2307Data(Disbursement $disbursement): array
    {
        $disbursement->loadMissing(['accountsPayable.supplier']);
        $supplier = $disbursement->accountsPayable?->supplier;

        // Payor (withholding agent = the company itself) comes from the
        // configurable Settings registry — never a hardcoded TIN. The payee
        // TIN is the master-data supplier TIN; when a supplier has none the
        // certificate leaves the field blank (nothing fake printed), and the
        // operator can still type the correct TIN in the print preview.
        $setting = \App\Models\Setting::current();

        // Released disbursements carry the exact numbers retained at release
        // time (ewt_rate/ewt_atc_code/ewt_amount/net_amount). Pre-release or
        // legacy rows fall back to the same resolver used at release, so the
        // certificate always agrees with the cash actually paid out.
        if ($disbursement->ewt_amount !== null && $disbursement->net_amount !== null) {
            $grossAmount = (float) $disbursement->amount_paid;
            $ewt = [
                'rate' => (float) $disbursement->ewt_rate,
                'atc' => $disbursement->ewt_atc_code,
                'amount' => (float) $disbursement->ewt_amount,
                'net' => (float) $disbursement->net_amount,
            ];
        } else {
            $grossAmount = (float) $disbursement->amount_paid;
            $ewt = $this->resolveEwt($disbursement, $grossAmount);
        }

        $taxWithheld = $ewt['amount'];
        $netAmount = $ewt['net'];
        $defaultAtcCode = $ewt['atc'] ?? 'WC157';

        $paymentDate = $disbursement->payment_date ? \Carbon\Carbon::parse($disbursement->payment_date) : now();
        $quarter = (int) ceil($paymentDate->month / 3);
        $quarterMonths = [
            1 => ['January', 'February', 'March', '01-01', '03-31'],
            2 => ['April', 'May', 'June', '04-01', '06-30'],
            3 => ['July', 'August', 'September', '07-01', '09-30'],
            4 => ['October', 'November', 'December', '10-01', '12-31'],
        ][$quarter];

        $monthInQuarter = ($paymentDate->month - 1) % 3 + 1;

        $atcCodes = [
            [
                'code' => 'WC157',
                'rate' => 2.0,
                'description' => 'Payments to contractors & sub-contractors / Purchase of Services',
                'nature' => 'Services',
            ],
            [
                'code' => 'WC100',
                'rate' => 1.0,
                'description' => 'Payments made by top withholding agents to regular suppliers of goods',
                'nature' => 'Goods',
            ],
            [
                'code' => 'WC158',
                'rate' => 5.0,
                'description' => 'Rental of real or personal properties',
                'nature' => 'Rent',
            ],
            [
                'code' => 'WC010',
                'rate' => 10.0,
                'description' => 'Professional fees paid to corporate / professional entities',
                'nature' => 'Professional Fees',
            ],
            [
                'code' => 'WI010',
                'rate' => 5.0,
                'description' => 'Professional fees paid to individuals (below statutory threshold)',
                'nature' => 'Professional Fees (Individual)',
            ],
        ];

        return [
            'certificate_no' => '2307-'.($disbursement->voucher_number ?: ('DV-'.$disbursement->id)),
            'period' => [
                'from' => $paymentDate->format('Y').'-'.$quarterMonths[3],
                'to' => $paymentDate->format('Y').'-'.$quarterMonths[4],
                'quarter' => "Q{$quarter}",
                'year' => (int) $paymentDate->format('Y'),
                'month_index_in_quarter' => $monthInQuarter,
            ],
            'payor' => [
                'tin' => $setting->company_tin,
                'registered_name' => $setting->company_name ?: 'Financial Management System Inc.',
                'address' => $setting->company_address ?: '100 Ayala Avenue, Makati City, Metro Manila',
                'zip_code' => '1226',
            ],
            'payee' => [
                'tin' => $supplier?->tin,
                'registered_name' => $disbursement->payee,
                'address' => $supplier?->address ?: 'Philippines',
                'zip_code' => '1000',
            ],
            'atc_codes' => $atcCodes,
            'default_atc' => $defaultAtcCode,
            'computation' => [
                'gross_amount' => $grossAmount,
                'tax_rate' => (float) $ewt['rate'],
                'tax_withheld' => $taxWithheld,
                'net_amount' => $netAmount,
            ],
        ];
    }
}