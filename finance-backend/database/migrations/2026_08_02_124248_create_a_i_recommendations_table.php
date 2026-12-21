<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $conn = config('database_domains.ai', config('database.default'));
        $crossDb = $conn !== config('database_domains.financial', config('database.default'));
        $crossForecastDb = $conn !== config('database_domains.forecasting', config('database.default'));

        Schema::connection($conn)->create('ai_recommendations', function (Blueprint $table) use ($crossDb, $crossForecastDb) {

            $table->id();

            if ($crossForecastDb) {
                $table->unsignedBigInteger('forecast_id')->index();
            } else {
                $table->foreignId('forecast_id')->constrained('financial_forecasts')->cascadeOnDelete();
            }

            $table->enum('category', ['Revenue', 'Expense', 'Cash Flow', 'Budget']);
            $table->enum('priority', ['Low', 'Medium', 'High', 'Critical']);
            $table->text('summary');
            $table->longText('recommendation');

            $table->decimal('confidence_score', 5, 2);
            $table->decimal('estimated_impact', 15, 2)->nullable();

            if ($crossDb) {
                $table->unsignedBigInteger('generated_by')->nullable()->index();
                $table->unsignedBigInteger('updated_by')->nullable()->index();
                $table->unsignedBigInteger('deleted_by')->nullable()->index();
            } else {
                $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            }

            $table->timestamp('generated_at');
            $table->timestamps();
            $table->softDeletes();

            $table->index('category');
            $table->index('priority');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection(config('database_domains.ai', config('database.default')))->dropIfExists('ai_recommendations');
    }
};