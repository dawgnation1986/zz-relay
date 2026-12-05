<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PointTransaction;
use App\Services\PointsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PointsController extends Controller
{
    public function transactions(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');
        $paginator = PointTransaction::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate((int) $request->query('per_page', 30));

        return response()->json([
            'data' => collect($paginator->items())->map->toApiArray(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function convert(Request $request, PointsService $points): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'currency' => ['nullable', 'in:CNY,USD'],
        ]);

        try {
            $result = $points->convertFromBalance(
                $request->attributes->get('auth_user'),
                (float) $data['amount'],
                $data['currency'] ?? 'CNY'
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $user = $request->attributes->get('auth_user')->fresh();

        return response()->json([
            'message' => '已兑换 '.number_format($result['points']).' 奇点',
            'data' => [
                'points' => $result['points'],
                'point_balance' => $result['point_balance'],
                'balance' => $result['quota'],
            ],
            'user' => $user->toPublicArray(),
        ]);
    }
}
