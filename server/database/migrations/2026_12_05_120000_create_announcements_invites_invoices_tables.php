<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);
            $table->text('content');
            $table->string('type', 20)->default('notice')->index();
            $table->boolean('pinned')->default(false)->index();
            $table->boolean('status')->default(true)->index();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('announcement_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->index();
            $table->foreignId('user_id')->index();
            $table->timestamp('read_at')->useCurrent();
            $table->unique(['announcement_id', 'user_id']);
        });

        Schema::create('invite_rewards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inviter_id')->index();
            $table->foreignId('invitee_id')->unique();
            $table->bigInteger('inviter_quota')->default(0);
            $table->bigInteger('invitee_quota')->default(0);
            $table->string('status', 20)->default('granted')->index();
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->string('type', 20)->default('company');
            $table->string('title', 120);
            $table->string('tax_no', 80)->nullable();
            $table->string('email', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('bank_name', 120)->nullable();
            $table->string('bank_account', 80)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('invoice_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->foreignId('payment_order_id')->index();
            $table->unsignedBigInteger('invoice_profile_id')->nullable()->index();
            $table->string('type', 20)->default('company');
            $table->string('title', 120);
            $table->string('tax_no', 80)->nullable();
            $table->string('email', 120)->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('status', 20)->default('pending')->index();
            $table->string('invoice_no', 80)->nullable();
            $table->string('remark', 255)->nullable();
            $table->unsignedBigInteger('handled_by')->nullable()->index();
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_requests');
        Schema::dropIfExists('invoice_profiles');
        Schema::dropIfExists('invite_rewards');
        Schema::dropIfExists('announcement_reads');
        Schema::dropIfExists('announcements');
    }
};
