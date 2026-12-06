<?php

return [
    // 文件工具只能在这个目录内读写，避免把 Playground 变成整机文件管理器。
    'workspace' => env('HARNESS_WORKSPACE', storage_path('app/harness-workspace')),

    'max_read_bytes' => (int) env('HARNESS_MAX_READ_BYTES', 200000),
    'max_write_bytes' => (int) env('HARNESS_MAX_WRITE_BYTES', 200000),
    'max_list_entries' => (int) env('HARNESS_MAX_LIST_ENTRIES', 200),
];
