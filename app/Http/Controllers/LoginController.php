<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Intervention\Image\ImageManager;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Models\UserSocialAccount;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use App\Models\Notification;
use App\Services\UserService;
use Illuminate\Support\Facades\Password;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\PngEncoder;


final class LoginController extends Controller
{
    public function loginCallback(Request $request)
    {
        $driver = request()->route('sns_auth_type');

        $user = null;
        $is_first_time = false;
        try {
            $social_user = Socialite::driver($driver)->user();
            // メールアドレスが空の場合リダイレクト
//            if (empty($social_user->email)) {
//                return redirect()->route('x_mail_not_found');
//            }
        } catch (\Exception $e) {
            return redirect()->route('index')->withErrors('ログインに失敗しました。');
        }
        DB::beginTransaction();
        try {
            // アカウントテーブルから既に登録されているか検索
            $user_social_account = UserSocialAccount::where('provider', $driver)
                ->whereHas('user')
                ->where('provider_id', $social_user->id)->first();
            // 既にアカウントがある場合
            if ($user_social_account) {
                $user = $user_social_account->user;
            } else {
                // --- 新規登録 ---
                $is_first_time = true;

                // メールアドレスで既存ユーザーを探す
                if ($social_user->email) {
                    $user = User::where('email', $social_user->email)->first();
                }

                // ユーザーが存在しなければ新規作成
                if (!$user) { // ここで $user が未定義の場合の考慮修正
                    $user = UserService::createAccount($social_user);

                    // メールアドレスがない場合（LINE等で未取得時）は案内メールを送らない。
                    if ($social_user->email) {
                        // メール送信
                        try {
                            Mail::to($user->email)->queue(new \App\Mails\LoginRegisterMail());
                        } catch (\Exception $e) {
                            Log::error($e);
                            report($e);
                        }
                    }
                    // サムネイル画像の自動登録処理
                    if ($social_user->avatar) {
                        $url = $social_user->avatar;
                        if ($driver == 'google') {
                            $url = preg_replace('/=s\d+(-c)?$/', '=s400-c', $url);
                        } else if ($driver == 'twitter-oauth-2') {
                            $url = str_replace('_normal', '_400x400', $url);
                        }
                        UserService::saveSocialAvatar($user, $url);
                    }
                }

                // ソーシャルアカウント紐づけ作成
                $user->user_social_accounts()->create([
                    'provider' => $driver,
                    'provider_id' => $social_user->id,
                ]);
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return redirect()->route('index')->withErrors('ユーザー情報の保存に失敗しました。');
        }
        Auth::login($user, true);
        $user->api_token = Str::random(60);
        $user->save();

        // 別のセッションでログインし直しても、未完了ならプロフィール設定へ戻る。
        if ($user->requiresProfileSetup()) {
            $request->session()->forget('url.intended');
            return redirect('/profile/setup')->with('is_first_time', $is_first_time);
        }

        // 初回入村は地図から始める。認証前の戻り先はここで使い切る。
        if ($user->village_id === null) {
            $request->session()->forget('url.intended');
            return redirect('/world')->with('is_first_time', $is_first_time);
        }

        return redirect()->intended('/')->with('is_first_time', $is_first_time);
    }
}
