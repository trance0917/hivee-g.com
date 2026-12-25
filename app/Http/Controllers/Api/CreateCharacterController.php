<?php

namespace App\Http\Controllers\Api;

use App\Enums\CharacterSpecialty;
use App\Http\Controllers\Controller;
use App\Models\Character;
use App\Models\User;
use App\Rules\DisplayName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CreateCharacterController extends Controller
{
    public function __invoke(Request $request, InitialDataController $initialData): JsonResponse
    {
        // ブラウザを経由しない送信にも備え、名前と種類をサーバーで検証する。
        // 名前のunique制約は付けず、同名の妖精を許可する。
        $data = $request->validate([
            'character_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'name' => DisplayName::rules(),
            'specialty' => ['required', Rule::enum(CharacterSpecialty::class)],
        ], DisplayName::messages() + [
            'specialty.required' => 'キャラクターを選択してください。',
            'specialty.enum' => 'キャラクターを選び直してください。',
        ]);

        DB::transaction(function () use ($request, $data): void {
            // 同じユーザーからの連打・別タブでの作成を直列化する。
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            // 移籍中に先回りして新しい妖精だけを駐屯させない。
            abort_if($user->activeJourney(), 409, '移籍先に到着してから妖精を作成してください。');
            // 購入時に確保した本人の枠を完成させる。再送されても別の枠や確定済みの名前は変更しない。
            if (isset($data['character_id'])) {
                $fairy = Character::where('user_id', $user->id)->findOrFail($data['character_id']);
                if ($fairy->specialty === null) {
                    $fairy->stationed_at = now();
                    $fairy->fill(['name' => $data['name'], 'specialty' => $data['specialty']])->save();
                }

                return;
            }
            // 保存後の通信切断などで再送されても、2体目は作らず既存データを返す。
            if ($user->characters()->exists()) {
                return;
            }

            // 画面を経由しないリクエストでも、最初の妖精は入村後にのみ作成できる。
            abort_if($user->village_id === null, 409, '先に所属する村を選択してください。');

            // 関連経由で作ることで、認証ユーザーのuser_idを自動で設定する。
            // 最初の妖精なのでslot=1を使用する。
            $character = $user->characters()->make([
                'slot' => 1,
                'name' => $data['name'],
                'specialty' => $data['specialty'],
            ]);
            // 暫定の滞在村261を、初回入村で決定した開始地点に置き換える。
            // サーバー側で直接代入し、フォームからの村IDは使用しない。
            $character->village_id = $user->village_id;
            $character->stationed_at = now();
            $character->save();
        });

        // 保存完了後に既存の初期データ取得処理を呼び、同じJSON形式で返す。
        // フロントはこの結果を保存するだけで、全ページの情報を最新にできる。
        return $initialData($request);
    }
}
