<?php

namespace App\Http\Controllers\Api;

use App\Enums\ChatMessageType;
use App\Models\ChatMessage;
use App\Models\User;
use App\Models\UserReport;
use App\Services\ChatMutes;
use App\Services\ReportEvidence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class UserModerationController
{
    public function index(Request $request): array
    {
        // 表示に使うプロフィール項目だけを本人に返す。逆方向の関係は公開しない。
        $users = User::query()->join('user_mutes as m', 'm.muted_user_id', '=', 'users.id')
            ->where('m.user_id', $request->user()->id)
            ->orderByDesc('m.created_at')->orderBy('users.id')
            ->get(['users.id', 'users.name', 'users.text_id', 'users.avatar']);

        return ['users' => $users->map(fn (User $user) => $user->only(['id', 'name', 'text_id', 'avatar_url']))];
    }

    public function mute(Request $request, User $user): array
    {
        $viewer = $request->user();
        abort_if($viewer->is($user), 422, '自分をミュートすることはできません。');
        $enable = $request->isMethod('PUT');

        DB::transaction(function () use ($viewer, $user, $enable) {
            // 登録がまだない場合も同じ順でロックし、連打・相互操作を直列化する。
            $this->lockPair($viewer, $user);
            $pair = ChatMutes::pair($viewer->id, $user->id);
            if (! $enable) {
                $pair->delete();

                return;
            }
            if (! $pair->exists()) {
                DB::table('user_mutes')->insert(['user_id' => $viewer->id, 'muted_user_id' => $user->id, 'created_at' => now()]);
            }
            // 過去の受信を既読にせず、解除後にも古い未読メールが届かないようにする。
            ChatMessage::where('type', ChatMessageType::Direct->value)
                ->where('recipient_user_id', $viewer->id)->where('user_id', $user->id)
                ->whereNotNull('mail_due_at')->toBase()->update(['mail_due_at' => null]);
        }, 5);

        // 再取得が失敗しても、登録したその場で設定一覧と全チャットを更新できるようにする。
        return ['ok' => true, 'user' => $user->only(['id', 'name', 'text_id', 'avatar_url'])];
    }

    public function report(Request $request, User $user, ReportEvidence $evidence): JsonResponse
    {
        $viewer = $request->user();
        abort_if($viewer->is($user), 422, '自分を通報することはできません。');
        $data = $request->validate([
            'reason' => ['required', 'string', Rule::in(array_keys(UserReport::REASONS))],
            'details' => ['nullable', 'string', 'max:1000'],
            'source' => ['required', 'string', 'in:profile,chat,boss'],
            'message_id' => ['required_unless:source,profile', 'prohibited_if:source,profile', 'nullable', 'integer', 'min:1'],
        ]);

        $created = DB::transaction(function () use ($viewer, $user, $data, $evidence) {
            $author = $this->lockPair($viewer, $user);
            // 発言IDは本人確認にだけ使う。通報に個々のメッセージやその参照先を残さない。
            $evidence->verify($author, $user, $data['source'], $data['message_id'] ?? null);
            $key = [
                'reporter_id' => $author->id, 'reported_user_id' => $user->id,
                'source' => $data['source'],
            ];
            $content = ['reason' => $data['reason'], 'details' => $data['details'] ?? null];
            // 発言とプロフィールのどちらも、同じ対象・理由・補足の未対応分だけをまとめる。
            if (UserReport::where($key)->whereNull('message_id')->where('status', 'pending')->where($content)->exists()) {
                return false;
            }
            UserReport::create($key + $content);

            return true;
        }, 5);

        return response()->json(['ok' => true], $created ? 201 : 200);
    }

    private function lockPair(User $viewer, User $user): User
    {
        // 画面を開いた後の退会や移籍を反映した本人で、通報対象を判定する。
        $users = User::whereKey([$viewer->id, $user->id])->orderBy('id')->lockForUpdate()->get();
        abort_unless($users->count() === 2, 404);

        return $users->find($viewer->id);
    }
}
