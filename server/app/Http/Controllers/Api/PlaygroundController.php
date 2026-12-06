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
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $latitude = isset($data['latitude']) ? (float) $data['latitude'] : null;
        $longitude = isset($data['longitude']) ? (float) $data['longitude'] : null;

        try {
            $results = $search->search($data['query'], 5, $latitude, $longitude);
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
