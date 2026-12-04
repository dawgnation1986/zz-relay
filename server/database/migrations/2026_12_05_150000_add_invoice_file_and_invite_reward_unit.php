<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invite_rewards', function (Blueprint $table) {
            $table->string('reward_unit', 10)->default('quota');
            $table->decimal('inviter_amount', 12, 2)->default(0);
            $table->decimal('invitee_amount', 12, 2)->default(0);
        });

        Schema::table('invoice_requests', function (Blueprint $table) {
            $table->string('invoice_file', 255)->nullable();
            $table->string('invoice_file_name', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_requests', function (Blueprint $table) {
            $table->dropColumn(['invoice_file', 'invoice_file_name']);
        });

        Schema::table('invite_rewards', function (Blueprint $table) {
            $table->dropColumn(['reward_unit', 'inviter_amount', 'invitee_amount']);
        });
    }
};
