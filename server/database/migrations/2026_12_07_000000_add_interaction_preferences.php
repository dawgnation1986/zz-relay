<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'virtual_keyboard_enabled')) {
                $table->boolean('virtual_keyboard_enabled')->nullable()->default(null);
            }
            if (! Schema::hasColumn('users', 'gesture_enabled')) {
                $table->boolean('gesture_enabled')->nullable()->default(null);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'virtual_keyboard_enabled')) {
                $table->dropColumn('virtual_keyboard_enabled');
            }
            if (Schema::hasColumn('users', 'gesture_enabled')) {
                $table->dropColumn('gesture_enabled');
            }
        });
    }
};
