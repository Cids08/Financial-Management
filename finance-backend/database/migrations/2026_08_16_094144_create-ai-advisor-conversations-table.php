<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conn = config('database_domains.ai', config('database.default'));
        $crossDb = $conn !== config('database_domains.financial', config('database.default'));

        Schema::connection($conn)->create('ai_advisor_conversations', function (Blueprint $table) use ($crossDb) {
            $table->id();
            if ($crossDb) {
                $table->unsignedBigInteger('user_id')->index();
            } else {
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            }
            $table->string('title')->nullable();
            $table->text('summary')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection(config('database_domains.ai', config('database.default')))->dropIfExists('ai_advisor_conversations');
    }
};