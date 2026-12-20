<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Village;
use App\Services\ManagedLogin;
use App\Services\VillageSuccession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class AccountController extends Controller
{
    /** 退会画面でも移籍と同じ候補を提示し、指名は退会が成立した場合だけ有効にする。 */
    public function confirmWithdrawal(Request $request)
    {
        return response()->view('account-withdraw', ['succession' => VillageSuccession::preview($request->user())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function withdraw(Request $request)
    {
        $data = $request->validate(['confirm' => ['accepted'], 'account' => ['required', 'integer'],
            'successor_id' => ['nullable', 'integer', 'min:1']]);
        abort_unless((int) $data['account'] === (int) $request->user()->id, 409);
        DB::transaction(function () use ($request, $data) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $home = $user->village_id ? Village::lockForUpdate()->findOrFail($user->village_id) : null;
            VillageSuccession::handOver($user, $home, $data['successor_id'] ?? null);
            $user->user_social_accounts()->delete();
            PersonalAccessToken::where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)->delete();
            $user->forceFill(['email' => '', 'email_verified_at' => null, 'email_login_enabled_at' => null,
                'api_token' => null, 'remember_token' => null, 'village_id' => null,
                'village_joined_at' => null, 'village_naming_pending' => false])->save();
            $user->delete();
        }, 5);
        // 退会処理で消去した remember_token を古いガードの値で再発行しない。
        Auth::guard('web')->logoutCurrentDevice();
        return $this->endSession($request);
    }

    public function logout(Request $request)
    {
        // ゲーム内のログアウトでも、代理ログイン先の本人のログイン保持は変更しない。
        if ($request->session()->has(ManagedLogin::KEY)) {
            ManagedLogin::clear($request, 'logout');
            return redirect()->route('settings.users.index')->withoutCookie('app_auth_token');
        }
        $guard = Auth::guard('web');
        if ($token = $request->cookie('app_auth_token')) {
            $access = PersonalAccessToken::findToken($token);
            if ($guard->user() && $access && $access->tokenable_type === $guard->user()->getMorphClass()
                && (int) $access->tokenable_id === (int) $guard->id()) {
                $access->delete();
            }
        }
        $guard->logout();
        return $this->endSession($request);
    }

    private function endSession(Request $request)
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/')->withoutCookie('app_auth_token');
    }
}
