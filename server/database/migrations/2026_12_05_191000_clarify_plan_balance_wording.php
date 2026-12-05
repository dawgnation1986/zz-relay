<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('plans')->orderBy('id')->get() as $plan) {
            $features = json_decode((string) $plan->features, true);
            if (! is_array($features)) {
                continue;
            }

            $updated = array_map(
                fn ($feature) => is_string($feature) ? str_replace('额度', '余额', $feature) : $feature,
                $features
            );

            if ($updated !== $features) {
                DB::table('plans')->where('id', $plan->id)->update([
                    'features' => json_encode($updated, JSON_UNESCAPED_UNICODE),
                ]);
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('settings')) {
            DB::table('settings')
                ->where('key', 'announcement')
                ->where('value', '欢迎使用，注册即送 1 美元体验额度。')
                ->update(['value' => '欢迎使用，注册即送 1 美元体验余额。']);
        }
    }

    public function down(): void
    {
        // 仅调整展示文案，不回滚，避免覆盖管理员后来修改的权益说明。
    }
};
