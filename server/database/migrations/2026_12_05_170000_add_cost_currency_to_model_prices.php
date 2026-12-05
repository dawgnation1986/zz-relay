<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_prices', function (Blueprint $table) {
            // 旧字段固定标注“美元 / 100 万 tokens”，历史行必须按 USD 解释，避免成本被低估。
            $table->string('cost_currency', 8)->default('USD')->after('cost_completion_per_m');
        });
    }

    public function down(): void
    {
        Schema::table('model_prices', function (Blueprint $table) {
            $table->dropColumn('cost_currency');
        });
    }
};
