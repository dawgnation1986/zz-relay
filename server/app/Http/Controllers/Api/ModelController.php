<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ModelPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ModelController extends Controller
{
    public function available(Request $request): JsonResponse
    {
        $channels = Channel::query()->where('status', true)->get();

        $prices = ModelPrice::query()
            ->where('enabled', true)
            ->orderBy('model')
            ->get()
            ->filter(fn (ModelPrice $price) => $channels->contains(fn (Channel $channel) => $channel->supportsModel($price->model)))
            ->values()
            ->map(fn (ModelPrice $price) => $price->toApiArray());

        return response()->json(['data' => $prices]);
    }
}
