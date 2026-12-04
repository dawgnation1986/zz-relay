<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AuditLog::query()->orderByDesc('id');

        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q->where('action', 'like', '%'.$search.'%')
                ->orWhere('detail', 'like', '%'.$search.'%'));
        }

        $paginator = $query->paginate((int) $request->query('per_page', 30));

        return response()->json([
            'data' => collect($paginator->items())->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'user_id' => $log->user_id,
                'action' => $log->action,
                'detail' => $log->detail,
                'ip' => $log->ip,
                'created_at' => optional($log->created_at)->toDateTimeString(),
            ]),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }
}
