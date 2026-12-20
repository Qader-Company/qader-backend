<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hiring_request_items', function (Blueprint $table): void {
            $table->string('talent_decision', 16)->nullable()->after('client_decided_at');
            $table->text('talent_decision_reason')->nullable()->after('talent_decision');
            $table->timestamp('talent_decided_at')->nullable()->after('talent_decision_reason');
        });
    }

    public function down(): void
    {
        Schema::table('hiring_request_items', function (Blueprint $table): void {
            $table->dropColumn([
                'talent_decision',
                'talent_decision_reason',
                'talent_decided_at',
            ]);
        });
    }
};
