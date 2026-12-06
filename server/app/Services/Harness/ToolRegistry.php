<?php

namespace App\Services\Harness;

use App\Services\WebSearchService;
use Carbon\Carbon;
use InvalidArgumentException;

class ToolRegistry
{
    public function __construct(private readonly WebSearchService $search)
    {
    }

    /**
     * 只读工具清单。这里不注册 shell、文件读写、数据库写入等高风险能力。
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
        ];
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
            default => throw new InvalidArgumentException('未知工具'),
        };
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
