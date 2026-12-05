<?php
use App\Events\ChatMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\InitialDataController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\CharacterTravelController;
use App\Http\Controllers\Api\CharacterHarvestController;
use App\Http\Controllers\Api\CharacterWeaponController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\VillageController;
use App\Http\Controllers\Api\VillageMembershipController;
use App\Http\Controllers\Api\VillageRosterController;
use App\Http\Controllers\Api\ProfileSetupController;
use App\Http\Middleware\RequireProfileSetup;
use App\Http\Middleware\EnsureChatAllowed;

Route::get('/initial-data', InitialDataController::class);
Route::get('/chat/messages', [ChatController::class, 'index']);

Route::middleware('auth:sanctum')->group(function () {
    Route::middleware([RequireProfileSetup::class, 'cache.headers:private;no_store'])->group(function () {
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
        Route::post('/characters', \App\Http\Controllers\Api\CreateCharacterController::class);
        // 所有妖精の駐屯地で鈴の在庫を確認し、収穫1回を確定する。
        Route::get('/characters/{character}/harvest', [CharacterHarvestController::class, 'show'])->whereNumber('character');
        Route::post('/characters/{character}/harvest', [CharacterHarvestController::class, 'store'])->whereNumber('character');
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



