<?php

use App\Http\Controllers\Api\VillageController;
use App\Http\Controllers\Settings\ChatControlController;
use App\Http\Controllers\Settings\ItemMasterController;
use App\Http\Controllers\Settings\LoginBonusController;
use App\Http\Controllers\Settings\ShopBundleController;
use App\Http\Controllers\Settings\ShopGachaController;
use App\Http\Controllers\Settings\TerrainHarvestController;
use App\Http\Middleware\AuthenticateSettings;
use App\Models\Prefecture;
use App\Models\Terrain;
use Illuminate\Support\Facades\Route;

Route::prefix('settings')->name('settings.')->middleware(AuthenticateSettings::class)->group(function () {
    Route::view('/', 'settings.index')->name('index');
    Route::get('/shop-gachas', [ShopGachaController::class, 'index'])->name('gachas.index');
    Route::get('/shop-gachas/create', [ShopGachaController::class, 'form'])->name('gachas.create');
    Route::post('/shop-gachas', [ShopGachaController::class, 'save'])->name('gachas.store');
    Route::get('/shop-gachas/{gacha}', [ShopGachaController::class, 'form'])->whereNumber('gacha')->name('gachas.edit');
    Route::put('/shop-gachas/{gacha}', [ShopGachaController::class, 'save'])->whereNumber('gacha')->name('gachas.update');
    Route::get('/items', [ItemMasterController::class, 'index'])->name('items.index');
    Route::get('/login-bonuses', [LoginBonusController::class, 'index'])->name('login-bonuses.index');
    Route::put('/login-bonuses', [LoginBonusController::class, 'save'])->name('login-bonuses.save');
    Route::delete('/login-bonuses', [LoginBonusController::class, 'remove'])->name('login-bonuses.remove');
    Route::get('/shop-bundles', [ShopBundleController::class, 'index'])->name('bundles.index');
    Route::get('/shop-bundles/create', [ShopBundleController::class, 'form'])->name('bundles.create');
    Route::post('/shop-bundles', [ShopBundleController::class, 'save'])->name('bundles.store');
    Route::get('/shop-bundles/{bundle}', [ShopBundleController::class, 'form'])->whereNumber('bundle')->name('bundles.edit');
    Route::put('/shop-bundles/{bundle}', [ShopBundleController::class, 'save'])->whereNumber('bundle')->name('bundles.update');
    Route::get('/terrain-harvest', [TerrainHarvestController::class, 'index'])->name('terrain-harvest.index');
    Route::put('/terrain-harvest/{terrain}', [TerrainHarvestController::class, 'update'])->name('terrain-harvest.update');
    Route::put('/items/{item}/price', [ItemMasterController::class, 'updatePrice'])->whereNumber('item')->name('items.price');
    Route::put('/items/{item}/discardable', [ItemMasterController::class, 'updateDiscardable'])->whereNumber('item')->name('items.discardable');
    Route::view('/spirit-tree-sizes', 'settings.spirit-tree-sizes')->name('spirit-tree-sizes');
    Route::get('/chat-control', [ChatControlController::class, 'index'])->name('chat-control.index');
    Route::put('/chat-control/{user}', [ChatControlController::class, 'update'])->whereNumber('user')->name('chat-control.update');
    Route::delete('/chat-control/{user}', [ChatControlController::class, 'destroy'])->whereNumber('user')->name('chat-control.destroy');
    Route::redirect('/map-setting', '/settings/villages');
    Route::get('/villages', function () {
        return view('settings.villages', [
            'prefectures' => Prefecture::ordered()->get(['id', 'name']),
            // 一括変更でも、選択先の地形を継承した結果が入村不可になるか画面で判定する。
            'terrains' => Terrain::orderBy('sort_order')->orderBy('code')->get(['code', 'name', 'is_developable']),
        ]);
    })->name('villages');
    // 村ごとの入村設定は Basic 認証と web の CSRF 保護を通す。
    Route::get('/api/villages', [VillageController::class, 'getVillageSettings']);
    Route::patch('/api/villages/{hex}/developability', [VillageController::class, 'updateDevelopability']);
    Route::post('/api/villages', [VillageController::class, 'saveVillages']);

    // 未登録の設定URLがゲームSPAに流れないようにする。
    Route::any('/{path}', fn () => abort(404))->where('path', '.*');
});
