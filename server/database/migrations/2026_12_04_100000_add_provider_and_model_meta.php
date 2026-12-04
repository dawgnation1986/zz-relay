<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->string('provider', 40)->nullable()->after('name');
        });

        Schema::table('model_prices', function (Blueprint $table) {
            $table->unsignedInteger('context_window')->default(32768);
            $table->unsignedInteger('max_output')->default(4096);
            $table->boolean('supports_tools')->default(false);
            $table->boolean('supports_vision')->default(false);
            $table->boolean('supports_reasoning')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('model_prices', function (Blueprint $table) {
            $table->dropColumn(['context_window', 'max_output', 'supports_tools', 'supports_vision', 'supports_reasoning']);
        });

        Schema::table('channels', function (Blueprint $table) {
            $table->dropColumn('provider');
        });
    }
};
