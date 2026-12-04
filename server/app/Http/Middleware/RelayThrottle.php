<?php

namespace App\Http\Middleware;

use App\Exceptions\RateLimitException;
use App\Services\RateLimitService;
use App\Services\Relay\TokenCounter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RelayThrottle
{
    public function __construct(private readonly RateLimitService $limiter)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->attributes->get('relay_token');
        if (! $token) {
            return $next($request);
        }

        $payload = json_decode($request->getContent(), true) ?: [];
        $messages = is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
        $promptTokens = TokenCounter::estimateMessages($messages);

        if ($promptTokens === 0 && isset($payload['input']) && is_string($payload['input'])) {
            $promptTokens = TokenCounter::estimateText($payload['input']);
        }

        if ($promptTokens === 0 && isset($payload['prompt']) && is_string($payload['prompt'])) {
            $promptTokens = TokenCounter::estimateText($payload['prompt']);
        }

        $maxOutput = (int) ($payload['max_tokens'] ?? $payload['max_completion_tokens'] ?? $payload['max_output_tokens'] ?? 0);

        try {
            $lease = $this->limiter->acquire($token, $promptTokens, $maxOutput);
        } catch (RateLimitException $e) {
            return response()->json([
                'error' => [
                    'message' => $e->getMessage(),
                    'type' => 'rate_limit_error',
                    'code' => $e->limitType,
                ],
            ], 429)->header('Retry-After', (string) $e->retryAfter);
        }

        $request->attributes->set('relay_rate_lease', $lease);

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->limiter->release($lease);
            throw $e;
        }

        if ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            if (! $request->attributes->get('relay_rate_wrapped')) {
                $callback = $response->getCallback();
                if ($callback) {
                    $response->setCallback(function () use ($callback, $lease) {
                        try {
                            $callback();
                        } finally {
                            $this->limiter->release($lease);
                        }
                    });
                } else {
                    $this->limiter->release($lease);
                }
            }
        } else {
            $this->limiter->release($lease);
        }

        return $response;
    }
}
