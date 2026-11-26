<?php

use App\Features\Client\GameImage\Services\GameImageHistoryCleanupService;
use App\Models\GameImageAccount;
use App\Models\GamePasswordOrder;
use App\Models\GameVerificationOrder;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('services.internal_cron.key', 'private-cron-key');
    $this->freezeTime();
    Storage::fake('local');
    Storage::fake('game-image-uploads');
});

test('cron deletes expired history across all three tools and preserves recent and active work', function (): void {
    $owner = User::factory()->create();
    $wallet = Wallet::factory()->create(['user_id' => $owner->id, 'balance' => 12345]);
    $ledger = WalletTransaction::factory()->create(['wallet_id' => $wallet->id]);
    $expired = [];
    foreach ([GamePasswordOrder::class, GameVerificationOrder::class] as $model) {
        $old = $model::factory()->create(['user_id' => $owner->id, 'status' => 'success', 'completed_at' => now()->subDays(30)->subSecond()]);
        $model::factory()->create(['user_id' => $owner->id, 'status' => 'error', 'completed_at' => now()->subDays(31)]);
        foreach ([now()->subDays(30), now()->subDays(29)] as $completedAt) {
            $model::factory()->create(['user_id' => $owner->id, 'status' => 'success', 'completed_at' => $completedAt]);
        }
        $model::factory()->create(['user_id' => $owner->id, 'status' => 'pending', 'created_at' => now()->subDays(40)]);
        $model::factory()->create(['user_id' => $owner->id, 'status' => 'success', 'completed_at' => null]);
        $model::factory()->create(['user_id' => $owner->id, 'status' => 'error', 'completed_at' => now()->subDays(40), 'active_key' => Str::uuid()->toString()]);
        $expired[$model] = $old;
    }
    foreach (['success', 'error', 'cancelled'] as $status) {
        GameImageAccount::factory()->create(['user_id' => $owner->id, 'status' => $status, 'completed_at' => now()->subDays(31)]);
    }
    foreach (['pending', 'processing', 'paused'] as $status) {
        GameImageAccount::factory()->create(['user_id' => $owner->id, 'status' => $status, 'completed_at' => now()->subDays(40)]);
    }
    GameImageAccount::factory()->create(['user_id' => $owner->id, 'status' => 'success', 'completed_at' => now()->subDays(30)]);
    GameImageAccount::factory()->create(['user_id' => $owner->id, 'status' => 'success', 'completed_at' => null]);

    $this->withToken('private-cron-key')->postJson(route('nro.game-history.prune'), ['older_than_days' => 0])
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.retention_days', 30)
        ->assertJsonPath('data.game_image', ['deleted' => 3, 'has_more' => false])
        ->assertJsonPath('data.game_password', ['deleted' => 2, 'has_more' => false])
        ->assertJsonPath('data.game_verification', ['deleted' => 2, 'has_more' => false]);

    expect(GameImageAccount::count())->toBe(5)->and(GamePasswordOrder::count())->toBe(5)->and(GameVerificationOrder::count())->toBe(5)
        ->and($wallet->fresh()->balance)->toBe(12345)->and($ledger->fresh())->not->toBeNull();
    foreach ($expired as $model => $old) {
        expect($old->fresh())->toBeNull();
        $table = $model === GamePasswordOrder::class ? 'game_password_pruned_requests' : 'game_verification_pruned_requests';
        expect(DB::table($table)->where('user_id', $owner->id)->where('request_id', $old->request_id)->exists())->toBeTrue();
    }
    $this->postJson(route('nro.game-history.prune'))->assertOk()->assertJsonPath('data.game_image.deleted', 0)
        ->assertJsonPath('data.game_password.deleted', 0)->assertJsonPath('data.game_verification.deleted', 0);
});

test('cron removes capture files previews and logs on both storage disks', function (string $disk): void {
    $account = GameImageAccount::factory()->create(['status' => 'success', 'completed_at' => now()->subDays(31)]);
    $directory = $disk === 'local' ? 'game-images/'.$account->id.'/captures/'.Str::uuid()
        : 'character/account-'.$account->id.'-v1-'.Str::uuid();
    $preview = 'game-images/'.$account->id.'/previews/preview.png';
    $account->forceFill(['capture_disk' => $disk, 'capture_directory' => $directory, 'preview_path' => $preview])->save();
    $account->captureLogs()->create(['client_log_id' => (string) Str::uuid(), 'capture_version' => 1, 'message' => 'Done', 'level' => 'info', 'occurred_at' => now()]);
    Storage::disk($disk)->put($directory.'/nested/panel.png', 'image');
    Storage::disk($disk)->put('other/keep.png', 'keep');
    Storage::disk('local')->put($preview, 'preview');

    $this->withHeader('X-Cron-Key', 'private-cron-key')->postJson(route('nro.game-history.prune'))->assertOk()
        ->assertJsonPath('data.game_image.deleted', 1);

    Storage::disk($disk)->assertMissing($directory.'/nested/panel.png');
    Storage::disk($disk)->assertExists('other/keep.png');
    Storage::disk('local')->assertMissing($preview);
    expect($account->fresh())->toBeNull()->and($account->captureLogs()->count())->toBe(0);
})->with(['local', 'game-image-uploads']);

