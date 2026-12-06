<?php

use App\Http\Controllers\Api\VillageController;
use App\Http\Controllers\Settings\ChatControlController;
use App\Http\Controllers\Settings\ItemMasterController;
use App\Http\Controllers\Settings\TerrainHarvestController;
use App\Http\Middleware\AuthenticateSettings;
use App\Models\Prefecture;
use App\Models\Terrain;
use Illuminate\Support\Facades\Route;

Route::prefix('settings')->name('settings.')->middleware(AuthenticateSettings::class)->group(function () {
    Route::view('/', 'settings.index')->name('index');
    Route::get('/items', [ItemMasterController::class, 'index'])->name('items.index');
    Route::get('/terrain-harvest', [TerrainHarvestController::class, 'index'])->name('terrain-harvest.index');
    Route::put('/terrain-harvest/{terrain}', [TerrainHarvestController::class, 'update'])->name('terrain-harvest.update');
    Route::put('/items/{item}/price', [ItemMasterController::class, 'updatePrice'])->whereNumber('item')->name('items.price');
    Route::view('/spirit-tree-sizes', 'settings.spirit-tree-sizes')->name('spirit-tree-sizes');
    Route::get('/chat-control', [ChatControlController::class, 'index'])->name('chat-control.index');
    Route::put('/chat-control/{user}', [ChatControlController::class, 'update'])->whereNumber('user')->name('chat-control.update');
    Route::delete('/chat-control/{user}', [ChatControlController::class, 'destroy'])->whereNumber('user')->name('chat-control.destroy');
    Route::redirect('/map-setting', '/settings/villages');
    Route::get('/villages', function () {
        return view('settings.villages', [
            'prefectures' => Prefecture::ordered()->get(['id', 'name']),
            'terrains' => Terrain::orderBy('sort_order')->orderBy('code')->get(['code', 'name']),
        ]);
    })->name('villages');
    Route::get('/api/villages', [VillageController::class, 'getRegistedVillages']);
    Route::post('/api/villages', [VillageController::class, 'saveVillages']);

    // 未登録の設定URLがゲームSPAに流れないようにする。
    Route::any('/{path}', fn () => abort(404))->where('path', '.*');
});
