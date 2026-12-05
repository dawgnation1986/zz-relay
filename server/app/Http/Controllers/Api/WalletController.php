<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WalletTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function transactions(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');
        $paginator = WalletTransaction::query()
            ->with('operator')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 30))));

        return response()->json([
            'data' => collect($paginator->items())->map->toApiArray(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }
}
