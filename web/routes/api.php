<?php
use App\Events\ChatMessage;
use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\HarvestCollectionController;
use App\Http\Controllers\Api\GpsHarvestController;
use App\Http\Controllers\Api\UserFollowController;
use App\Http\Controllers\Api\UserModerationController;
use App\Http\Controllers\Api\WorldNotificationController;
use App\Http\Controllers\Api\WorldSettingsController;
use App\Http\Controllers\Api\LoginBonusController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\InitialDataController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\ChatRoomController;
use App\Http\Controllers\Api\CharacterTravelController;
use App\Http\Controllers\Api\CharacterDetailsController;
use App\Http\Controllers\Api\ExpeditionController;
use App\Http\Controllers\Api\CharacterWeaponController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\SpiritTreeController;
use App\Http\Controllers\Api\VillageController;
use App\Http\Controllers\Api\VillageMembershipController;
use App\Http\Controllers\Api\VillageRosterController;
use App\Http\Controllers\Api\VillageTransferController;
use App\Http\Controllers\Api\ProfileSetupController;
use App\Http\Middleware\RequireProfileSetup;
use App\Http\Middleware\EnsureChatAllowed;

Route::get('/initial-data', InitialDataController::class);
// Stripeのサーバーだけが通知を確定できる。ブラウザの認証やリダイレクトには依存しない。
Route::post('/stripe/webhook', \App\Http\Controllers\Api\StripeWebhookController::class);
// トップで公開済みのお知らせだけを未ログインでも読めるようにする。
Route::get('/announcements', AnnouncementController::class);
Route::get('/chat/messages', [ChatController::class, 'index']);

