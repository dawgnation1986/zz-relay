<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('plans')->get() as $plan) {
            $features = json_decode((string) $plan->features, true);
            if (! is_array($features)) {
                continue;
            }

            $features = array_map(
                fn ($feature) => is_string($feature)
                    ? str_replace(['Token', 'token', '额度'], '余额', $feature)
                    : $feature,
                $features
            );

            DB::table('plans')->where('id', $plan->id)->update([
                'features' => json_encode(array_values($features), JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    public function down(): void
    {
        // 展示文案迁移不可逆，保留“余额”表述。
    }
};
