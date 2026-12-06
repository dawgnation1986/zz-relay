<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WebSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlaygroundController extends Controller
{
    public function webSearch(Request $request, WebSearchService $search): JsonResponse
    {
        $data = $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:200'],
        ]);

        try {
            $results = $search->search($data['query'], 5);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => '联网搜索暂时不可用，请稍后再试。',
                'error' => $e->getMessage(),
            ], 502);
        }

        return response()->json([
            'data' => $results,
            'provider' => 'bing',
            'query' => $data['query'],
        ]);
    }
}
