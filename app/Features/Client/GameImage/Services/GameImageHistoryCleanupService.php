<?php

namespace App\Features\Client\GameImage\Services;

use App\Models\GameImageAccount;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class GameImageHistoryCleanupService
{
    /** @return array{deleted: int, has_more: bool} */
    public function clear(int $olderThanDays): array
    {
        $cutoff = now()->subDays($olderThanDays);
        $candidates = $this->eligible($cutoff)->orderBy('id')->limit(100)->get(['id', 'user_id']);
        $deleted = 0;

        foreach ($candidates as $candidate) {
            $deleted += DB::transaction(function () use ($candidate, $cutoff): int {
                if (! User::query()->lockForUpdate()->find($candidate->user_id)) {
                    return 0;
                }
                $account = $this->eligible($cutoff)->whereKey($candidate->id)->lockForUpdate()->first();
                if ($account === null) {
                    return 0;
                }

                $this->deleteAssets($account);
                $account->delete();

                return 1;
            }, 3);
        }

        return ['deleted' => $deleted, 'has_more' => $this->eligible($cutoff)->exists()];
    }

    private function eligible(CarbonInterface $cutoff): Builder
    {
        return GameImageAccount::query()->whereIn('status', ['success', 'error', 'cancelled'])
            ->whereNotNull('completed_at')->where('completed_at', '<', $cutoff);
    }

    private function deleteAssets(GameImageAccount $account): void
    {
        $disk = $account->capture_disk ?? 'local';
        $directory = $account->capture_directory;
        if ($directory !== null) {
            $valid = ! str_contains($directory, '..') && ! str_contains($directory, '\\') &&
                (($disk === 'local' && str_starts_with($directory, 'game-images/'.$account->id.'/captures/')) ||
                ($disk === 'game-image-uploads' && preg_match('~\A[\p{L}\p{N}_-]+/account-'.$account->id.'-v\d+-[a-f0-9-]+\z~u', $directory)));
            if (! $valid) {
                throw new RuntimeException('Đường dẫn ảnh chụp không hợp lệ cho account #'.$account->id);
            }
            $storage = Storage::disk($disk);
            if ($storage->directoryExists($directory) && ! $storage->deleteDirectory($directory)) {
                throw new RuntimeException('Không xoá được ảnh chụp của account #'.$account->id);
            }
        }

        $preview = $account->preview_path;
        if ($preview !== null) {
            if (! str_starts_with($preview, 'game-images/'.$account->id.'/previews/') || str_contains($preview, '..') || str_contains($preview, '\\')) {
                throw new RuntimeException('Đường dẫn ảnh ghép không hợp lệ cho account #'.$account->id);
            }
            $storage = Storage::disk('local');
            if ($storage->exists($preview) && ! $storage->delete($preview)) {
                throw new RuntimeException('Không xoá được ảnh ghép của account #'.$account->id);
            }
        }
    }
}
