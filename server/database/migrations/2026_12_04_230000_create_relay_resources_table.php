<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relay_resources', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('type', 30)->index();
            $table->string('upstream_id', 120)->index();
            $table->unsignedBigInteger('channel_id')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['type', 'upstream_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relay_resources');
    }
};
