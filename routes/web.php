<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\EmailLoginController;
use App\Http\Controllers\SupportController;
use App\Services\ShopCatalog;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;

Route::get('login', fn () => redirect('/?is_login=1'))->name('login');
// SNSと同じWebセッションを使用。コードの使い回しを防ぐため送信・確認を直列化する。
Route::prefix('login/email')->middleware(['guest','cache.headers:private;no_store'])->group(function () {
    Route::view('/', 'login-email');
    Route::post('/', [EmailLoginController::class, 'login'])->middleware('throttle:15,1,mail-login-')->block();
    Route::post('send', [EmailLoginController::class, 'send'])->middleware('throttle:5,1,mail-send-')->block();
    Route::post('verify', [EmailLoginController::class, 'verify'])->middleware('throttle:10,1,mail-verify-')->block();
});
Route::view('/faq', 'faq');
// 遊び方はゲームを起動せず、未ログイン時も各項目のURLから直接読めるようにする。
Route::view('/guide', 'guide')->name('guide');
Route::view('/contact', 'contact', ['categories' => SupportController::CATEGORIES])->middleware('cache.headers:private;no_store');
Route::post('/contact', [SupportController::class, 'store'])->middleware('throttle:5,10,support-');
foreach (['google' => 'google', 'twitter' => 'twitter-oauth-2', 'line' => 'line'] as $path => $driver) {
    Route::get("login/$path", fn () => Socialite::driver($driver)->redirect())->name("login.$path");
    Route::get("login/$path/callback", [LoginController::class, 'loginCallback'])
        ->defaults('sns_auth_type', $driver)->middleware('throttle:30,1')->block();
}
Route::get('login/verify-email', fn () => session()->has('login.challenge') ? response()->view('login-verify')->header('Cache-Control', 'no-store') : redirect('/'));
Route::post('login/verify-email', [LoginController::class, 'verify'])->middleware('throttle:15,1')->block();
Route::post('logout', [AccountController::class, 'logout'])->name('logout');
Route::get('logout', fn () => redirect('/'));
Route::middleware('auth')->group(function () {
    // 退会する村長には現在の所属村の後任候補を提示する。
    Route::get('account/withdraw', [AccountController::class, 'confirmWithdrawal']);
    Route::post('account/withdraw', [AccountController::class, 'withdraw'])->middleware('throttle:5,1');
});
Route::view('/', 'app')->name('index');

// ログイン前や決済先からも読めるように、ゲームを起動せずHTMLだけで表示する。
Route::view('/terms', 'legal.terms')->name('legal.terms');
Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
Route::get('/tokushoho', fn (ShopCatalog $catalog) => view('legal.tokushoho', [
    'packs' => $catalog->packs(),
]))->name('legal.tokushoho');

require __DIR__.'/settings.php';

Route::get('/{any}', fn () => view('app'))->where('any', '^(?!api).*$');
