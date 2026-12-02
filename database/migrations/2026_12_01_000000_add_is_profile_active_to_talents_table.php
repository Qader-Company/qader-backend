<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('talents', function (Blueprint $table): void {
            $table->boolean('is_profile_active')->default(true)->after('offer_no_response_count');
        });
    }

    public function down(): void
    {
        Schema::table('talents', function (Blueprint $table): void {
            $table->dropColumn('is_profile_active');
        });
    }
};
