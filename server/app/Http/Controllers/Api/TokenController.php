<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Token;
use App\Services\Harness\ToolRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TokenController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');
        $query = Token::query()->with('user');

        if ($user->isAdmin() && $request->filled('user_id')) {
            $query->where('user_id', (int) $request->query('user_id'));
        } else {
            $query->where('user_id', $user->id);
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('key', 'like', '%'.$search.'%'));
        }

        $tokens = $query->orderByDesc('id')->get();

        return response()->json([
            'data' => $tokens->map->toAdminArray(),
        ]);
    }

    public function store(Request $request, ToolRegistry $tools): JsonResponse
    {
        $user = $request->attributes->get('auth_user');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'quota_limit' => ['nullable', 'integer', 'min:0'],
            'unlimited' => ['nullable', 'boolean'],
            'rpm_limit' => ['nullable', 'integer', 'min:0'],
            'tpm_limit' => ['nullable', 'integer', 'min:0'],
            'concurrency_limit' => ['nullable', 'integer', 'min:0'],
            'allowed_models' => ['nullable', 'string'],
            'allowed_ips' => ['nullable', 'string'],
            'allowed_tools' => ['nullable', 'array'],
            'allowed_tools.*' => ['string', 'max:50'],
            'expires_at' => ['nullable', 'date'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $ownerId = $user->id;

        if ($user->isAdmin() && ! empty($data['user_id'])) {
            $ownerId = (int) $data['user_id'];
        }

        $unlimited = filter_var($data['unlimited'] ?? true, FILTER_VALIDATE_BOOLEAN);

        if (! $unlimited && empty($data['quota_limit'])) {
            return response()->json(['message' => '限定额度时必须填写额度上限'], 422);
        }

        $token = Token::query()->create([
            'user_id' => $ownerId,
            'name' => $data['name'],
            'key' => $this->uniqueKey(),
            'quota_limit' => $unlimited ? null : (int) $data['quota_limit'],
            'used_quota' => 0,
            'unlimited' => $unlimited,
            'rpm_limit' => (int) ($data['rpm_limit'] ?? 0),
            'tpm_limit' => (int) ($data['tpm_limit'] ?? 0),
            'concurrency_limit' => (int) ($data['concurrency_limit'] ?? 0),
            'allowed_models' => $data['allowed_models'] ?? null,
            'allowed_ips' => $data['allowed_ips'] ?? null,
            'allowed_tools' => json_encode(
                $this->normalizeTools($data['allowed_tools'] ?? $tools->defaultKeys(), $tools),
                JSON_UNESCAPED_UNICODE
            ),
            'expires_at' => $data['expires_at'] ?? null,
            'status' => true,
        ]);

        return response()->json(['data' => $token->toAdminArray(), 'message' => '令牌已创建'], 201);
    }

    public function update(Request $request, Token $token, ToolRegistry $tools): JsonResponse
    {
        $this->authorizeToken($request, $token);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'quota_limit' => ['nullable', 'integer', 'min:0'],
            'unlimited' => ['nullable', 'boolean'],
            'rpm_limit' => ['nullable', 'integer', 'min:0'],
            'tpm_limit' => ['nullable', 'integer', 'min:0'],
            'concurrency_limit' => ['nullable', 'integer', 'min:0'],
            'allowed_models' => ['nullable', 'string'],
            'allowed_ips' => ['nullable', 'string'],
            'allowed_tools' => ['nullable', 'array'],
            'allowed_tools.*' => ['string', 'max:50'],
            'expires_at' => ['nullable', 'date'],
            'status' => ['nullable', 'boolean'],
            'regenerate' => ['nullable', 'boolean'],
        ]);

        if (filter_var($data['regenerate'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $token->key = $this->uniqueKey();
        }

        foreach (['name', 'quota_limit', 'rpm_limit', 'tpm_limit', 'concurrency_limit', 'allowed_models', 'allowed_ips', 'expires_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $token->{$field} = $data[$field];
            }
        }

        if (array_key_exists('allowed_tools', $data)) {
            $token->allowed_tools = json_encode(
                $this->normalizeTools($data['allowed_tools'] ?? [], $tools),
                JSON_UNESCAPED_UNICODE
            );
        }

        if (array_key_exists('unlimited', $data)) {
            $token->unlimited = filter_var($data['unlimited'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('status', $data)) {
            $token->status = filter_var($data['status'], FILTER_VALIDATE_BOOLEAN);
        }

        if (! $token->unlimited && ! $token->quota_limit) {
            return response()->json(['message' => '限定额度时必须填写额度上限'], 422);
        }

        $token->save();

        return response()->json(['data' => $token->fresh()->toAdminArray(), 'message' => '令牌已更新']);
    }

    public function destroy(Request $request, Token $token): JsonResponse
    {
        $this->authorizeToken($request, $token);
        $token->delete();

        return response()->json(['message' => '令牌已删除']);
    }

    private function authorizeToken(Request $request, Token $token): void
    {
        $user = $request->attributes->get('auth_user');

        if (! $user->isAdmin() && $token->user_id !== $user->id) {
            abort(response()->json(['message' => '无权操作该令牌'], 403));
        }
    }

    private function normalizeTools(array $values, ToolRegistry $registry): array
    {
        $allowed = $registry->keys();

        return array_values(array_unique(array_filter(
            array_map(fn ($value): string => trim((string) $value), $values),
            fn (string $value): bool => in_array($value, $allowed, true)
        )));
    }

    private function uniqueKey(): string
    {
        do {
            $key = Token::generateKey();
        } while (Token::query()->where('key', $key)->exists());

        return $key;
    }
}
