<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->withCount('tokens');

        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q->where('username', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
        }

        if ($request->filled('role')) {
            $query->where('role', $request->query('role'));
        }

        $paginator = $query->orderByDesc('id')->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'data' => collect($paginator->items())->map(fn (User $user) => array_merge($user->toPublicArray(), [
                'tokens_count' => $user->tokens_count,
            ])),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function export(Request $request)
    {
        $query = User::query()->withCount('tokens');

        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q->where('username', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
        }

        if ($request->filled('role')) {
            $query->where('role', $request->query('role'));
        }

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ID', '用户名', '邮箱', '角色', '分组', '余额额度', '已用额度', '令牌数', '状态', '注册时间']);
            $query->orderByDesc('id')->chunk(300, function ($users) use ($out) {
                foreach ($users as $user) {
                    fputcsv($out, [
                        $user->id,
                        $user->username,
                        $user->email,
                        $user->role === 'admin' ? '管理员' : '普通用户',
                        $user->group,
                        $user->quota,
                        $user->used_quota,
                        $user->tokens_count,
                        $user->status ? '启用' : '禁用',
                        $user->created_at?->toDateTimeString(),
                    ]);
                }
            });
            fclose($out);
        }, 'zz-relay-users-'.date('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'min:3', 'max:24', 'regex:/^[A-Za-z0-9_\-]+$/', 'unique:users,username'],
            'email' => ['nullable', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'max:64'],
            'role' => ['required', Rule::in(['admin', 'user'])],
            'group' => ['nullable', 'string', 'max:40'],
            'quota' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', 'boolean'],
        ]);

        $user = User::query()->create([
            'username' => $data['username'],
            'email' => $data['email'] ?? null,
            'password' => $data['password'],
            'role' => $data['role'],
            'group' => $data['group'] ?? 'default',
            'quota' => (int) ($data['quota'] ?? 0),
            'status' => $data['status'] ?? true,
        ]);

        return response()->json(['data' => $user->toPublicArray(), 'message' => '用户已创建'], 201);
    }

    public function show(User $user): JsonResponse
    {
        return response()->json(['data' => $user->toPublicArray()]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:120', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:6', 'max:64'],
            'role' => ['nullable', Rule::in(['admin', 'user'])],
            'group' => ['nullable', 'string', 'max:40'],
            'quota' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', 'boolean'],
        ]);

        $me = $request->attributes->get('auth_user');

        if ($user->id === $me->id && isset($data['role']) && $data['role'] !== 'admin') {
            return response()->json(['message' => '不能取消自己的管理员身份'], 422);
        }

        if ($user->id === $me->id && isset($data['status']) && ! filter_var($data['status'], FILTER_VALIDATE_BOOLEAN)) {
            return response()->json(['message' => '不能禁用自己'], 422);
        }

        foreach (['email', 'password', 'role', 'group', 'quota'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $user->{$field} = $data[$field];
            }
        }

        if (array_key_exists('status', $data) && $data['status'] !== null) {
            $user->status = filter_var($data['status'], FILTER_VALIDATE_BOOLEAN);
        }

        $user->save();

        return response()->json(['data' => $user->fresh()->toPublicArray(), 'message' => '用户已更新']);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $me = $request->attributes->get('auth_user');

        if ($user->id === $me->id) {
            return response()->json(['message' => '不能删除自己'], 422);
        }

        if ($user->isAdmin() && User::query()->where('role', 'admin')->count() <= 1) {
            return response()->json(['message' => '至少保留一名管理员'], 422);
        }

        $user->delete();

        return response()->json(['message' => '用户已删除']);
    }

    public function adjustQuota(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'delta' => ['required', 'integer'],
        ]);

        $quota = max(0, (int) $user->quota + (int) $data['delta']);
        $user->forceFill(['quota' => $quota])->save();

        return response()->json(['data' => $user->fresh()->toPublicArray(), 'message' => '额度已调整']);
    }
}
