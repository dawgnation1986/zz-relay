<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $defaults = [
            'web_search',
            'current_weather',
            'current_time',
            'list_files',
            'read_file',
            'write_file',
            'create_directory',
            'rename_path',
            'delete_path',
        ];
        $newTools = ['rename_path', 'delete_path'];

        DB::table('tokens')->orderBy('id')->chunkById(100, function ($tokens) use ($defaults, $newTools): void {
            foreach ($tokens as $token) {
                $raw = $token->allowed_tools;

                if ($raw === null || $raw === '') {
                    $list = $defaults;
                } else {
                    $list = json_decode((string) $raw, true);
                    if (! is_array($list) || $list === [] || in_array('*', $list, true)) {
                        continue;
                    }
                    // 只给已经启用工作目录写入能力的令牌追加管理工具；
                    // 显式限制过权限的令牌保持原样。
                    if (! in_array('write_file', $list, true) && ! in_array('create_directory', $list, true)) {
                        continue;
                    }
                }

                $list = array_values(array_unique(array_merge($list, $newTools)));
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
