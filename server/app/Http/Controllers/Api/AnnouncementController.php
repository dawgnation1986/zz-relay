<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AnnouncementController extends Controller
{
    public function publicIndex(): JsonResponse
    {
        $rows = Announcement::visible()->limit(10)->get()->map->toApiArray();

        return response()->json(['data' => $rows]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');
        $query = Announcement::visible();
        $type = (string) $request->query('type', '');

        if (in_array($type, ['notice', 'update', 'maintenance'], true)) {
            $query->where('type', $type);
        }

        $rows = $query->limit(100)->get();
        $readIds = AnnouncementRead::query()
            ->where('user_id', $user->id)
            ->whereIn('announcement_id', $rows->pluck('id'))
            ->pluck('announcement_id')
            ->all();
        $readIds = array_map('intval', $readIds);

        $data = $rows->map(function (Announcement $item) use ($readIds) {
            return array_merge($item->toApiArray(), ['read' => in_array($item->id, $readIds, true)]);
        });
        $unreadCount = $data->where('read', false)->count();

        if ($request->query('status') === 'unread') {
            $data = $data->where('read', false)->values();
        }

        return response()->json([
            'data' => $data,
            'unread_count' => $unreadCount,
        ]);
    }

    public function markRead(Request $request, Announcement $announcement): JsonResponse
    {
        abort_unless(Announcement::visible()->whereKey($announcement->id)->exists(), 404);

        $user = $request->attributes->get('auth_user');
        AnnouncementRead::query()->firstOrCreate(
            ['announcement_id' => $announcement->id, 'user_id' => $user->id],
            ['read_at' => now()]
        );

        return response()->json(['message' => '已读']);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $query = Announcement::query()->latest('id');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(fn ($q) => $q->where('title', 'like', "%{$search}%")->orWhere('content', 'like', "%{$search}%"));
        }
        if ($request->filled('status')) {
            $query->where('status', (bool) $request->query('status'));
        }

        $paginator = $query->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'data' => collect($paginator->items())->map->toApiArray(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'summary' => [
                'total' => Announcement::query()->count(),
                'active' => Announcement::visible()->count(),
                'pinned' => Announcement::query()->where('pinned', true)->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['created_by'] = $request->attributes->get('auth_user')->id;

        $announcement = Announcement::query()->create($data);

        return response()->json(['data' => $announcement->toApiArray(), 'message' => '公告已创建'], 201);
    }

    public function update(Request $request, Announcement $announcement): JsonResponse
    {
        $announcement->update($this->validated($request));

        return response()->json(['data' => $announcement->fresh()->toApiArray(), 'message' => '公告已更新']);
    }

    public function destroy(Announcement $announcement): JsonResponse
    {
        $announcement->delete();

        return response()->json(['message' => '公告已删除']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'content' => ['required', 'string', 'max:20000'],
            'type' => ['required', Rule::in(['notice', 'update', 'maintenance'])],
            'pinned' => ['nullable', 'boolean'],
            'status' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        $data['pinned'] = (bool) ($data['pinned'] ?? false);
        $data['status'] = (bool) ($data['status'] ?? true);

        return $data;
    }
}
