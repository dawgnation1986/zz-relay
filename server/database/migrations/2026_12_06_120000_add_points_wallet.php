<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'points')) {
                $table->unsignedBigInteger('points')->default(0)->after('quota');
            }
            if (! Schema::hasColumn('users', 'points_used')) {
                $table->unsignedBigInteger('points_used')->default(0)->after('used_quota');
            }
        });

        Schema::table('relay_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('relay_logs', 'points_charged')) {
                $table->unsignedBigInteger('points_charged')->default(0)->after('quota_charged');
            }
        });

        Schema::table('payment_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('payment_orders', 'points_amount')) {
                $table->unsignedBigInteger('points_amount')->default(0)->after('quota');
            }
        });

        Schema::table('redemption_codes', function (Blueprint $table) {
            if (! Schema::hasColumn('redemption_codes', 'reward_type')) {
                $table->string('reward_type', 16)->default('balance')->after('quota');
            }
        });

        if (! Schema::hasTable('point_transactions')) {
            Schema::create('point_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->index();
                $table->string('type', 24)->default('admin');
                $table->bigInteger('amount');
                $table->unsignedBigInteger('balance_after')->default(0);
                $table->string('remark', 120)->nullable();
                $table->unsignedBigInteger('operator_id')->nullable();
                $table->timestamps();
            });
        }

        // 旧的 token/quota 两种优先级统一归入“余额优先”，奇点优先级由用户另行选择。
        DB::table('users')->whereIn('billing_priority', ['token', 'quota'])->update(['billing_priority' => 'balance']);
        DB::table('users')->whereNull('billing_priority')->update(['billing_priority' => 'balance']);
    }

    public function down(): void
    {
        Schema::dropIfExists('point_transactions');

        Schema::table('redemption_codes', function (Blueprint $table) {
            if (Schema::hasColumn('redemption_codes', 'reward_type')) {
                $table->dropColumn('reward_type');
            }
        });

        Schema::table('payment_orders', function (Blueprint $table) {
            if (Schema::hasColumn('payment_orders', 'points_amount')) {
                $table->dropColumn('points_amount');
            }
        });

        Schema::table('relay_logs', function (Blueprint $table) {
            if (Schema::hasColumn('relay_logs', 'points_charged')) {
                $table->dropColumn('points_charged');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'points')) {
                $table->dropColumn('points');
            }
            if (Schema::hasColumn('users', 'points_used')) {
                $table->dropColumn('points_used');
            }
        });
    }
};