// 数値の回数制限は接頭辞ごとに集計する。地図閲覧や定期更新で確定操作の枠を消費させない。
Route::middleware('auth:sanctum')->group(function () {
    // 初回ログイン直後の音の選択はプロフィールの確定前でも本人だけが保存できる。
    Route::put('/world/settings/audio', [WorldSettingsController::class, 'updateAudio'])
        ->middleware('throttle:60,1,world-settings-');
    Route::middleware([RequireProfileSetup::class, 'cache.headers:private;no_store'])->group(function () {
        Route::get('/world/harvest-collection', HarvestCollectionController::class);
        // GPSの確認と確定は認証ユーザー単位。位置情報はURLに含めない。
        // 地図閲覧や残り時間の照会で、測位・確定のリクエスト枠を消費しないように分ける。
        Route::get('/world/gps-harvest', [GpsHarvestController::class, 'status'])->middleware('throttle:60,1,gps-status-');
        Route::post('/world/gps-harvest/preview', [GpsHarvestController::class, 'preview'])->middleware('throttle:20,1,gps-preview-');
        Route::post('/world/gps-harvest', [GpsHarvestController::class, 'store'])->middleware('throttle:15,1,gps-collect-');
        // 日付確認の再送で報酬を消費しないよう、選択確定を別のリクエストに分ける。
        Route::post('/world/login-bonus', [LoginBonusController::class, 'show'])->middleware('throttle:30,1,bonus-status-');
        Route::post('/world/login-bonus/claim', [LoginBonusController::class, 'claim'])->middleware('throttle:30,1,bonus-claim-');
        Route::get('/world/users/{user}', [UserFollowController::class, 'show'])->whereNumber('user');
        // 手帳を開くだけでは狩場の一覧を取得せず、地図を開いたときだけ参照する。
        Route::get('/world/users/{user}/hunting-grounds', [UserFollowController::class, 'huntingGrounds'])
            ->whereNumber('user')->middleware('throttle:60,1,hunting-grounds-');
        Route::get('/world/users/{user}/connections', [UserFollowController::class, 'connections'])->whereNumber('user');
        Route::match(['put', 'delete'], '/world/users/{user}/follow', [UserFollowController::class, 'update'])
            ->whereNumber('user')->middleware('throttle:60,1,follow-');
        // リアクションの参照は一括で行い、付け替え・取り消しには茶禁と専用の連投枠を適用。
        Route::post('/chat/reactions/query', [\App\Http\Controllers\Api\ChatReactionController::class, 'index'])
            ->middleware('throttle:120,1,chat-reactions-read-');
        Route::put('/chat/reactions', [\App\Http\Controllers\Api\ChatReactionController::class, 'update'])
            ->middleware([EnsureChatAllowed::class, 'throttle:30,1,chat-reactions-write-']);
        // 受信設定と通報は、本人がチャット禁止中でも利用できる。
        Route::get('/world/mutes', [UserModerationController::class, 'index']);
        Route::match(['put', 'delete'], '/world/users/{user}/mute', [UserModerationController::class, 'mute'])
            ->whereNumber('user')->middleware('throttle:60,1,world-mute-');
        Route::post('/world/users/{user}/reports', [UserModerationController::class, 'report'])
            ->whereNumber('user')->middleware('throttle:10,1,world-report-');
        Route::get('/world/notifications', [WorldNotificationController::class, 'index']);
        // 参加記録と地図での発見を開催ごとに検証する。通常チャットとは別の履歴。
        Route::prefix('world/bosses')->controller(\App\Http\Controllers\Api\BossController::class)->group(function () {
            Route::get('map', 'map')->middleware('throttle:120,1,boss-map-');
            // 全国の開催一覧からは地図へ案内し、派遣には引き続き地図で発行した署名を使う。
            Route::get('active', 'active')->middleware('throttle:30,1,boss-active-');
            Route::get('history', 'history');
            Route::get('base', 'base');
            Route::post('base/{fairy}', 'heal')->whereNumber('fairy')->middleware('throttle:30,1,boss-heal-');
            Route::get('{event}', 'show')->whereNumber('event')->middleware('throttle:60,1,boss-status-');
            Route::get('{event}/ranking', 'ranking')->whereNumber('event');
            Route::post('{event}/sorties', 'send')->whereNumber('event')->middleware('throttle:30,1,boss-dispatch-');
            Route::patch('{event}/sorties/{sortie}', 'change')->whereNumber(['event','sortie'])->middleware('throttle:30,1,boss-change-');
            Route::get('{event}/chat', 'chat')->whereNumber('event');
            Route::post('{event}/chat', 'chat')->whereNumber('event')->middleware([EnsureChatAllowed::class,'throttle:15,1,boss-chat-']);
        });
        Route::get('/world/settings/notifications', [WorldSettingsController::class, 'notifications']);
        Route::middleware('throttle:60,1,world-settings-')->group(function () {
            Route::patch('/world/settings/notifications', [WorldSettingsController::class, 'updateNotifications']);
            Route::match(['post', 'delete'], '/world/settings/profile/avatar', [ProfileSetupController::class, 'avatar']);
            Route::put('/world/settings/profile', [ProfileSetupController::class, 'update']);
            Route::put('/world/settings/fairies', [WorldSettingsController::class, 'fairies']);
            // 名前の一括変更と分け、対象の妖精1体の画像だけを差し替え・解除する。
            Route::match(['post', 'delete'], '/world/settings/fairies/{character}/avatar', [WorldSettingsController::class, 'fairyAvatar'])
                ->whereNumber('character');
        });
        // 認証した本人の参加先・未読・表示設定。読み書きの都度サーバーで資格を確認する。
        Route::get('/chat/rooms', ChatRoomController::class)->middleware('throttle:60,1,chat-rooms-');
        Route::put('/chat/rooms/read', [ChatRoomController::class, 'read'])->middleware('throttle:90,1,chat-room-read-');
        Route::put('/chat/preferences', [ChatRoomController::class, 'preferences'])->middleware('throttle:60,1,chat-preferences-');
        Route::put('/chat/messages/read', [ChatController::class, 'read']);
        Route::get('/world/notifications/unread', [WorldNotificationController::class, 'unread']);
        Route::put('/world/notifications/read', [WorldNotificationController::class, 'read']);
        Route::put('/world/notifications/read-all', [WorldNotificationController::class, 'readAll']);
        Route::get('/expeditions/{id}/result', [ExpeditionController::class, 'result'])->whereNumber('id');
        Route::get('/characters/{character}/details', CharacterDetailsController::class)->whereNumber('character');
        Route::get('/characters/{character}/destinations', \App\Http\Controllers\Api\FairyDestinationsController::class)
            ->whereNumber('character')->middleware('throttle:30,1,destinations-');
        Route::post('/characters/{character}/eagle-collection', [CharacterDetailsController::class, 'collect'])->whereNumber('character');
        // 個人の功績と村内の明細を含むため、認証済み・キャッシュ不可の範囲に置く。
        Route::prefix('/villages/{village:hex_id}/spirit-tree')->controller(SpiritTreeController::class)->group(function () {
            Route::get('/', 'show');
            Route::get('/history', 'history');
            Route::get('/offerings', 'offerings');
            Route::post('/offerings', 'store')->middleware('throttle:15,1,tree-offering-');
        });
        // 村選択はクリックしたときの確認と、7マスを実際に確保する操作を分ける。
        Route::get('/villages/{village:hex_id}/selection', [VillageMembershipController::class, 'selection'])->middleware('throttle:120,1,village-selection-');
        Route::post('/villages/{village:hex_id}/found', [VillageMembershipController::class, 'found'])->middleware('throttle:15,1,village-membership-');
        // 本人が村長の場合だけ、移籍前に後任を選べる。
        Route::get('/villages/mayor/successors', [VillageTransferController::class, 'successors'])->middleware('throttle:30,1,mayor-');
        Route::get('/villages/{village:hex_id}/transfer', [VillageTransferController::class, 'preview']);
        Route::post('/villages/{village:hex_id}/transfer', [VillageTransferController::class, 'store'])->middleware('throttle:15,1,village-transfer-');
        Route::get('/expeditions/{id}/state', [ExpeditionController::class, 'state'])->whereNumber('id');
        Route::get('/expeditions/results', [ExpeditionController::class, 'olderResults']);
        Route::put('/expeditions/{id}/result/read', [ExpeditionController::class, 'readResult'])->whereNumber('id');
        Route::get('/expeditions', [ExpeditionController::class, 'index']);
        Route::get('/villages/{village:hex_id}/expeditions', [ExpeditionController::class, 'options']);
        Route::middleware('throttle:40,1,expedition-')->group(function () {
            Route::post('/villages/{village:hex_id}/expeditions', [ExpeditionController::class, 'create']);
            Route::post('/expeditions/{id}/members', [ExpeditionController::class, 'join'])->whereNumber('id');
            Route::put('/expeditions/{id}/members/{fairy}', [ExpeditionController::class, 'update'])->whereNumber(['id','fairy']);
            Route::delete('/expeditions/{id}/members/{fairy}', [ExpeditionController::class, 'leave'])->whereNumber(['id','fairy']);
        });
        // 進捗・受取可能な配布はログイン本人だけに返す。
        Route::get('/adventure', [\App\Http\Controllers\Api\AdventureController::class, 'show']);
        Route::post('/adventure/claim', [\App\Http\Controllers\Api\AdventureController::class, 'claim'])->middleware('throttle:30,1,adventure-');
        Route::get('/inventory', [InventoryController::class, 'show']);
        Route::post('/inventory/discards', [InventoryController::class, 'discard'])->middleware('throttle:30,1,discard-');
        Route::post('/inventory/uses', [InventoryController::class, 'useItem'])->middleware('throttle:30,1,item-use-');
        Route::get('/characters/{character}/weapons', [CharacterWeaponController::class, 'show'])->whereNumber('character');
        Route::middleware('throttle:30,1,equipment-')->group(function () {
            Route::put('/characters/{character}/weapons', [CharacterWeaponController::class, 'update'])->whereNumber('character');
            Route::post('/characters/{character}/unload', [CharacterWeaponController::class, 'unload'])->whereNumber('character');
            Route::post('/workshop/crafts', [CharacterWeaponController::class, 'craft']);
        });
    });
    Route::prefix('shop')->middleware([RequireProfileSetup::class, 'cache.headers:private;no_store'])->group(function () {
        Route::get('/', [ShopController::class, 'index']);
        Route::get('/orders', [ShopController::class, 'history']);
        Route::get('/orders/{reference}', [ShopController::class, 'show'])->whereUuid('reference');
        // 決済後の自動照合は注文作成と分け、外部照会の頻度を利用者ごとに制限する。
        Route::post('/orders/{reference}/verify', [ShopController::class, 'verify'])->whereUuid('reference')
            ->middleware('throttle:12,1,shop-verify-');
        Route::post('/orders', [ShopController::class, 'store'])->middleware('throttle:30,1,shop-checkout-');
    });
    Route::get('/chat/recipient', [ChatController::class, 'recipient'])
        ->middleware([RequireProfileSetup::class, 'throttle:60,1,chat-recipient-']);
    // 現在地の登録・解除は送信とは独立。チャット禁止中も閲覧できる。
    Route::match(['put', 'delete'], '/chat/location', [ChatController::class, 'location'])
        ->middleware([RequireProfileSetup::class, 'throttle:chat-location']);
    Route::get('/profile/setup/text-id', [ProfileSetupController::class, 'checkTextId'])->middleware('throttle:60,1,profile-check-');
    Route::post('/profile/setup', [ProfileSetupController::class, 'store'])->middleware('throttle:15,1,profile-setup-');
    // 地図上のH3セルを村に解決し、確認後のPOSTだけで所属を登録する。
    Route::get('/villages/{village:hex_id}', [VillageMembershipController::class, 'show']);
    Route::get('/villages/{village:hex_id}/residents', [VillageRosterController::class, 'residents']);
    Route::get('/villages/{village:hex_id}/fairies', [VillageRosterController::class, 'fairies']);
    // 開村と入村だけが所属確定の枠を共有する。直後の妖精作成や命名は別の操作として扱う。
    Route::middleware(RequireProfileSetup::class)->group(function () {
        Route::post('/villages/{village:hex_id}/join', [VillageMembershipController::class, 'join'])->middleware('throttle:15,1,village-membership-');
        Route::match(['post', 'delete'], '/villages/{village:hex_id}/flag', \App\Http\Controllers\Api\VillageFlagController::class)->middleware('throttle:15,1,village-flag-');
        Route::put('/villages/{village:hex_id}/name', [VillageMembershipController::class, 'name'])->middleware('throttle:15,1,village-name-');
        // 募集文は村長だけが編集する。閲覧は村詳細・入村・移籍の確認に含める。
        Route::put('/villages/{village:hex_id}/recruitment', \App\Http\Controllers\Api\VillageRecruitmentController::class)
            ->middleware('throttle:15,1,village-recruitment-');
        // 村民向けの方針は、募集文を変更せずに村長が個別に更新できる。
        Route::put('/villages/{village:hex_id}/policy', [\App\Http\Controllers\Api\VillageRecruitmentController::class, 'policy'])
            ->middleware('throttle:15,1,village-policy-');
        Route::post('/characters', \App\Http\Controllers\Api\CreateCharacterController::class)->middleware('throttle:15,1,character-create-');
        Route::get('/villages/{village:hex_id}/travel', [CharacterTravelController::class, 'candidates'])->middleware('throttle:15,1,travel-preview-');
        Route::post('/villages/{village:hex_id}/travel/{character}', [CharacterTravelController::class, 'depart'])
            ->whereNumber('character')->middleware('throttle:15,1,travel-depart-');
    });
    Route::post('/chat/send', [ChatController::class, 'store'])
        ->middleware([RequireProfileSetup::class, EnsureChatAllowed::class, 'throttle:15,1,world-chat-']);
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
