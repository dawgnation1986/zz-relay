<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'billing_order')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('billing_order', 32)->default('plan,balance,points');
            });
        }

        // 旧版只有“余额优先 / 额度优先”两种预设。迁移成完整顺序，
        // 之后用户可以自由拖动套餐余额、账户余额、额度三项。
        DB::table('users')->where('billing_priority', 'points')->update([
            'billing_order' => 'points,plan,balance',
        ]);
        DB::table('users')->where('billing_priority', '<>', 'points')->orWhereNull('billing_priority')->update([
            'billing_order' => 'plan,balance,points',
        ]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'billing_order')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('billing_order');
            });
        }
    }
};
