<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->string('balance_currency', 8)->default('CNY')->after('balance');
            $table->timestamp('balance_expires_at')->nullable()->after('balance_currency');
            $table->timestamp('balance_updated_at')->nullable()->after('balance_expires_at');
            $table->timestamp('balance_alert_at')->nullable()->after('balance_updated_at');
            $table->string('balance_alert_type', 32)->nullable()->after('balance_alert_at');
        });
    }

    public function down(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->dropColumn([
                'balance_currency',
                'balance_expires_at',
                'balance_updated_at',
                'balance_alert_at',
                'balance_alert_type',
            ]);
        });
    }
};
