<?php

namespace App\Http\Controllers;

use App\Features\Client\GameImage\Services\GameImageHistoryCleanupService;
use App\Features\Client\GamePassword\Services\GamePasswordHistoryCleanupService;
use App\Features\Client\GameVerification\Services\GameVerificationHistoryCleanupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class GameHistoryPruneController extends Controller
{
    public function __invoke(
        Request $request,
        GameImageHistoryCleanupService $images,
        GamePasswordHistoryCleanupService $passwords,
        GameVerificationHistoryCleanupService $verifications,
    ): JsonResponse {
        $key = (string) config('services.internal_cron.key', '');
        if (trim($key) === '') {
            return response()->json(['message' => 'Chưa cấu hình AUTOCRON_INTERNAL_KEY.'], 503);
        }
        $provided = (string) ($request->header('X-Cron-Key') ?? $request->bearerToken() ?? '');
        if ($provided === '' || ! hash_equals($key, $provided)) {
            return response()->json(['message' => 'Khóa cron không hợp lệ.'], 401);
        }

        $lock = Cache::lock('nro:game-history-retention', 300);
        if (! $lock->get()) {
            return response()->json(['message' => 'Tác vụ xoá lịch sử game đang chạy.'], 409, ['Retry-After' => '60']);
        }

        try {
            return response()->json(['status' => true, 'data' => [
                'retention_days' => 30,
                'game_image' => $images->clear(30),
                'game_password' => $passwords->clear(30),
                'game_verification' => $verifications->clear(30),
            ]], 200, ['Cache-Control' => 'no-store']);
        } finally {
            $lock->release();
        }
    }
}
