<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 40)->unique();
            $table->foreignId('user_id')->index();
            $table->decimal('amount', 10, 2);
            $table->bigInteger('quota');
            $table->string('status', 16)->default('pending')->index();
            $table->string('pay_type', 20)->nullable();
            $table->string('trade_no', 64)->nullable();
            $table->string('pay_token', 64)->unique();
            $table->text('notify_raw')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_orders');
    }
};
