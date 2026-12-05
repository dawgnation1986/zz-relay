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
            $table->string('billing_priority', 10)->default('token')->after('quota');
            $table->unsignedBigInteger('token_used')->default(0)->after('used_quota');
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedBigInteger('token_quota')->default(0)->after('quota');
        });

        Schema::table('user_subscriptions', function (Blueprint $table) {
            $table->string('status', 20)->default('active')->after('plan_name');
            $table->unsignedBigInteger('token_quota')->default(0)->after('quota');
            $table->unsignedBigInteger('token_used')->default(0)->after('token_quota');
            $table->unsignedBigInteger('previous_subscription_id')->nullable()->after('payment_order_id');
            $table->timestamp('superseded_at')->nullable()->after('reminded_at');
        });

        Schema::table('payment_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('token_quota')->default(0)->after('quota');
            $table->string('change_type', 20)->default('new')->after('order_type');
            $table->decimal('credit_cny', 10, 2)->default(0)->after('pay_amount');
        });

        Schema::table('relay_logs', function (Blueprint $table) {
            $table->unsignedInteger('context_tokens')->default(0)->after('prompt_tokens');
            $table->unsignedInteger('cached_tokens')->default(0)->after('context_tokens');
            $table->unsignedInteger('cache_creation_tokens')->default(0)->after('cached_tokens');
            $table->unsignedBigInteger('token_quota')->default(0)->after('quota');
            $table->string('billing_source', 10)->default('quota')->after('token_quota');
        });

        Schema::create('token_grants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('subscription_id')->nullable()->index();
            $table->string('source', 20)->default('plan');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('amount')->default(0);
            $table->unsignedBigInteger('remaining')->default(0);
            $table->timestamp('starts_at')->nullable()->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        // 旧套餐的 quota 本质上是额度，不是 Token。迁移后统一变成 Token 套餐；
        // 历史订阅保留当时的数值用于展示，不补发 Token，避免重复赠送。
        DB::table('plans')->update([
            'token_quota' => DB::raw('quota'),
            'quota' => 0,
        ]);
        DB::table('user_subscriptions')->update([
            'token_quota' => DB::raw('quota'),
        ]);
        DB::table('relay_logs')->update([
            'context_tokens' => DB::raw('prompt_tokens'),
        ]);

        foreach (DB::table('plans')->get() as $plan) {
            $features = json_decode((string) $plan->features, true);
            if (! is_array($features)) {
                continue;
            }

            $features = array_map(
                fn ($feature) => is_string($feature)
                    ? str_replace(['余额', '额度'], 'Token', $feature)
                    : $feature,
                $features
            );

            DB::table('plans')->where('id', $plan->id)->update([
                'features' => json_encode(array_values($features), JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('token_grants');

        Schema::table('relay_logs', function (Blueprint $table) {
            $table->dropColumn(['context_tokens', 'cached_tokens', 'cache_creation_tokens', 'token_quota', 'billing_source']);
        });

        Schema::table('payment_orders', function (Blueprint $table) {
            $table->dropColumn(['token_quota', 'change_type', 'credit_cny']);
        });

        Schema::table('user_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['status', 'token_quota', 'token_used', 'previous_subscription_id', 'superseded_at']);
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('token_quota');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['billing_priority', 'token_used']);
        });
    }
};
