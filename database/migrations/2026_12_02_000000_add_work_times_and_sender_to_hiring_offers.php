<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hiring_offers', function (Blueprint $table): void {
            $table->time('work_start_time')->nullable()->after('work_end_day');
            $table->time('work_end_time')->nullable()->after('work_start_time');
            $table->foreignId('sent_by_admin_id')->nullable()->after('proposed_by')
                ->constrained('admins')->nullOnDelete();
        });

        DB::table('hiring_offers')
            ->join('hiring_request_items', 'hiring_request_items.id', '=', 'hiring_offers.request_item_id')
            ->leftJoin('contract_types', 'contract_types.id', '=', 'hiring_request_items.contract_type_id')
            ->leftJoin('hiring_requests', 'hiring_requests.id', '=', 'hiring_request_items.hiring_request_id')
            ->select([
                'hiring_offers.id',
                'hiring_offers.sent_at',
                'contract_types.work_start_time',
                'contract_types.work_end_time',
                'hiring_requests.assigned_admin_id',
            ])
            ->orderBy('hiring_offers.id')
            ->chunkById(200, function ($offers): void {
                foreach ($offers as $offer) {
                    DB::table('hiring_offers')->where('id', $offer->id)->update([
                        'work_start_time' => $offer->work_start_time,
                        'work_end_time' => $offer->work_end_time,
                        'sent_by_admin_id' => $offer->sent_at === null ? null : $offer->assigned_admin_id,
                    ]);
                }
            }, 'hiring_offers.id', 'id');
    }

    public function down(): void
    {
        Schema::table('hiring_offers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sent_by_admin_id');
            $table->dropColumn(['work_start_time', 'work_end_time']);
        });
    }
};
