<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 该模型在硅基流动上游明确返回 Function call is not supported，
        // 不能继续把工具能力标成可用，否则 Playground 和 API 都会固定失败。
        DB::table('model_prices')
            ->whereIn('model', [
                'deepseek-ai/DeepSeek-R1-0528-Qwen3-8B',
            ])
            ->update([
                'supports_tools' => 0,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // 上游能力限制不是本地可逆配置，保留修正后的值。
    }
};
