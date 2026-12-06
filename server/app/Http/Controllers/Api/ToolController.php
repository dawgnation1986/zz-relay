<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Token;
use App\Services\Harness\ToolRegistry;
use App\Services\Relay\ToolCallNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ToolController extends Controller
{
    public function index(Request $request, ToolRegistry $registry): JsonResponse
    {
        $data = $request->validate([
            'token_id' => ['required', 'integer', 'exists:tokens,id'],
        ]);

        $token = Token::query()->findOrFail($data['token_id']);
        $this->authorizeToken($request, $token);
        $registry = $registry->forUser($token->user_id);

        $tools = array_map(function (array $tool) use ($token): array {
            $tool['allowed'] = $token->allowsTool($tool['key']);

            return $tool;
        }, $registry->describe());

        return response()->json([
            'data' => $tools,
            'token_id' => $token->id,
            'token_active' => $token->status && ! $token->isExpired(),
            'workspace' => $registry->workspaceLabel(),
        ]);
    }

    public function execute(Request $request, ToolRegistry $registry): JsonResponse
    {
        $data = $request->validate([
            'token_id' => ['required', 'integer', 'exists:tokens,id'],
            'tool' => ['required', 'string', 'max:50'],
            'arguments' => ['nullable', 'array'],
            'permission_mode' => ['nullable', 'string', 'in:ask,auto,allow'],
            'confirmed' => ['nullable', 'boolean'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $token = Token::query()->findOrFail($data['token_id']);
        $this->authorizeToken($request, $token);
        $registry = $registry->forUser($token->user_id);

        if (! $token->status || $token->isExpired()) {
            return response()->json([
                'message' => '令牌已禁用或已过期',
                'error' => ['type' => 'token_inactive'],
            ], 403);
        }

        if (! $token->allowsTool($data['tool'])) {
            return response()->json([
                'message' => '该令牌未授权此工具',
                'error' => ['type' => 'tool_not_allowed'],
            ], 403);
        }

        $permissionMode = (string) ($data['permission_mode'] ?? 'auto');
        if ($registry->requiresConfirmation($data['tool'], $permissionMode) && ! ($data['confirmed'] ?? false)) {
            return response()->json([
                'message' => '该工具需要用户确认后才能执行',
                'error' => ['type' => 'confirmation_required'],
            ], 428);
        }

        $startedAt = microtime(true);

        try {
            $arguments = is_array($data['arguments'] ?? null) ? $data['arguments'] : [];
            if (isset($arguments['raw']) && is_string($arguments['raw'])) {
                $arguments = ToolCallNormalizer::decodeArguments($arguments['raw'], $data['tool']);
            }

            $result = $registry->execute(
                $data['tool'],
                $arguments,
                [
                    'latitude' => isset($data['latitude']) ? (float) $data['latitude'] : null,
                    'longitude' => isset($data['longitude']) ? (float) $data['longitude'] : null,
                ]
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => ['type' => 'invalid_tool_arguments'],
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => '工具执行失败，请稍后再试',
                'error' => ['type' => 'tool_execution_failed'],
            ], 502);
        }

        return response()->json([
            'data' => [
                'tool' => $data['tool'],
                'workspace' => $registry->workspaceLabel(),
                'result' => $result,
                'summary' => $registry->summary($data['tool'], $result),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ],
        ]);
    }

    private function authorizeToken(Request $request, Token $token): void
    {
        $user = $request->attributes->get('auth_user');

        if (! $user->isAdmin() && $token->user_id !== $user->id) {
            abort(response()->json(['message' => '无权操作该令牌'], 403));
        }
    }
}
