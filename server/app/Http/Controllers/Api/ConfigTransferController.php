<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ConfigTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConfigTransferController extends Controller
{
    public function __construct(private readonly ConfigTransferService $transfer)
    {
    }

    public function export(): JsonResponse
    {
        $data = $this->transfer->export();
        $filename = 'zz-relay-config-'.now()->format('Ymd-His').'.json';

        return response()
            ->json($data, 200, [
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'no-store, no-cache',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->json()->all();

        if ($data === [] && $request->hasFile('file')) {
            $file = $request->file('file');
            if (! $file->isValid() || $file->getSize() > 10 * 1024 * 1024) {
                return response()->json(['message' => '配置文件无效或超过 10MB'], 422);
            }
            $data = json_decode((string) file_get_contents($file->getRealPath()), true);
        }

        if (! is_array($data) || $data === []) {
            return response()->json(['message' => '没有收到有效的配置 JSON'], 422);
        }

        try {
            $counts = $this->transfer->import($data);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => '导入失败：'.$e->getMessage()], 500);
        }

        return response()->json([
            'message' => '配置导入完成',
            'counts' => $counts,
        ]);
    }
}
