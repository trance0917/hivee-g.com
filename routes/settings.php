<?php

use App\Http\Controllers\Api\VillageController;
use App\Http\Middleware\AuthenticateSettings;
use App\Models\Prefecture;
use App\Models\Terrain;
use Illuminate\Support\Facades\Route;

Route::prefix('settings')->name('settings.')->middleware(AuthenticateSettings::class)->group(function () {
    Route::view('/', 'settings.index')->name('index');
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
