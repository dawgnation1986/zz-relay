<?php

namespace App\Http\Controllers\Relay;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ModelPrice;
use App\Services\Relay\GeminiImageService;
use App\Services\Relay\RelayEngine;
use App\Services\Relay\TokenCounter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RelayController extends Controller
{
    public function __construct(
        private readonly RelayEngine $engine,
        private readonly GeminiImageService $geminiImages
    ) {
    }

    public function chat(Request $request): Response
    {
        return $this->engine->handle($request, $request->attributes->get('relay_token'), 'chat');
    }

    public function completions(Request $request): Response
    {
        return $this->engine->handle($request, $request->attributes->get('relay_token'), 'completions');
    }

    public function embeddings(Request $request): Response
    {
        return $this->engine->handle($request, $request->attributes->get('relay_token'), 'embeddings');
    }

    public function images(Request $request): Response
    {
        $payload = json_decode($request->getContent(), true) ?: [];
        $model = trim((string) ($payload['model'] ?? ''));

        if ($model !== '' && $this->geminiImages->supports($model)) {
            return $this->geminiImages->generate($request, $request->attributes->get('relay_token'), $payload);
        }

        return $this->engine->handle($request, $request->attributes->get('relay_token'), 'images');
    }

    public function messages(Request $request): Response
    {
        return $this->engine->handle($request, $request->attributes->get('relay_token'), 'messages');
    }

    public function countTokens(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true) ?: [];
        $messages = is_array($payload['messages'] ?? null) ? $payload['messages'] : [];

        return response()->json([
            'input_tokens' => TokenCounter::estimateMessages($messages),
        ]);
    }

    public function models(Request $request): JsonResponse
    {
        $channels = Channel::query()->where('status', true)->get();

        $data = ModelPrice::query()
            ->where('enabled', true)
            ->orderBy('model')
            ->get()
            ->filter(fn (ModelPrice $price) => $channels->contains(fn (Channel $channel) => $channel->supportsModel($price->model)))
            ->map(fn (ModelPrice $price) => [
                'id' => $price->model,
                'object' => 'model',
                'created' => $price->created_at?->timestamp ?? time(),
                'owned_by' => 'zz-relay',
            ])
            ->values();

        return response()->json([
            'object' => 'list',
            'data' => $data,
        ]);
    }
}
