<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('talent_applications', function (Blueprint $table): void {
            $table->boolean('quiz_required')->default(false);
        });

        Schema::create('talent_quiz_questions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_title_id')->constrained()->restrictOnDelete();
            $table->string('type', 24);
            $table->text('prompt');
            $table->json('options')->nullable();
            $table->unsignedSmallInteger('correct_option_index')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['job_title_id', 'is_active']);
        });

        Schema::create('talent_application_quiz_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->unique()->constrained('talent_applications')->cascadeOnDelete();
            $table->json('questions');
            $table->json('answers');
            $table->timestamp('started_at');
            $table->timestamp('expires_at');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['submitted_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('talent_application_quiz_attempts');
        Schema::dropIfExists('talent_quiz_questions');

        Schema::table('talent_applications', function (Blueprint $table): void {
            $table->dropColumn('quiz_required');
        });
    }
};
