<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('card_theme', 20)->default('white')->after('sort');
            $table->string('card_effect', 20)->default('none')->after('card_theme');
        });

        // 默认四档的外观：Lite 白、Pro 蓝、Plus 金+流沙、Max 红+流沙。
        DB::table('plans')->where('code', 'lite')->update(['card_theme' => 'white', 'card_effect' => 'none']);
        DB::table('plans')->where('code', 'pro')->update(['card_theme' => 'blue', 'card_effect' => 'none']);
        DB::table('plans')->where('code', 'plus')->update(['card_theme' => 'gold', 'card_effect' => 'sand']);
        DB::table('plans')->where('code', 'max')->update(['card_theme' => 'red', 'card_effect' => 'sand']);

        // 只替换默认品牌名，管理员自定义过的站点名称保持不动。
        if (Schema::hasTable('settings')) {
            DB::table('settings')
                ->where('key', 'site_name')
                ->whereIn('value', ['ZZ 中转站', 'ZZ Relay'])
                ->update(['value' => 'ZZ 中转站']);

            DB::table('settings')
                ->where('key', 'payment_shop_name')
                ->where('value', 'ZZ 中转站充值')
                ->update(['value' => 'ZZ 中转站充值']);
        }
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['card_theme', 'card_effect']);
        });
    }
};
