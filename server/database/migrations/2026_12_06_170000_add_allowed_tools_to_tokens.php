<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->text('allowed_tools')->nullable()->after('allowed_ips');
        });

        $defaults = json_encode(['web_search', 'current_weather', 'current_time'], JSON_UNESCAPED_UNICODE);
        DB::table('tokens')->whereNull('allowed_tools')->update(['allowed_tools' => $defaults]);
    }

    public function down(): void
    {
        Schema::table('tokens', function (Blueprint $table) {
            $table->dropColumn('allowed_tools');
        });
    }
};
