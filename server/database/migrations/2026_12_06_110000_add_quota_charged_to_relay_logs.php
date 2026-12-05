<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relay_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('quota_charged')->default(0)->after('quota');
        });

        // 历史日志都走单钱包；旧的 token 扣费记录没有单独字段，保持 0。
        DB::table('relay_logs')->where('billing_source', 'quota')->update([
            'quota_charged' => DB::raw('quota'),
        ]);
    }

    public function down(): void
    {
        Schema::table('relay_logs', function (Blueprint $table) {
            $table->dropColumn('quota_charged');
        });
    }
};