test('cron rejects absent wrong and query string credentials without deleting data', function (?string $key): void {
    $account = GameImageAccount::factory()->create(['status' => 'success', 'completed_at' => now()->subDays(31)]);
    if ($key !== null) {
        $this->withHeader('X-Cron-Key', $key);
    }
    $this->postJson(route('nro.game-history.prune', ['key' => 'private-cron-key']))->assertUnauthorized();
    expect($account->fresh())->not->toBeNull();
})->with([null, 'wrong-key']);

test('cron requires a configured key and only accepts post requests', function (): void {
    config()->set('services.internal_cron.key', '');
    $this->withToken('private-cron-key')->postJson(route('nro.game-history.prune'))->assertStatus(503);
    $this->getJson(route('nro.game-history.prune'))->assertMethodNotAllowed();
});

test('cron prevents overlap and releases its lock after success', function (): void {
    $lock = Cache::lock('nro:game-history-retention', 300);
    expect($lock->get())->toBeTrue();
    $this->withHeader('X-Cron-Key', 'private-cron-key')->postJson(route('nro.game-history.prune'))->assertConflict()->assertHeader('Retry-After', '60');
    $lock->release();
    $this->postJson(route('nro.game-history.prune'))->assertOk();
    expect($lock->get())->toBeTrue();
    $lock->release();
});

test('failed pruning releases the cron lock', function (): void {
    $this->mock(GameImageHistoryCleanupService::class)->shouldReceive('clear')->with(30)->once()->andThrow(new RuntimeException('Storage unavailable'));
    $this->withoutExceptionHandling();
    expect(fn () => $this->withToken('private-cron-key')->postJson(route('nro.game-history.prune')))->toThrow(RuntimeException::class);
    $lock = Cache::lock('nro:game-history-retention', 300);
    expect($lock->get())->toBeTrue();
    $lock->release();
});

test('image cleanup is bounded and reports remaining expired accounts', function (): void {
    $owner = User::factory()->create();
    GameImageAccount::factory()->count(101)->create(['user_id' => $owner->id, 'status' => 'success', 'completed_at' => now()->subDays(31)]);
    expect(app(GameImageHistoryCleanupService::class)->clear(30))->toBe(['deleted' => 100, 'has_more' => true]);
    expect(app(GameImageHistoryCleanupService::class)->clear(30))->toBe(['deleted' => 1, 'has_more' => false]);
});

test('image cleanup refuses paths belonging to other accounts and retains the record for retry', function (): void {
    $account = GameImageAccount::factory()->create(['status' => 'success', 'completed_at' => now()->subDays(31)]);
    $account->forceFill(['capture_disk' => 'local', 'capture_directory' => 'game-images/999999/captures/other'])->save();
    Storage::disk('local')->put('game-images/999999/captures/other/panel.png', 'keep');
    expect(fn () => app(GameImageHistoryCleanupService::class)->clear(30))->toThrow(RuntimeException::class);
    expect($account->fresh())->not->toBeNull();
    Storage::disk('local')->assertExists('game-images/999999/captures/other/panel.png');
});

test('image cleanup retains the account when capture deletion fails and can retry missing files', function (): void {
    $account = GameImageAccount::factory()->create(['status' => 'success', 'completed_at' => now()->subDays(31)]);
    $directory = 'game-images/'.$account->id.'/captures/'.Str::uuid();
    $account->forceFill(['capture_directory' => $directory])->save();
    $storage = Storage::disk('local');
    $failing = Mockery::mock(Filesystem::class);
    $failing->shouldReceive('directoryExists')->with($directory)->once()->andReturnTrue();
    $failing->shouldReceive('deleteDirectory')->with($directory)->once()->andReturnFalse();
    Storage::shouldReceive('disk')->with('local')->once()->andReturn($failing);
    expect(fn () => app(GameImageHistoryCleanupService::class)->clear(30))->toThrow(RuntimeException::class);
    expect($account->fresh())->not->toBeNull();
    Storage::shouldReceive('disk')->with('local')->once()->andReturn($storage);
    expect(app(GameImageHistoryCleanupService::class)->clear(30))->toBe(['deleted' => 1, 'has_more' => false]);
});
