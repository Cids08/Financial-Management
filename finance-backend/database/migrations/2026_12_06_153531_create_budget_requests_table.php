<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained('departments');
            $table->string('request_code', 50)->unique();
            $table->string('request_type', 30); // Budget Plan | Emergency Budget
            $table->unsignedSmallInteger('fiscal_year');
            $table->decimal('requested_amount', 15, 2);
            $table->string('purpose', 500)->nullable();
            $table->text('remarks')->nullable();
            $table->string('status', 30)->default('Submitted'); // Submitted|Under Review|Approved|Returned|Rejected
            $table->string('source', 30)->default('internal'); // internal|external_sync
            $table->string('external_ref', 100)->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignId('approved_budget_id')->nullable()->constrained('budgets')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'fiscal_year']);
            $table->index(['department_id', 'fiscal_year']);
            $table->unique(['source', 'external_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_requests');
    }
};
