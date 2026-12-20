<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\LoginController;
use App\Services\ShopCatalog;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;

Route::get('login', fn () => redirect('/?is_login=1'))->name('login');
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
