<?php

namespace App\Services\Harness;

use App\Services\WebSearchService;
use Carbon\Carbon;
use InvalidArgumentException;

class ToolRegistry
{
    public function __construct(
        private readonly WebSearchService $search,
        private readonly WorkspaceService $workspace
    ) {
    }

    /**
     * 工作台工具清单。文件工具限制在沙箱目录内，不注册 shell、任意路径读写或数据库写入。
     *
     * @return array<string, array<string, mixed>>
     */
    public function tools(): array
    {
        return [
            'web_search' => [
                'name' => 'web_search',
                'label' => '联网搜索',
                'description' => 'Search the web for current facts, news or pages. Use it when the answer depends on up-to-date information.',
                'risk' => 'read',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Search query in the user language.', 'maxLength' => 200],
                        'limit' => ['type' => 'integer', 'description' => 'Number of results, 1 to 5.', 'minimum' => 1, 'maximum' => 5, 'default' => 3],
                    ],
                    'required' => ['query'],
                    'additionalProperties' => false,
                ],
            ],
            'current_weather' => [
                'name' => 'current_weather',
                'label' => '实时天气',
                'description' => 'Get current weather for a city, or for the browser location when city is omitted.',
                'risk' => 'read',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'city' => ['type' => 'string', 'description' => 'City name, for example 长沙. Leave empty to use the browser location.', 'maxLength' => 20],
                    ],
                    'required' => [],
                    'additionalProperties' => false,
                ],
            ],
            'current_time' => [
                'name' => 'current_time',
                'label' => '当前时间',
                'description' => 'Get the current date and time in a requested timezone. Defaults to the site timezone.',
                'risk' => 'read',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'timezone' => ['type' => 'string', 'description' => 'IANA timezone, for example Asia/Shanghai.', 'maxLength' => 64],
                    ],
                    'required' => [],
                    'additionalProperties' => false,
                ],
            ],
            'list_files' => [
                'name' => 'list_files',
                'label' => '列目录',
                'description' => '列出工作目录中的文件和子目录。用户询问工作目录里有什么、查看文件列表时使用；路径 "." 表示工作目录根。默认只列一层。',
                'risk' => 'read',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => '工作目录内的相对路径，默认 "."。', 'maxLength' => 200],
                        'depth' => ['type' => 'integer', 'description' => '递归层数，1 到 4，默认 1。', 'minimum' => 1, 'maximum' => 4, 'default' => 1],
                    ],
                    'required' => [],
                    'additionalProperties' => false,
                ],
            ],
            'read_file' => [
                'name' => 'read_file',
                'label' => '读取文件',
                'description' => '读取工作目录内的 UTF-8 文本文件。用户要求查看、读取或核对某个文件内容时使用。',
                'risk' => 'read',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => '工作目录内的相对文件路径。', 'maxLength' => 200],
                        'max_chars' => ['type' => 'integer', 'description' => '最多返回的字符数，默认 20000。', 'minimum' => 100, 'maximum' => 100000, 'default' => 20000],
                    ],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ],
            ],
            'write_file' => [
                'name' => 'write_file',
                'label' => '写入文件',
                'description' => '创建或覆盖工作目录内的 UTF-8 文本文件。用户要求创建、保存、生成或修改文件时必须使用本工具；不要用 create_directory 代替写文件。父目录会自动创建。',
                'risk' => 'write',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => '工作目录内的相对文件路径，例如 notes/todo.md。', 'maxLength' => 200],
                        'content' => ['type' => 'string', 'description' => '完整文件内容；会覆盖同名文件。', 'maxLength' => 200000],
                        'create_dirs' => ['type' => 'boolean', 'description' => '父目录不存在时自动创建，默认 true。', 'default' => true],
                    ],
                    'required' => ['path', 'content'],
                    'additionalProperties' => false,
                ],
            ],
            'create_directory' => [
                'name' => 'create_directory',
                'label' => '创建目录',
                'description' => '在工作目录内创建目录，包含缺失的父目录。仅用于创建目录；创建或写入文件请使用 write_file。',
                'risk' => 'write',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => '工作目录内的相对目录路径。', 'maxLength' => 200],
                    ],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ],
            ],
            'rename_path' => [
                'name' => 'rename_path',
                'label' => '重命名或移动',
                'description' => '重命名或移动工作目录内的文件/目录。用户要求改名、挪到另一个目录时使用。目标父目录必须已经存在；默认不覆盖同名文件。',
                'risk' => 'write',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'from' => ['type' => 'string', 'description' => '原相对路径。', 'maxLength' => 200],
                        'to' => ['type' => 'string', 'description' => '新相对路径。', 'maxLength' => 200],
                        'overwrite' => ['type' => 'boolean', 'description' => '目标文件已存在时是否覆盖，默认 false。', 'default' => false],
                    ],
                    'required' => ['from', 'to'],
                    'additionalProperties' => false,
                ],
            ],
            'delete_path' => [
                'name' => 'delete_path',
                'label' => '删除文件或目录',
                'description' => '删除工作目录内的文件或目录。目录非空时必须显式 recursive=true；删除后不可恢复，必须由用户明确要求删除时使用。',
                'risk' => 'write',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => '要删除的相对路径。', 'maxLength' => 200],
                        'recursive' => ['type' => 'boolean', 'description' => '目录非空时是否递归删除，默认 false。', 'default' => false],
                    ],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    public function forUser(int $userId): self
    {
        return new self($this->search, $this->workspace->forUser($userId));
    }

    /**
     * @return array<int, string>
     */
    public function keys(): array
    {
        return array_keys($this->tools());
    }

    /**
     * @return array<int, string>
     */
    public function defaultKeys(): array
    {
        return $this->keys();
    }

    /**
     * OpenAI tools 定义。描述和参数结构直接由注册表生成，避免前后端两套定义漂移。
     *
     * @return array<int, array<string, mixed>>
     */
    public function definitions(): array
    {
        return array_values(array_map(
            fn (array $tool): array => [
                'type' => 'function',
                'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'parameters' => $tool['parameters'],
                ],
            ],
            $this->tools()
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function describe(): array
    {
        return array_values(array_map(
            fn (array $tool): array => [
                'key' => $tool['name'],
                'label' => $tool['label'],
                'description' => $tool['description'],
                'risk' => $tool['risk'],
                'parameters' => $tool['parameters'],
            ],
            $this->tools()
        ));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array{latitude?: float|null, longitude?: float|null}  $context
     * @return array<string, mixed>
     */
    public function execute(string $name, array $arguments, array $context = []): array
    {
        if (! isset($this->tools()[$name])) {
            throw new InvalidArgumentException('未知工具');
        }

        return match ($name) {
            'web_search' => $this->webSearch($arguments, $context),
            'current_weather' => $this->currentWeather($arguments, $context),
            'current_time' => $this->currentTime($arguments),
            'list_files' => $this->listFiles($arguments),
            'read_file' => $this->readFile($arguments),
            'write_file' => $this->writeFile($arguments),
            'create_directory' => $this->createDirectory($arguments),
            'rename_path' => $this->renamePath($arguments),
            'delete_path' => $this->deletePath($arguments),
            default => throw new InvalidArgumentException('未知工具'),
        };
    }

    public function workspaceLabel(): string
    {
        return $this->workspace->label();
    }

    public function requiresConfirmation(string $name, string $mode): bool
    {
        if (! isset($this->tools()[$name]) || $mode === 'allow') {
            return false;
        }
        if ($mode === 'ask') {
            return $name !== 'current_time';
        }

        return ($this->tools()[$name]['risk'] ?? 'read') === 'write';
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function summary(string $name, array $result): string
    {
        return match ($name) {
            'web_search' => '检索到 '.count($result['results'] ?? []).' 条结果',
            'current_weather' => (string) ($result['weather']['snippet'] ?? $result['message'] ?? '没有取得天气'),
            'current_time' => (string) ($result['human'] ?? ''),
            'list_files' => '列出 '.count($result['entries'] ?? []).' 项'.(($result['truncated'] ?? false) ? '（已截断）' : ''),
            'read_file' => '读取 '.((int) ($result['bytes'] ?? 0)).' 字节'.(($result['truncated'] ?? false) ? '（已截断）' : ''),
            'write_file' => '已写入 '.((int) ($result['bytes'] ?? 0)).' 字节',
            'create_directory' => ($result['created'] ?? false) ? '目录已创建' : '目录已存在',
            'rename_path' => '已移动到 '.((string) ($result['path'] ?? '')),
            'delete_path' => '已删除'.(($result['type'] ?? '') === 'dir' ? '目录' : '文件').' '.((string) ($result['path'] ?? '')),
            default => '执行完成',
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array{latitude?: float|null, longitude?: float|null}  $context
     * @return array<string, mixed>
     */
    private function webSearch(array $arguments, array $context): array
    {
        $query = trim((string) ($arguments['query'] ?? ''));
        if ($query === '') {
            throw new InvalidArgumentException('缺少搜索关键词');
        }
        if (mb_strlen($query) > 200) {
            $query = mb_substr($query, 0, 200);
        }

        $limit = (int) ($arguments['limit'] ?? 3);
        $limit = max(1, min(5, $limit));

        $results = $this->search->search(
            $query,
            $limit,
            isset($context['latitude']) ? (float) $context['latitude'] : null,
            isset($context['longitude']) ? (float) $context['longitude'] : null,
        );

        return ['query' => $query, 'results' => $results];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array{latitude?: float|null, longitude?: float|null}  $context
     * @return array<string, mixed>
     */
    private function currentWeather(array $arguments, array $context): array
    {
        $city = trim((string) ($arguments['city'] ?? ''));
        if (mb_strlen($city) > 20) {
            throw new InvalidArgumentException('城市名过长');
        }

        $query = $city !== '' ? $city.'天气' : '天气';
        $results = $this->search->search(
            $query,
            1,
            isset($context['latitude']) ? (float) $context['latitude'] : null,
            isset($context['longitude']) ? (float) $context['longitude'] : null,
        );

        $weather = $results[0] ?? null;
        $isWeather = is_array($weather)
            && (($weather['source'] ?? '') === 'wttr.in' || str_contains((string) ($weather['title'] ?? ''), '实时天气'));

        return [
            'city' => $city !== '' ? $city : ($weather['location'] ?? null),
            'weather' => $isWeather ? $weather : null,
            'message' => $isWeather ? null : (string) ($weather['snippet'] ?? '没有取得实时天气，请向用户询问城市或提示授权定位。'),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function listFiles(array $arguments): array
    {
        $path = trim((string) ($arguments['path'] ?? '.'));
        if (mb_strlen($path) > 200) {
            throw new InvalidArgumentException('路径过长');
        }

        $depth = (int) ($arguments['depth'] ?? 1);

        return $this->workspace->listFiles($path !== '' ? $path : '.', $depth);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function readFile(array $arguments): array
    {
        $path = trim((string) ($arguments['path'] ?? ''));
        if ($path === '') {
            throw new InvalidArgumentException('缺少文件路径');
        }
        if (mb_strlen($path) > 200) {
            throw new InvalidArgumentException('路径过长');
        }

        $maxChars = (int) ($arguments['max_chars'] ?? 20000);

        return $this->workspace->readFile($path, $maxChars);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function writeFile(array $arguments): array
    {
        $path = trim((string) ($arguments['path'] ?? ''));
        if ($path === '') {
            throw new InvalidArgumentException('缺少文件路径');
        }
        if (mb_strlen($path) > 200) {
            throw new InvalidArgumentException('路径过长');
        }

        $content = (string) ($arguments['content'] ?? '');
        $createDirs = filter_var($arguments['create_dirs'] ?? true, FILTER_VALIDATE_BOOLEAN);

        return $this->workspace->writeFile($path, $content, $createDirs);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function createDirectory(array $arguments): array
    {
        $path = trim((string) ($arguments['path'] ?? ''));
        if ($path === '') {
            throw new InvalidArgumentException('缺少目录路径');
        }
        if (mb_strlen($path) > 200) {
            throw new InvalidArgumentException('路径过长');
        }

        return $this->workspace->createDirectory($path);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function renamePath(array $arguments): array
    {
        $from = trim((string) ($arguments['from'] ?? ''));
        $to = trim((string) ($arguments['to'] ?? ''));

        if ($from === '' || $to === '') {
            throw new InvalidArgumentException('缺少原路径或目标路径');
        }
        if (mb_strlen($from) > 200 || mb_strlen($to) > 200) {
            throw new InvalidArgumentException('路径过长');
        }

        $overwrite = filter_var($arguments['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $this->workspace->renamePath($from, $to, $overwrite);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function deletePath(array $arguments): array
    {
        $path = trim((string) ($arguments['path'] ?? ''));
        if ($path === '') {
            throw new InvalidArgumentException('缺少路径');
        }
        if (mb_strlen($path) > 200) {
            throw new InvalidArgumentException('路径过长');
        }

        $recursive = filter_var($arguments['recursive'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $this->workspace->deletePath($path, $recursive);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function currentTime(array $arguments): array
    {
        $timezone = trim((string) ($arguments['timezone'] ?? ''));
        if ($timezone === '') {
            $timezone = (string) config('app.timezone', 'Asia/Shanghai');
        }
        if (mb_strlen($timezone) > 64) {
            throw new InvalidArgumentException('时区名过长');
        }

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            throw new InvalidArgumentException('无效的时区');
        }

        $now = Carbon::now($zone);
        $weekdays = ['日', '一', '二', '三', '四', '五', '六'];

        return [
            'timezone' => $timezone,
            'iso' => $now->toIso8601String(),
            'human' => $now->format('Y-m-d H:i:s').' 星期'.$weekdays[(int) $now->dayOfWeek],
            'timestamp' => $now->getTimestamp(),
        ];
    }
}
