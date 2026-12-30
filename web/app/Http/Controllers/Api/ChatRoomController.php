<?php

namespace App\Http\Controllers\Api;

use App\Events\ChatRoomsChanged;
use App\Services\Bosses\BossChat;
use App\Services\ChatRoomState;
use App\Services\PlazaChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatRoomController
{
    /** 部屋名・参加先は本人の現在の状態から求める。個別の読み書きでは改めて認可する。 */
    public function __invoke(Request $request): JsonResponse
    {
        $options = $request->validate([
            'history' => ['sometimes', 'boolean'],
            // 端末の移行時を含め、保存した最大200件をそのまま履歴から除外する。
            'hidden' => ['sometimes', 'string', 'max:4199', 'regex:/\A[1-9][0-9]{0,19}(?:,[1-9][0-9]{0,19}){0,199}\z/'],
        ]);
        $hidden = isset($options['hidden']) ? explode(',', $options['hidden']) : [];
        $user = $request->user();
        $bosses = BossChat::rooms($user->id);
        $plazas = PlazaChat::rooms($user->id);

        return response()->json([
            'user_id' => $user->id,
            'now' => now()->timestamp,
            'village_id' => $user->village_id,
            'plazas' => $plazas,
            'hidden' => ChatRoomState::preferences($user->id),
            ...ChatRoomState::status($user, $plazas, $bosses),
            'bosses' => $bosses,
            // 部屋の有効期限の確認だけなら発言を引き直さない。
            'boss_messages' => $bosses && $request->boolean('history') ? BossChat::latest($user->id, $hidden) : [],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function read(Request $request): JsonResponse
    {
        $this->checkAccount($request);
        $data = $request->validate([
            'room' => ['required', 'string', 'regex:/\A(village|plaza|boss):[1-9][0-9]{0,18}\z/'],
            'message_id' => ['required', 'integer', 'min:1'],
        ]);
        $last = ChatRoomState::acknowledge($request->user()->id, $data['room'], (int) $data['message_id']);

        return response()->json(['message_id' => $last]);
    }

    private function checkAccount(Request $request): void
    {
        // 送信待ちの間にログインし直した端末から別アカウントの設定や既読を書き換えない。
        abort_if($request->hasHeader('X-World-User-Id')
            && $request->header('X-World-User-Id') !== (string) $request->user()->id, 409);
    }

    public function preferences(Request $request): JsonResponse
    {
        $this->checkAccount($request);
        // 設定値は表示の絞り込みだけに使い、参加資格を決める材料にしない。
        $key = 'regex:/\A(village|normal|global|(direct|plaza|boss):[1-9][0-9]{0,18})\z/';
        $data = $request->validate($request->has('initial') ? [
            'initial' => ['present', 'array', 'list', 'max:200'],
            'initial.*' => ['string', $key],
        ] : [
            'room' => ['required', 'string', $key],
            'hidden' => ['required', 'boolean'],
        ]);
        // 履歴APIで数値に戻せないIDをアカウント設定に残さない。
        foreach ($data['initial'] ?? [$data['room']] as $room) {
            $id = explode(':', $room, 2)[1] ?? null;
            abort_if($id !== null && (string) (int) $id !== $id, 422, '部屋の番号を確認してください。');
        }
        $userId = $request->user()->id;
        $hidden = ChatRoomState::savePreferences($userId, $data);
        ChatRoomsChanged::notify($userId);

        return response()->json(['hidden' => $hidden]);
    }
}
