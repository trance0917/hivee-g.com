<?php
use App\Events\ChatMessage;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\HarvestCollectionController;
use App\Http\Controllers\Api\UserFollowController;
use App\Http\Controllers\Api\WorldNotificationController;
use App\Http\Controllers\Api\WorldSettingsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\InitialDataController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\CharacterTravelController;
use App\Http\Controllers\Api\CharacterDetailsController;
use App\Http\Controllers\Api\ExpeditionController;
use App\Http\Controllers\Api\CharacterWeaponController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\VillageController;
use App\Http\Controllers\Api\VillageMembershipController;
use App\Http\Controllers\Api\VillageRosterController;
use App\Http\Controllers\Api\VillageTransferController;
use App\Http\Controllers\Api\ProfileSetupController;
use App\Http\Middleware\RequireProfileSetup;
use App\Http\Middleware\EnsureChatAllowed;

Route::get('/initial-data', InitialDataController::class);
Route::get('/chat/messages', [ChatController::class, 'index']);

Route::middleware('auth:sanctum')->group(function () {
    Route::middleware([RequireProfileSetup::class, 'cache.headers:private;no_store'])->group(function () {
        Route::get('/world/harvest-collection', HarvestCollectionController::class);
        Route::post('/world/login-bonus', function (Request $request, \App\Services\LoginBonus $bonus) {
            return response()->json($bonus->claim($request->user()->id));
        })->middleware('throttle:30,1');
        Route::get('/world/users/{user}', [UserFollowController::class, 'show'])->whereNumber('user');
        Route::get('/world/users/{user}/connections', [UserFollowController::class, 'connections'])->whereNumber('user');
        Route::match(['put', 'delete'], '/world/users/{user}/follow', [UserFollowController::class, 'update'])
            ->whereNumber('user')->middleware('throttle:60,1');
        Route::get('/world/notifications', [WorldNotificationController::class, 'index']);
        Route::get('/world/settings/notifications', [WorldSettingsController::class, 'notifications']);
        Route::middleware('throttle:60,1')->group(function () {
            Route::patch('/world/settings/notifications', [WorldSettingsController::class, 'updateNotifications']);
            Route::match(['post', 'delete'], '/world/settings/profile/avatar', [ProfileSetupController::class, 'avatar']);
            Route::put('/world/settings/profile', [ProfileSetupController::class, 'update']);
            Route::put('/world/settings/fairies', [WorldSettingsController::class, 'fairies']);
        });
        Route::put('/chat/messages/read', [ChatController::class, 'read']);
        Route::get('/world/notifications/unread', [WorldNotificationController::class, 'unread']);
        Route::put('/world/notifications/read', [WorldNotificationController::class, 'read']);
        Route::put('/world/notifications/read-all', [WorldNotificationController::class, 'readAll']);
        Route::get('/expeditions/{id}/result', [ExpeditionController::class, 'result'])->whereNumber('id');
        Route::get('/characters/{character}/details', CharacterDetailsController::class)->whereNumber('character');
        Route::get('/characters/{character}/destinations', \App\Http\Controllers\Api\FairyDestinationsController::class)
            ->whereNumber('character')->middleware('throttle:30,1');
        Route::post('/characters/{character}/eagle-collection', [CharacterDetailsController::class, 'collect'])->whereNumber('character');
        Route::get('/villages/{village:hex_id}/transfer', [VillageTransferController::class, 'preview']);
        Route::post('/villages/{village:hex_id}/transfer', [VillageTransferController::class, 'store'])->middleware('throttle:15,1');
        Route::get('/expeditions/{id}/state', [ExpeditionController::class, 'state'])->whereNumber('id');
        Route::get('/expeditions/results', [ExpeditionController::class, 'olderResults']);
        Route::put('/expeditions/{id}/result/read', [ExpeditionController::class, 'readResult'])->whereNumber('id');
        Route::get('/expeditions', [ExpeditionController::class, 'index']);
        Route::get('/villages/{village:hex_id}/expeditions', [ExpeditionController::class, 'options']);
        Route::middleware('throttle:40,1')->group(function () {
            Route::post('/villages/{village:hex_id}/expeditions', [ExpeditionController::class, 'create']);
            Route::post('/expeditions/{id}/members', [ExpeditionController::class, 'join'])->whereNumber('id');
            Route::put('/expeditions/{id}/members/{fairy}', [ExpeditionController::class, 'update'])->whereNumber(['id','fairy']);
            Route::delete('/expeditions/{id}/members/{fairy}', [ExpeditionController::class, 'leave'])->whereNumber(['id','fairy']);
        });
        Route::get('/inventory', [InventoryController::class, 'show']);
        Route::post('/inventory/discards', [InventoryController::class, 'discard'])->middleware('throttle:30,1');
        Route::post('/inventory/uses', [InventoryController::class, 'useItem'])->middleware('throttle:30,1');
        Route::get('/characters/{character}/weapons', [CharacterWeaponController::class, 'show'])->whereNumber('character');
        Route::middleware('throttle:30,1')->group(function () {
            Route::put('/characters/{character}/weapons', [CharacterWeaponController::class, 'update'])->whereNumber('character');
            Route::post('/characters/{character}/unload', [CharacterWeaponController::class, 'unload'])->whereNumber('character');
            Route::post('/workshop/crafts', [CharacterWeaponController::class, 'craft']);
        });
    });
    Route::prefix('shop')->middleware([RequireProfileSetup::class, 'cache.headers:private;no_store'])->group(function () {
        Route::get('/', [ShopController::class, 'index']);
        Route::get('/orders', [ShopController::class, 'history']);
        Route::get('/orders/{reference}', [ShopController::class, 'show'])->whereUuid('reference');
        Route::post('/orders', [ShopController::class, 'store'])->middleware('throttle:30,1');
    });
    Route::get('/chat/recipient', [ChatController::class, 'recipient'])
        ->middleware([RequireProfileSetup::class, 'throttle:60,1']);
    Route::get('/chat/send-permission', fn () => response()->noContent(204, ['Cache-Control' => 'private, no-store']))
        ->middleware([RequireProfileSetup::class, EnsureChatAllowed::class, 'throttle:60,1']);
    Route::get('/profile/setup/text-id', [ProfileSetupController::class, 'checkTextId'])->middleware('throttle:60,1');
    Route::post('/profile/setup', [ProfileSetupController::class, 'store'])->middleware('throttle:15,1');
    // 地図上のH3セルを村に解決し、確認後のPOSTだけで所属を登録する。
    Route::get('/villages/{village:hex_id}', [VillageMembershipController::class, 'show']);
    Route::get('/villages/{village:hex_id}/residents', [VillageRosterController::class, 'residents']);
    Route::get('/villages/{village:hex_id}/fairies', [VillageRosterController::class, 'fairies']);
    Route::middleware([RequireProfileSetup::class, 'throttle:15,1'])->group(function () {
        Route::post('/villages/{village:hex_id}/join', [VillageMembershipController::class, 'join']);
        Route::match(['post', 'delete'], '/villages/{village:hex_id}/flag', \App\Http\Controllers\Api\VillageFlagController::class);
        Route::put('/villages/{village:hex_id}/name', [VillageMembershipController::class, 'name']);
        Route::post('/characters', \App\Http\Controllers\Api\CreateCharacterController::class);
        Route::get('/villages/{village:hex_id}/travel', [CharacterTravelController::class, 'candidates']);
        Route::post('/villages/{village:hex_id}/travel/{character}', [CharacterTravelController::class, 'depart'])
            ->whereNumber('character');
    });
    Route::post('/chat/send', [ChatController::class, 'store'])
        ->middleware([RequireProfileSetup::class, EnsureChatAllowed::class, 'throttle:15,1', 'throttle:chat-shout']);
//    Route::get('/user', function (Request $request) {
//        return $request->user();
//    });
});

Route::get('/get-registed-villages', [VillageController::class, 'getRegistedVillages']);
Route::get('/world/villages', [VillageController::class, 'getVisibleVillages']);

//
//Route::post('/chat/send', function (Request $request) {
//    $request->validate(['message' => 'required|string']);
//
//    // イベントを発火してReverb（WebSocket）へメッセージを飛ばす
//    broadcast(new ChatMessage($request->message));
//
//    return response()->json(['status' => 'Message sent!']);
//});
