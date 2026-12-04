<?php

namespace App\Services\Relay;

use App\Models\Channel;
use Illuminate\Support\Collection;

class ChannelSelector
{
    /**
     * 按优先级倒序、同优先级内按权重随机，返回可用的渠道列表。
     *
     * @return Collection<int, Channel>
     */
    public function candidates(string $model, string $endpoint): Collection
    {
        $channels = $this->candidatesForEndpoint($endpoint)
            ->filter(fn (Channel $channel) => $channel->supportsModel($model))
            ->values();

        return $this->order($channels);
    }

    /**
     * 不依赖模型（Files / Batches）或仅按协议能力选择渠道。
     *
     * @return Collection<int, Channel>
     */
    public function candidatesForEndpoint(string $endpoint): Collection
    {
        $channels = Channel::query()
            ->where('status', true)
            ->get()
            ->filter(fn (Channel $channel) => $this->supportsEndpoint($channel, $endpoint))
            ->values();

        return $this->order($channels);
    }

    private function order(Collection $channels): Collection
    {
        if ($channels->isEmpty()) {
            return $channels;
        }

        $result = collect();

        $channels->groupBy('priority')
            ->sortKeysDesc()
            ->each(function (Collection $group) use ($result) {
                $pool = $group->values()->all();

                while ($pool !== []) {
                    $total = array_sum(array_map(fn (Channel $c) => max(1, (int) $c->weight), $pool));
                    $roll = random_int(1, max(1, $total));
                    $acc = 0;
                    $picked = 0;

                    foreach ($pool as $index => $channel) {
                        $acc += max(1, (int) $channel->weight);
                        if ($roll <= $acc) {
                            $picked = $index;
                            break;
                        }
                    }

                    $result->push($pool[$picked]);
                    array_splice($pool, $picked, 1);
                }
            });

        return $result;
    }

    public function supportsEndpoint(Channel $channel, string $endpoint): bool
    {
        return match ($endpoint) {
            'chat' => true,
            'messages' => $channel->type === 'anthropic',
            'completions', 'embeddings', 'images' => in_array($channel->type, ['openai', 'azure', 'openai_compatible'], true),
            'audio.speech', 'audio.transcriptions', 'audio.translations',
            'rerank', 'moderations', 'files', 'batches',
            'images.edit', 'images.variation', 'responses' => in_array($channel->type, ['openai', 'azure', 'openai_compatible'], true),
            'gemini' => $channel->type === 'gemini',
            default => false,
        };
    }
}
