<?php

use App\Http\Controllers\Api\VillageController;
use App\Http\Controllers\Settings\AnnouncementController;
use App\Http\Controllers\Settings\OperationsController;
use App\Http\Controllers\Settings\RewardsController;
use App\Http\Controllers\Settings\BossSettingsController;
use App\Http\Controllers\Settings\ChatControlController;
use App\Http\Controllers\Settings\ItemMasterController;
use App\Http\Controllers\Settings\LoginBonusController;
use App\Http\Controllers\Settings\ShopBundleController;
use App\Http\Controllers\Settings\GiftController;
use App\Http\Controllers\Settings\ShopGachaController;
use App\Http\Controllers\Settings\SpiritTreeController;
use App\Http\Controllers\Settings\BlessingRewardController;
use App\Http\Controllers\Settings\TerrainHarvestController;
use App\Http\Controllers\Settings\UserController;
use App\Http\Controllers\Settings\UserReportController;
use App\Http\Controllers\Settings\VillageDropController;
use App\Http\Middleware\AuthenticateSettings;
use App\Models\Prefecture;
use App\Models\Terrain;
use Illuminate\Support\Facades\Route;

Route::prefix('settings')->name('settings.')->middleware(AuthenticateSettings::class)->group(function () {
    Route::view('/', 'settings.index')->name('index');
    // 調査と報酬の設定も既存の管理認証とCSRF保護の内側に置く。
    Route::controller(OperationsController::class)->group(function () {
        Route::get('operations', 'index')->name('operations');
        Route::get('users/{id}', 'player')->whereNumber('id')->name('player');
        Route::get('purchases', 'transactions')->defaults('onlyPurchases', true)->name('purchases');
        Route::get('ledger', 'transactions')->name('ledger');
        Route::get('sales', 'sales')->name('sales');
        Route::get('support', 'support')->name('support');
        Route::patch('support/{id}', 'respond')->whereNumber('id')->name('respond');
    });
    // テンプレート保存と配布確定は別の操作として認証する。
    Route::controller(GiftController::class)->group(function () {
        Route::get('gifts', 'index')->name('gifts');
        Route::get('gifts/recipients', 'recipients')->name('gifts.recipients');
        Route::post('gifts/templates', 'template')->middleware('throttle:20,1,gift-template-')->name('gifts.template');
        Route::post('gifts/{id}/stop', 'stop')->whereNumber('id')->name('gifts.stop');
        Route::post('gifts', 'distribute')->middleware('throttle:20,1,distribute-')->name('distribute');
    });
    Route::controller(RewardsController::class)->group(function () {
        Route::get('treasures', 'treasures')->name('treasures');
        Route::post('treasures/{id?}', 'saveTreasure')->whereNumber('id')->name('treasures.save');
        Route::get('forge', 'forge')->name('forge');
        Route::patch('forge/{id}', 'cost')->whereNumber('id')->name('forge.cost');
    });
    // 記事の公開・取り下げは設定画面の認証とWebのCSRF検証を通す。
    Route::resource('announcements', AnnouncementController::class)
        ->only(['index', 'create', 'store', 'edit', 'update'])->whereNumber('announcement');
    // 全環境でBasic認証を必須とし、ログイン先の変更はCSRF保護されたPOSTだけで行う。
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
    Route::post('/users', [UserController::class, 'store'])->middleware('throttle:20,1,settings-users-')->block()->name('users.store');
    Route::post('/users/{user}/login', [UserController::class, 'login'])->whereNumber('user')
        ->middleware('throttle:30,1,settings-login-')->block()->name('users.login');
    Route::post('/users/leave', [UserController::class, 'leave'])->block()->name('users.leave');
    // 開催予約は既存の設定画面の管理者に限定。
    Route::get('/bosses', [BossSettingsController::class, 'index'])->name('bosses');
    // 設定の呼び出しとテンプレート保存は、出現登録と別の操作にする。
    Route::get('/bosses/form', [BossSettingsController::class, 'form'])->name('bosses.form');
    Route::get('/bosses/cells', [BossSettingsController::class, 'cells'])->name('bosses.cells');
    Route::post('/bosses/templates', [BossSettingsController::class, 'storeTemplate'])->name('bosses.templates.store');
    Route::post('/bosses', [BossSettingsController::class, 'store'])->name('bosses.store');
    Route::get('/shop-gachas', [ShopGachaController::class, 'index'])->name('gachas.index');
    Route::get('/shop-gachas/create', [ShopGachaController::class, 'form'])->name('gachas.create');
    Route::post('/shop-gachas', [ShopGachaController::class, 'save'])->name('gachas.store');
    Route::get('/shop-gachas/{gacha}', [ShopGachaController::class, 'form'])->whereNumber('gacha')->name('gachas.edit');
    Route::put('/shop-gachas/{gacha}', [ShopGachaController::class, 'save'])->whereNumber('gacha')->name('gachas.update');
    Route::get('/items', [ItemMasterController::class, 'index'])->name('items.index');
    // 未発見の品目も含む地形別の比較表は、管理認証内の閲覧専用ページに限定する。
    Route::get('/terrain-drops', [TerrainHarvestController::class, 'drops'])->name('terrain-drops.index');
    // 村の限定品は、選択した村と収穫方法の在庫だけを更新する。
    Route::get('/village-drops', [VillageDropController::class, 'index'])->name('village-drops.index');
    Route::put('/village-drops/{hex}/{source}', [VillageDropController::class, 'save'])
        ->where('hex', '[a-f0-9]{15}')->whereIn('source', ['fairy', 'gps'])->name('village-drops.save');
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
    // 精霊樹の成長条件は全村に影響するため、設定の認証とCSRF保護の内側でだけ変更する。
    Route::get('/spirit-tree', [SpiritTreeController::class, 'index'])->name('spirit-tree.index');
    // 祝福の累計はユーザー別。配布対象を変えず、段階ごとに品目だけを設定する。
    Route::get('/blessings', [BlessingRewardController::class, 'index'])->name('blessings.index');
    Route::put('/blessings/{threshold}', [BlessingRewardController::class, 'update'])->whereNumber('threshold')->name('blessings.update');
    Route::put('/spirit-tree/{level}', [SpiritTreeController::class, 'update'])->whereNumber('level')->name('spirit-tree.update');
    // 個人チャットを含む通報の閲覧・対応は、設定画面の認証と web の CSRF 保護の内側に限定する。
    Route::get('/reports', [UserReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/{report}', [UserReportController::class, 'show'])->whereNumber('report')->name('reports.show');
    Route::put('/reports/{report}', [UserReportController::class, 'update'])->whereNumber('report')->name('reports.update');
    Route::get('/chat-control', [ChatControlController::class, 'index'])->name('chat-control.index');
    Route::put('/chat-control/{user}', [ChatControlController::class, 'update'])->whereNumber('user')->name('chat-control.update');
    Route::delete('/chat-control/{user}', [ChatControlController::class, 'destroy'])->whereNumber('user')->name('chat-control.destroy');
    Route::redirect('/map-setting', '/settings/villages');
    Route::get('/villages', function () {
        return view('settings.villages', [
            'prefectures' => Prefecture::ordered()->get(['id', 'name']),
            // 一括変更でも、選択先の地形を継承した結果が入村不可になるか画面で判定する。
            // 中心拠点と周囲の土地は別々の可否を継承する。
            // 開村・編入不可を固定した地形はマス設定、一括変更、地形設定のすべてで区別する。
            'terrains' => Terrain::orderBy('sort_order')->orderBy('code')
                ->get(['code', 'name', 'is_developable', 'is_territory_eligible'])->append('settlement_locked'),
        ]);
    })->name('villages');
    // 村ごとの入村設定は Basic 認証と web の CSRF 保護を通す。
    Route::get('/api/villages', [VillageController::class, 'getVillageSettings']);
    Route::patch('/api/villages/{hex}/developability', [VillageController::class, 'updateDevelopability']);
    // 周辺6マスの地形既定値も同じ管理認証下で更新する。
    Route::patch('/api/terrains/{terrain}/territory', [VillageController::class, 'updateTerrainEligibility']);
    Route::post('/api/villages', [VillageController::class, 'saveVillages']);

    // 未登録の設定URLがゲームSPAに流れないようにする。
    Route::any('/{path}', fn () => abort(404))->where('path', '.*');
});
