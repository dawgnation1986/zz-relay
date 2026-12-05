<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RedemptionCode;
use App\Models\User;
use App\Services\PointsService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CodeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = RedemptionCode::query()->with('user');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status') === 'used');
        }

        if ($search = $request->query('search')) {
            $query->where('code', 'like', '%'.$search.'%');
        }

        $paginator = $query->orderByDesc('id')->paginate((int) $request->query('per_page', 30));

        return response()->json([
            'data' => collect($paginator->items())->map->toApiArray(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'quota' => ['required', 'integer', 'min:1'],
            'reward_type' => ['nullable', 'in:balance,points'],
            'count' => ['required', 'integer', 'min:1', 'max:100'],
            'remark' => ['nullable', 'string', 'max:100'],
        ]);

        $codes = [];
        $admin = $request->attributes->get('auth_user');

        DB::transaction(function () use ($data, &$codes, $admin) {
            for ($i = 0; $i < (int) $data['count']; $i++) {
                $code = $this->uniqueCode();

                RedemptionCode::query()->create([
                    'code' => $code,
                    'quota' => (int) $data['quota'],
                    'reward_type' => $data['reward_type'] ?? 'balance',
                    'status' => false,
                    'created_by' => $admin->id,
                ]);

                $codes[] = $code;
            }
        });

        return response()->json([
            'codes' => $codes,
            'message' => '已生成 '.count($codes).' 个兑换码',
        ], 201);
    }

    public function destroy(RedemptionCode $code): JsonResponse
    {
        if ($code->status) {
            return response()->json(['message' => '已使用的兑换码不能删除'], 422);
        }

        $code->delete();

        return response()->json(['message' => '兑换码已删除']);
    }

    public function redeem(Request $request, PointsService $points, WalletService $wallet): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
        ]);

        $user = $request->attributes->get('auth_user');

        $result = DB::transaction(function () use ($data, $user) {
            $code = RedemptionCode::query()->where('code', strtoupper(trim($data['code'])))->lockForUpdate()->first();

            if (! $code) {
                return ['ok' => false, 'message' => '兑换码不存在'];
            }

            if ($code->status) {
                return ['ok' => false, 'message' => '兑换码已被使用'];
            }

            $code->forceFill([
                'status' => true,
                'used_by' => $user->id,
                'used_at' => now(),
            ])->save();

            $rewardType = $code->reward_type ?: 'balance';
            if ($rewardType === 'points') {
                $points->grant(
                    $user,
                    (int) $code->quota,
                    'redeem',
                    '兑换码 '.$code->code,
                    null,
                    'redeem:'.$code->id.':points',
                    'redemption_code',
                    $code->id
                );
            } else {
                $wallet->credit(
                    $user,
                    (int) $code->quota,
                    'redeem',
                    'redemption_code',
                    $code->id,
                    '兑换码 '.$code->code,
                    null,
                    'redeem:'.$code->id.':balance'
                );
            }

            return ['ok' => true, 'quota' => (int) $code->quota, 'reward_type' => $rewardType];
        });

        if (! $result['ok']) {
            return response()->json(['message' => $result['message']], 422);
        }

        $fresh = $user->fresh();

        $isPoints = ($result['reward_type'] ?? 'balance') === 'points';

        return response()->json([
            'message' => $isPoints
                ? '兑换成功，获得 '.number_format($result['quota']).' 额度'
                : '兑换成功，余额增加 '.number_format($result['quota']).' 内部额度',
            'reward_type' => $result['reward_type'] ?? 'balance',
            'points' => (int) $fresh->points,
            'quota' => (int) $fresh->quota,
            'user' => $fresh->toPublicArray(),
        ]);
    }

    private function uniqueCode(): string
    {
        do {
            $raw = strtoupper(Str::random(16));
            $code = 'ZZ-'.substr($raw, 0, 4).'-'.substr($raw, 4, 4).'-'.substr($raw, 8, 4).'-'.substr($raw, 12, 4);
        } while (RedemptionCode::query()->where('code', $code)->exists());

        return $code;
    }
}
