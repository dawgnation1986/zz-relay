<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $legacyDefaults = ['web_search', 'current_weather', 'current_time'];
        $workspaceTools = ['list_files', 'read_file', 'write_file', 'create_directory'];

        DB::table('tokens')->orderBy('id')->chunkById(100, function ($tokens) use ($legacyDefaults, $workspaceTools): void {
            foreach ($tokens as $token) {
                $raw = $token->allowed_tools;
                if ($raw === null || $raw === '') {
                    $list = array_merge($legacyDefaults, $workspaceTools);
                } else {
                    $list = json_decode((string) $raw, true);
                    if (! is_array($list) || $list === [] || in_array('*', $list, true)) {
                        continue;
                    }
                    // 只给仍使用旧默认三件套的令牌追加文件工具；显式限制过的令牌保持原样。
                    if (array_diff($legacyDefaults, $list) !== []) {
                        continue;
                    }
                }

                $list = array_values(array_unique(array_merge($list, $workspaceTools)));
                DB::table('tokens')->where('id', $token->id)->update([
                    'allowed_tools' => json_encode($list, JSON_UNESCAPED_UNICODE),
                ]);
            }
        });
    }

    public function down(): void
    {
        // 数据迁移不回滚用户已确认的工具权限。
    }
};
