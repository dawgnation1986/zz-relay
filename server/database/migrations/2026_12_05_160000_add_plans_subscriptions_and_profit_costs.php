<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 60);
            $table->string('description', 255)->nullable();
            $table->decimal('price_cny', 10, 2)->default(0);
            $table->bigInteger('quota')->default(0);
            $table->unsignedInteger('duration_days')->default(30);
            $table->text('features')->nullable();
            $table->boolean('status')->default(true);
            $table->integer('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('user_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->unsignedBigInteger('plan_id')->nullable()->index();
            $table->string('plan_name', 60);
            $table->decimal('price_cny', 10, 2)->default(0);
            $table->bigInteger('quota')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->unsignedBigInteger('payment_order_id')->nullable()->index();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
        });

        Schema::table('payment_orders', function (Blueprint $table) {
            $table->string('order_type', 20)->default('recharge')->index();
            $table->unsignedBigInteger('plan_id')->nullable()->index();
            $table->string('plan_name', 60)->nullable();
            $table->unsignedInteger('subscription_days')->nullable();
        });

        Schema::table('model_prices', function (Blueprint $table) {
            $table->decimal('cost_prompt_per_m', 12, 4)->default(0);
            $table->decimal('cost_completion_per_m', 12, 4)->default(0);
        });

        $now = now();
        $plans = [
            [
                'code' => 'lite',
                'name' => 'Lite',
                'description' => '轻度体验，适合个人测试与低频使用',
                'price_cny' => 19,
                'quota' => 1500000,
                'duration_days' => 30,
                'features' => json_encode(['每月 150 万额度', '全部已启用模型', '标准并发与速率限制'], JSON_UNESCAPED_UNICODE),
                'status' => true,
                'sort' => 1,
            ],
            [
                'code' => 'pro',
                'name' => 'Pro',
                'description' => '日常开发，适合稳定个人使用',
                'price_cny' => 49,
                'quota' => 4000000,
                'duration_days' => 30,
                'features' => json_encode(['每月 400 万额度', '全部已启用模型', '更高并发配额'], JSON_UNESCAPED_UNICODE),
                'status' => true,
                'sort' => 2,
            ],
            [
                'code' => 'plus',
                'name' => 'Plus',
                'description' => '高频使用，适合小团队或重度个人',
                'price_cny' => 99,
                'quota' => 9000000,
                'duration_days' => 30,
                'features' => json_encode(['每月 900 万额度', '全部已启用模型', '优先渠道与更高并发'], JSON_UNESCAPED_UNICODE),
                'status' => true,
                'sort' => 3,
            ],
            [
                'code' => 'max',
                'name' => 'Max',
                'description' => '重度使用，适合团队与持续调用',
                'price_cny' => 199,
                'quota' => 20000000,
                'duration_days' => 30,
                'features' => json_encode(['每月 2000 万额度', '全部已启用模型', '最高并发与优先支持'], JSON_UNESCAPED_UNICODE),
                'status' => true,
                'sort' => 4,
            ],
        ];

        foreach ($plans as $plan) {
            DB::table('plans')->insert($plan + ['created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::table('model_prices', function (Blueprint $table) {
            $table->dropColumn(['cost_prompt_per_m', 'cost_completion_per_m']);
        });

        Schema::table('payment_orders', function (Blueprint $table) {
            $table->dropColumn(['order_type', 'plan_id', 'plan_name', 'subscription_days']);
        });

        Schema::dropIfExists('user_subscriptions');
        Schema::dropIfExists('plans');
    }
};
