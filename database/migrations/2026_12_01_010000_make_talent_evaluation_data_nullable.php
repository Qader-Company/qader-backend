<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RATING_COLUMNS = [
        'technical_skills_rating',
        'communication_skills_rating',
        'problem_solving_rating',
        'soft_skills_rating',
    ];

    public function up(): void
    {
        Schema::table('talent_evaluations', function (Blueprint $table): void {
            foreach (self::RATING_COLUMNS as $column) {
                $table->unsignedTinyInteger($column)->nullable()->change();
            }
        });

        Schema::table('interview_evaluations', function (Blueprint $table): void {
            foreach (self::RATING_COLUMNS as $column) {
                $table->unsignedTinyInteger($column)->nullable()->change();
            }

            $table->text('final_feedback')->nullable()->change();
        });
    }

    public function down(): void
    {
        foreach (self::RATING_COLUMNS as $column) {
            DB::table('talent_evaluations')->whereNull($column)->update([$column => 1]);
            DB::table('interview_evaluations')->whereNull($column)->update([$column => 1]);
        }
        DB::table('interview_evaluations')->whereNull('final_feedback')->update(['final_feedback' => '']);

        Schema::table('talent_evaluations', function (Blueprint $table): void {
            foreach (self::RATING_COLUMNS as $column) {
                $table->unsignedTinyInteger($column)->nullable(false)->change();
            }
        });

        Schema::table('interview_evaluations', function (Blueprint $table): void {
            foreach (self::RATING_COLUMNS as $column) {
                $table->unsignedTinyInteger($column)->nullable(false)->change();
            }

            $table->text('final_feedback')->nullable(false)->change();
        });
    }
};
