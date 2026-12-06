<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Token;
use App\Services\Harness\ToolRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class WorkspaceController extends Controller
{
    public function index(Request $request, ToolRegistry $registry): JsonResponse
    {
        $data = $request->validate([
            'token_id' => ['required', 'integer', 'exists:tokens,id'],
        ]);

        $token = Token::query()->findOrFail($data['token_id']);
        $this->authorizeToken($request, $token);
        $this->authorizeTool($token, 'list_files');
        $registry = $registry->forUser($token->user_id);

        try {
            $tree = $registry->execute('list_files', ['path' => '.', 'depth' => 4]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => ['type' => 'invalid_workspace'],
            ], 422);
        } catch (\Throwable) {
            return response()->json([
                'message' => '工作目录读取失败',
                'error' => ['type' => 'workspace_failed'],
            ], 502);
        }

        return response()->json([
            'data' => $tree,
            'workspace' => $registry->workspaceLabel(),
        ]);
    }

    public function preview(Request $request, ToolRegistry $registry): JsonResponse
    {
        $data = $request->validate([
            'token_id' => ['required', 'integer', 'exists:tokens,id'],
            'path' => ['required', 'string', 'max:200'],
            'max_chars' => ['nullable', 'integer', 'min:100', 'max:100000'],
        ]);

        $token = Token::query()->findOrFail($data['token_id']);
        $this->authorizeToken($request, $token);
        $this->authorizeTool($token, 'read_file');
        $registry = $registry->forUser($token->user_id);

        try {
            $file = $registry->execute('read_file', [
                'path' => $data['path'],
                'max_chars' => (int) ($data['max_chars'] ?? 50000),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => ['type' => 'invalid_file'],
            ], 422);
        } catch (\Throwable) {
            return response()->json([
                'message' => '文件读取失败',
                'error' => ['type' => 'file_failed'],
            ], 502);
        }

        return response()->json(['data' => $file, 'workspace' => $registry->workspaceLabel()]);
    }

    public function rename(Request $request, ToolRegistry $registry): JsonResponse
    {
        $data = $request->validate([
            'token_id' => ['required', 'integer', 'exists:tokens,id'],
            'from' => ['required', 'string', 'max:200'],
            'to' => ['required', 'string', 'max:200'],
            'overwrite' => ['nullable', 'boolean'],
        ]);

        $token = Token::query()->findOrFail($data['token_id']);
        $this->authorizeToken($request, $token);
        $this->authorizeTool($token, 'rename_path');
        $registry = $registry->forUser($token->user_id);

        try {
            $result = $registry->execute('rename_path', [
                'from' => $data['from'],
                'to' => $data['to'],
                'overwrite' => (bool) ($data['overwrite'] ?? false),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => ['type' => 'invalid_rename'],
            ], 422);
        } catch (\Throwable) {
            return response()->json([
                'message' => '重命名失败',
                'error' => ['type' => 'rename_failed'],
            ], 502);
        }

        return response()->json([
            'data' => $result,
            'workspace' => $registry->workspaceLabel(),
            'message' => '已重命名或移动',
        ]);
    }

    public function delete(Request $request, ToolRegistry $registry): JsonResponse
    {
        $data = $request->validate([
            'token_id' => ['required', 'integer', 'exists:tokens,id'],
            'path' => ['required', 'string', 'max:200'],
            'recursive' => ['nullable', 'boolean'],
        ]);

        $token = Token::query()->findOrFail($data['token_id']);
        $this->authorizeToken($request, $token);
        $this->authorizeTool($token, 'delete_path');
        $registry = $registry->forUser($token->user_id);

        try {
            $result = $registry->execute('delete_path', [
                'path' => $data['path'],
                'recursive' => (bool) ($data['recursive'] ?? false),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error' => ['type' => 'invalid_delete'],
            ], 422);
        } catch (\Throwable) {
            return response()->json([
                'message' => '删除失败',
                'error' => ['type' => 'delete_failed'],
            ], 502);
        }

        return response()->json([
            'data' => $result,
            'workspace' => $registry->workspaceLabel(),
            'message' => '已删除',
        ]);
    }

    private function authorizeToken(Request $request, Token $token): void
    {
        $user = $request->attributes->get('auth_user');

        if (! $user->isAdmin() && $token->user_id !== $user->id) {
            abort(response()->json(['message' => '无权操作该令牌'], 403));
        }

        if (! $token->status || $token->isExpired()) {
            abort(response()->json(['message' => '令牌已禁用或已过期'], 403));
        }
    }

    private function authorizeTool(Token $token, string $tool): void
    {
        if (! $token->allowsTool($tool)) {
            abort(response()->json(['message' => '该令牌未授权此工具'], 403));
        }
    }
}
