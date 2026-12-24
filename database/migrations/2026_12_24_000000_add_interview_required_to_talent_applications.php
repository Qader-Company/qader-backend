<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('talent_applications', function (Blueprint $table): void {
            $table->boolean('interview_required')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('talent_applications', function (Blueprint $table): void {
            $table->dropColumn('interview_required');
        });
    }
};
