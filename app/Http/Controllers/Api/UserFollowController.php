<?php

namespace App\Http\Controllers\Api;

use App\Models\Notification;
use App\Models\User;
use App\Models\UserFollow;
use App\Services\ResidentRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class UserFollowController
{
    public function connections(Request $request, User $user): array
    {
        $data = $request->validate(['list' => 'required|in:following,followers', 'before' => 'sometimes|integer|min:1']);
        $list = $this->members($user, $data['list'] === 'following')
            ->when(isset($data['before']), fn ($q) => $q->where('users.id', '<', $data['before']))
            ->orderByDesc('users.id')->limit(31)->get(['users.id', 'users.name', 'users.text_id', 'users.avatar']);

        return ['members' => $list->take(30)->map(fn ($u) => self::card($u))->values(), 'has_more' => $list->count() > 30];
    }

    public function show(Request $request, User $user): array
    {
        $village = $user->village()->with('terrain')->first();
        // 表示対象と認証済みの閲覧者を別々に渡し、本人向けの実績を他人に返さない。
        return self::card($user) + $this->counts($user, $request->user()->id) + ResidentRecord::for($user, $request->user()) + [
            // フォロー一覧などの共通カードには含めず、手帳を開いたときにだけ返す。
            'bio' => $user->bio,
            'village' => $village ? [
                // 手帳から地図へ移動した場合も、旗ボタンの条件を統一する。
                'name' => $village->display_name, 'hex_id' => $village->hex_id, 'can_station' => $village->allowsStationing(),
                'center' => [(float) $village->longitude, (float) $village->latitude],
            ] : null,
        ];
    }

    /** 地図を開いたときだけ、閲覧している村民の狩場をまとめて取得する。 */
    public function huntingGrounds(Request $request, User $user): JsonResponse
    {
        // 閲覧者をログイン情報から決める。方式の指定がない旧クライアントには従来の範囲を返す。
        $input = $request->validate(['source' => 'sometimes|required|string|in:fairy,gps']);
        $grounds = ResidentRecord::huntingGrounds($user, $request->user(), $input['source'] ?? null);

        return response()->json(['grounds' => $grounds])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, User $user): array
    {
        $sender = $request->user();
        $viewer = $sender->id;
        abort_if($user->id === $viewer, 422, '自分をフォローすることはできません。');
        $enable = $request->isMethod('PUT');
        return DB::transaction(function () use ($user, $viewer, $enable, $sender) {
            // 未登録の組み合わせも直列化する。相互に同時操作してもロック順は一定。
            abort_unless(User::whereKey([$viewer, $user->id])->orderBy('id')->lockForUpdate()->get(['id'])->count() === 2, 404);
            $pair = ['follower_id' => $viewer, 'followed_id' => $user->id];
            $follow = UserFollow::withTrashed()->where($pair)->lockForUpdate()->first();
            if ($enable && ! $follow) {
                UserFollow::create($pair);
                Notification::recordFollow($user, $sender);
            } elseif ($enable && $follow->trashed()) {
                $follow->restore();
            } elseif (! $enable && $follow && ! $follow->trashed()) {
                $follow->delete();
            }
            return $this->counts($user, $viewer);
        }, 5);
    }

    private function members(User $user, bool $following)
    {
        [$owner, $member] = $following ? ['follower_id', 'followed_id'] : ['followed_id', 'follower_id'];
        return User::query()->join('user_follows as f', 'users.id', '=', 'f.'.$member)
            ->where('f.'.$owner, $user->id)->whereNull('f.deleted_at');
    }

    private function counts(User $user, int $viewer): array
    {
        return ['following' => $this->members($user, true)->count(), 'followers' => $this->members($user, false)->count(),
            'is_following' => UserFollow::where(['follower_id' => $viewer, 'followed_id' => $user->id])->exists()];
    }

    private static function card(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'text_id' => $user->text_id,
            'avatar_url' => $user->avatar_url];
    }
}
