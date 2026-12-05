<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wallet_transactions')) {
            Schema::create('wallet_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->index();
                $table->string('type', 24)->default('admin');
                $table->string('source', 40)->default('system');
                $table->unsignedBigInteger('source_id')->nullable();
                $table->bigInteger('amount');
                $table->bigInteger('balance_before')->default(0);
                $table->bigInteger('balance_after')->default(0);
                $table->string('currency', 8)->nullable();
                $table->string('remark', 120)->nullable();
                $table->unsignedBigInteger('operator_id')->nullable();
                $table->string('idempotency_key', 191)->nullable()->unique();
                $table->text('metadata')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'id']);
            });
        }

        // 账本启用前已经存在的余额作为期初记录，保证“流水合计 = 当前余额”。
        $now = now();
        DB::table('users')->orderBy('id')->chunkById(200, function ($users) use ($now) {
            foreach ($users as $user) {
                $quota = (int) ($user->quota ?? 0);
                if ($quota <= 0) {
                    continue;
                }

                DB::table('wallet_transactions')->insertOrIgnore([
                    'user_id' => $user->id,
                    'type' => 'opening',
                    'source' => 'migration',
                    'source_id' => null,
                    'amount' => $quota,
                    'balance_before' => 0,
                    'balance_after' => $quota,
                    'currency' => 'CNY',
                    'remark' => '账本启用前的账户余额',
                    'operator_id' => null,
                    'idempotency_key' => 'opening:user:'.$user->id,
                    'metadata' => json_encode(['backfill' => true], JSON_UNESCAPED_UNICODE),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
    }
};
