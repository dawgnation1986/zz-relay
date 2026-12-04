<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_orders', function (Blueprint $table) {
            $table->string('currency', 8)->default('CNY')->after('amount');
            $table->decimal('pay_amount', 10, 2)->nullable()->after('currency');
            $table->decimal('exchange_rate', 12, 6)->default(1)->after('pay_amount');
        });

        DB::table('payment_orders')->whereNull('pay_amount')->update([
            'pay_amount' => DB::raw('amount'),
            'currency' => 'CNY',
            'exchange_rate' => 1,
        ]);
    }

    public function down(): void
    {
        Schema::table('payment_orders', function (Blueprint $table) {
            $table->dropColumn(['currency', 'pay_amount', 'exchange_rate']);
        });
    }
};
