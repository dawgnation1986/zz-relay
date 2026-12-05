<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings')) {
            DB::table('settings')
                ->where('value', 'like', '%奇点%')
                ->update(['value' => DB::raw("replace(value, '奇点', '额度')")]);
        }

        if (Schema::hasTable('point_transactions')) {
            DB::table('point_transactions')
                ->where('remark', 'like', '%奇点%')
                ->update(['remark' => DB::raw("replace(remark, '奇点', '额度')")]);
        }
    }

    public function down(): void
    {
        // 文案归一化不需要回滚，避免把用户可见文案改回旧称呼。
    }
};
