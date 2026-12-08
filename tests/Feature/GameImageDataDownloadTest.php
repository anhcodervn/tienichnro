<?php

use App\Features\Client\GameImage\Services\GameImageAssetService;
use App\Models\GameImageAccount;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('source download sends the complete ZIP with every captured file', function (string $disk, string $route): void {
    Storage::fake('local');
    Storage::fake('game-image-uploads');
    $owner = User::factory()->create();
    $files = array_fill_keys(GameImageAssetService::PANELS, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aJXkAAAAASUVORK5CYII='));
    $files['details/item-0001.png'] = $files['bag.png'];
    $files['listItem.json'] = '{"items":[1,2,3]}';
    $files['metadata.json'] = '{"cName":"Hero"}';
    $files['capture.txt'] = 'Full capture';
    $account = GameImageAccount::factory()->create([
        'user_id' => $owner->id, 'status' => 'success', 'capture_disk' => $disk,
        'capture_directory' => 'Hero/capture', 'capture_files' => array_keys($files),
    ]);
    foreach ($files as $name => $content) {
        Storage::disk($disk)->put($account->capture_directory.'/'.$name, $content);
    }
    $viewer = $route === 'admin.game-image.download-data' ? User::factory()->create(['role' => 'admin']) : $owner;
    $expectedPath = $route === 'admin.game-image.download-data'
        ? '/api/admin-api/game-image/accounts/'.$account->id.'/data'
        : '/ghep-anh-game/'.$account->id.'/du-lieu';
    expect(route($route, $account, false))->toBe($expectedPath);
    $response = $this->actingAs($viewer)->get(route($route, $account))->assertOk()
        ->assertDownload('nro-account-'.$account->id.'-data.zip');
    $path = $response->baseResponse->getFile()->getPathname();
    $expected = file_get_contents($path);
    expect((int) $response->headers->get('Content-Length'))->toBe(strlen($expected));
    ob_start();
    try {
        $response->baseResponse->sendContent();
        $downloaded = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    expect($downloaded)->toBe($expected)->and(is_file($path))->toBeFalse();
    $downloadPath = Storage::disk('local')->path('received-'.Str::uuid().'.zip');
    file_put_contents($downloadPath, $downloaded);
    $zip = new PharData($downloadPath);
    expect($zip->count())->toBe(count($files) + 1);
    foreach ($files as $name => $content) {
        expect($zip[$name]->getContent())->toBe($content);
    }
    expect(json_decode($zip['_account.json']->getContent(), true, flags: JSON_THROW_ON_ERROR)['files'])->toBe(array_keys($files));
})->with(['local', 'game-image-uploads'])->with(['tools.game-image.download-data', 'admin.game-image.download-data']);

test('legacy ZIP download URLs remain protected and supported', function (string $route): void {
    Storage::fake('local');
    $account = GameImageAccount::factory()->create([
        'status' => 'success', 'capture_directory' => 'capture', 'capture_files' => ['listItem.json'],
    ]);
    Storage::disk('local')->put('capture/listItem.json', '{}');
    $url = route($route, $account).'.zip';
    $this->getJson($url)->assertUnauthorized();
    $this->actingAs(User::factory()->create())->getJson($url)
        ->assertStatus($route === 'admin.game-image.download-data' ? 403 : 404);
    $viewer = $route === 'admin.game-image.download-data' ? User::factory()->create(['role' => 'admin']) : $account->user;
    $response = $this->actingAs($viewer)->get($url)->assertOk()
        ->assertDownload('nro-account-'.$account->id.'-data.zip');
    $path = $response->baseResponse->getFile()->getPathname();
    unlink($path);
})->with(['tools.game-image.download-data', 'admin.game-image.download-data']);
