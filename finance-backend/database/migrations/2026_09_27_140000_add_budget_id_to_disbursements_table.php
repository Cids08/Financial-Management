<?php

use App\Models\Budget;
use App\Models\Disbursement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Makes budget utilization traceable.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $conn = config('database_domains.financial', config('database.default'));

        if (!Schema::connection($conn)->hasColumn('disbursements', 'budget_id')) {
            Schema::connection($conn)->table('disbursements', function (Blueprint $table) {
                $table->foreignId('budget_id')
                    ->nullable()
                    ->after('department_id')
                    ->constrained()
                    ->nullOnDelete();
            });
        }

        $this->backfill($conn);
    }

    private function backfill(string $conn): void
    {
        Disbursement::on($conn)->withTrashed()
            ->where('source_type', 'payroll')
            ->where('status', 'Released')
            ->whereNotNull('department_id')
            ->whereNull('budget_id')
            ->chunkById(200, function ($rows) use ($conn) {
                foreach ($rows as $disbursement) {
                    $budget = $this->resolveBudgetFor($disbursement, $conn);
                    if ($budget) {
                        $disbursement->forceFill(['budget_id' => $budget->id])->saveQuietly();
                    }
                }
            });
    }

    private function resolveBudgetFor(Disbursement $disbursement, string $conn): ?Budget
    {
        $paymentDate = $disbursement->payment_date
            ? $disbursement->payment_date->toDateString()
            : now()->toDateString();

        $base = fn () => Budget::on($conn)->where('department_id', $disbursement->department_id)
            ->where('status', Budget::STATUS_ACTIVE)
            ->orderByRaw("CASE WHEN budget_type = 'Operational' THEN 0 ELSE 1 END")
            ->orderBy('id');

        $inPeriod = $base()
            ->where('start_date', '<=', $paymentDate)
            ->where('end_date', '>=', $paymentDate)
            ->first();

        return $inPeriod ?: $base()->first();
    }

    public function down(): void
    {
        $conn = config('database_domains.financial', config('database.default'));
        if (Schema::connection($conn)->hasColumn('disbursements', 'budget_id')) {
            Schema::connection($conn)->table('disbursements', function (Blueprint $table) {
                $table->dropConstrainedForeignId('budget_id');
            });
        }
    }
};
