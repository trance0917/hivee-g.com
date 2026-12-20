<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\ChatBan;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ChatControlController extends Controller
{
    public function index(Request $request): View
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $search = trim($input['q'] ?? '');
        $userId = $input['user_id'] ?? null;
        $users = User::query()->select(['id', 'name', 'text_id'])->with('activeChatBan');
        if ($userId !== null) {
            // 通報から開いた場合は改名や同名でも別人を禁止しないよう、内部IDの一致だけで選ぶ。
            $users->whereKey($userId);
        } elseif ($search !== '') {
            // 公開IDに使える「_」も、部分一致検索では文字として扱う。
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $users->where(function ($query) use ($pattern) {
                $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("text_id LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        return view('settings.chat-control', [
            'users' => $users->orderBy('id')->paginate(50)->appends(['q' => $search, 'user_id' => $userId]),
            'search' => $search,
            'userId' => $userId,
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $secondsPerUnit = match ($request->input('unit')) {
            'days' => 86400,
            'hours' => 3600,
            default => 60,
        };
        // DATETIME に格納できる期限まで受け付ける。
        $now = now()->startOfSecond();
        $maximum = intdiv($now->copy()->setDateTime(9999, 12, 31, 23, 59, 59)->timestamp - $now->timestamp, $secondsPerUnit);
        $data = $request->validate([
            'duration' => ['bail', 'required', 'integer', 'min:1', 'max:'.$maximum],
            'unit' => ['required', 'string', 'in:minutes,hours,days'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [
            'duration.*' => '禁止期間は1以上の整数で、保存できる期間内で指定してください。',
            'unit.*' => '期間の単位は分・時間・日から選んでください。',
            'reason.*' => '禁止理由は500文字以内の文章で入力してください。',
        ]);
        $this->replaceBan($user, $now->addSeconds((int) $data['duration'] * $secondsPerUnit), $data['reason'] ?? null);

        return $this->backToList($request)->with('status', $user->name.' のチャット禁止期間を設定しました。');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->replaceBan($user, null);

        return $this->backToList($request)->with('status', $user->name.' のチャット禁止を解除しました。');
    }

    private function replaceBan(User $user, ?Carbon $expiresAt, ?string $reason = null): void
    {
        DB::transaction(function () use ($user, $expiresAt, $reason): void {
            User::query()->lockForUpdate()->findOrFail($user->id);
            // 過去の記録を残し、既存の無期限・重複レコードもまとめて終了する。
            ChatBan::query()->where('user_id', $user->id)->active()->update(['expires_at' => now()]);
            if ($expiresAt !== null) {
                ChatBan::create(['user_id' => $user->id, 'expires_at' => $expiresAt, 'reason' => $reason]);
            }
        });
    }

    private function backToList(Request $request): RedirectResponse
    {
        return redirect()->route('settings.chat-control.index', $request->only(['q', 'page', 'user_id']));
    }
}
