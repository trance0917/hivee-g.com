<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\DisplayName;
use App\Rules\PublicUserId;
use App\Services\AccountIdentity;
use App\Services\ManagedLogin;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class UserController extends Controller
{
    public function index(Request $request): View
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'kind' => ['nullable', 'in:test,regular'],
        ]);
        $search = trim($data['q'] ?? '');
        $kind = $data['kind'] ?? '';
        // 退会済みは一覧・ログインともに除外し、村・妖精はページ単位で取得する。
        $users = User::query()->select(['id', 'name', 'text_id', 'avatar', 'village_id', 'is_test_user', 'created_at'])
            ->with(['village:id,name,terrain_code', 'village.terrain:code,name'])->withCount('characters');
        if ($kind !== '') {
            $users->where('is_test_user', $kind === 'test');
        }
        if ($search !== '') {
            $pattern = '%'.strtr(ltrim($search, '@'), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $users->where(function ($query) use ($pattern, $search) {
                $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("text_id LIKE ? ESCAPE '!'", [$pattern]);
                if (ctype_digit($search)) {
                    $query->orWhere('id', $search);
                }
            });
        }

        return view('settings.users.index', [
            'users' => $users->orderByDesc('id')->paginate(30)->appends($data),
            'search' => $search, 'kind' => $kind,
        ]);
    }

    public function create(): View
    {
        // 同じフォームを再送しても、同じ公開IDで2人は作れない。
        return view('settings.users.create', ['suggestion' => 'test-'.Str::lower(Str::random(8))]);
    }

    public function store(Request $request, AccountIdentity $accounts): RedirectResponse
    {
        $data = $request->validate([
            'name' => DisplayName::rules(), 'text_id' => PublicUserId::RULES,
        ], DisplayName::messages() + PublicUserId::MESSAGES);
        if (PublicUserId::exists($data['text_id'])) {
            throw ValidationException::withMessages(['text_id' => PublicUserId::TAKEN]);
        }
        try {
            $user = $accounts->createTestUser($data['name'], $data['text_id']);
        } catch (UniqueConstraintViolationException) {
            // 同時登録の衝突も公開IDの入力欄に戻す。
            throw ValidationException::withMessages(['text_id' => PublicUserId::TAKEN]);
        }
        Log::notice('settings.user.created', [
            'operator' => $request->getUser(), 'user_id' => $user->id, 'ip' => $request->ip(),
        ]);
        return redirect()->route('settings.users.index', ['kind' => 'test'])->with('created_user_id', $user->id);
    }

    public function login(Request $request, User $user): RedirectResponse
    {
        // 対象はURLの内部IDで確定する。プロフィール未設定のユーザーは通常の初回設定から再開する。
        ManagedLogin::start($request, $user);
        return redirect($user->requiresProfileSetup() ? '/profile/setup' : '/world')->withoutCookie('app_auth_token');
    }

    public function leave(Request $request): RedirectResponse
    {
        abort_unless($request->session()->has(ManagedLogin::KEY), 409, '代理ログインしていません。');
        ManagedLogin::clear($request, 'return');
        return redirect()->route('settings.users.index')->withoutCookie('app_auth_token');
    }
}
