<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('token_grants')) {
            Schema::table('token_grants', function (Blueprint $table) {
                if (! Schema::hasColumn('token_grants', 'idempotency_key')) {
                    $table->string('idempotency_key', 191)->nullable()->unique()->after('source_id');
                }
                if (! Schema::hasColumn('token_grants', 'forfeited_amount')) {
                    $table->unsignedBigInteger('forfeited_amount')->default(0)->after('remaining');
                }
                if (! Schema::hasColumn('token_grants', 'forfeited_at')) {
                    $table->timestamp('forfeited_at')->nullable()->after('expires_at');
                }
                if (! Schema::hasColumn('token_grants', 'forfeit_reason')) {
                    $table->string('forfeit_reason', 120)->nullable()->after('forfeited_at');
                }
            });
        }

        if (Schema::hasTable('point_transactions')) {
            Schema::table('point_transactions', function (Blueprint $table) {
                if (! Schema::hasColumn('point_transactions', 'balance_before')) {
                    $table->bigInteger('balance_before')->default(0)->after('amount');
                }
                if (! Schema::hasColumn('point_transactions', 'source')) {
                    $table->string('source', 40)->default('legacy')->after('type');
                }
                if (! Schema::hasColumn('point_transactions', 'source_id')) {
                    $table->unsignedBigInteger('source_id')->nullable()->after('source');
                }
                if (! Schema::hasColumn('point_transactions', 'idempotency_key')) {
                    $table->string('idempotency_key', 191)->nullable()->unique()->after('operator_id');
                }
                if (! Schema::hasColumn('point_transactions', 'metadata')) {
                    $table->text('metadata')->nullable()->after('idempotency_key');
                }
            });

            DB::table('point_transactions')->orderBy('id')->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $before = max(0, (int) $row->balance_after - (int) $row->amount);
                    DB::table('point_transactions')->where('id', $row->id)->update([
                        'balance_before' => $before,
                        'source' => 'legacy',
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('point_transactions')) {
            Schema::table('point_transactions', function (Blueprint $table) {
                foreach (['metadata', 'idempotency_key', 'source_id', 'source', 'balance_before'] as $column) {
                    if (Schema::hasColumn('point_transactions', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('token_grants')) {
            Schema::table('token_grants', function (Blueprint $table) {
                foreach (['forfeit_reason', 'forfeited_at', 'forfeited_amount', 'idempotency_key'] as $column) {
                    if (Schema::hasColumn('token_grants', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
