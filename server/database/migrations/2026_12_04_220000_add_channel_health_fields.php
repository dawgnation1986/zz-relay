<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->unsignedInteger('fail_count')->default(0)->after('test_result');
            $table->text('last_error')->nullable()->after('fail_count');
            $table->boolean('auto_disabled')->default(false)->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->dropColumn(['fail_count', 'last_error', 'auto_disabled']);
        });
    }
};
