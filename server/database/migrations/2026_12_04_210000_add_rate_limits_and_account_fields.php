<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->unsignedInteger('rpm_limit')->default(0)->after('unlimited');
            $table->unsignedInteger('tpm_limit')->default(0)->after('rpm_limit');
            $table->unsignedInteger('concurrency_limit')->default(0)->after('tpm_limit');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('group', 40)->default('default')->after('role');
            $table->timestamp('email_verified_at')->nullable()->after('email');
            $table->string('email_verification_token', 80)->nullable()->after('email_verified_at');
            $table->string('password_reset_token', 80)->nullable()->after('email_verification_token');
            $table->timestamp('password_reset_expires_at')->nullable()->after('password_reset_token');
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('action', 80)->index();
            $table->string('target_type', 80)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->text('detail')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['group', 'email_verified_at', 'email_verification_token', 'password_reset_token', 'password_reset_expires_at']);
        });

        Schema::table('tokens', function (Blueprint $table) {
            $table->dropColumn(['rpm_limit', 'tpm_limit', 'concurrency_limit']);
        });
    }
};
