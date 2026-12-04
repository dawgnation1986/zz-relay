<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channels', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('type', 30)->default('openai');
            $table->string('base_url', 255);
            $table->text('api_key');
            $table->text('models')->nullable();
            $table->text('model_mapping')->nullable();
            $table->integer('weight')->default(1);
            $table->integer('priority')->default(0);
            $table->boolean('status')->default(true);
            $table->decimal('balance', 14, 4)->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->string('test_result', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->string('name', 80)->default('默认令牌');
            $table->string('key', 64)->unique();
            $table->bigInteger('quota_limit')->nullable();
            $table->bigInteger('used_quota')->default(0);
            $table->boolean('unlimited')->default(true);
            $table->text('allowed_models')->nullable();
            $table->text('allowed_ips')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('relay_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->unsignedBigInteger('token_id')->nullable()->index();
            $table->unsignedBigInteger('channel_id')->nullable()->index();
            $table->string('model', 120)->index();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->bigInteger('quota')->default(0);
            $table->decimal('amount', 14, 6)->default(0);
            $table->unsignedInteger('latency_ms')->default(0);
            $table->boolean('is_stream')->default(false);
            $table->boolean('is_estimated')->default(false);
            $table->integer('status')->default(200);
            $table->text('error')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('model_prices', function (Blueprint $table) {
            $table->id();
            $table->string('model', 120)->unique();
            $table->string('type', 20)->default('chat');
            $table->decimal('prompt_ratio', 12, 4)->default(1);
            $table->decimal('completion_ratio', 12, 4)->default(1);
            $table->bigInteger('fixed_quota')->default(0);
            $table->boolean('enabled')->default(true);
            $table->string('remark', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('redemption_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->bigInteger('quota');
            $table->boolean('status')->default(false);
            $table->unsignedBigInteger('used_by')->nullable()->index();
            $table->timestamp('used_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 60)->primary();
            $table->text('value')->nullable();
        });

        Schema::create('auth_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->char('token_hash', 64)->unique();
            $table->string('name', 60)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_tokens');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('redemption_codes');
        Schema::dropIfExists('model_prices');
        Schema::dropIfExists('relay_logs');
        Schema::dropIfExists('tokens');
        Schema::dropIfExists('channels');
    }
};
