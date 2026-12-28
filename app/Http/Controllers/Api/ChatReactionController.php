<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ChatReactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ChatReactionController extends Controller
{
    /** 既存の履歴・既読処理を行わず、表示中の発言IDだけで件数を照会する。 */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'chat' => ['sometimes', 'array', 'list', 'max:100'],
            'chat.*' => ['integer', 'min:1', 'distinct'],
            'boss' => ['sometimes', 'array', 'list', 'max:100'],
            'boss.*' => ['integer', 'min:1', 'distinct'],
        ]);

        return response()->json([
            'chat' => (object) ChatReactions::summaries($request->user(), 'chat', $data['chat'] ?? []),
            'boss' => (object) ChatReactions::summaries($request->user(), 'boss', $data['boss'] ?? []),
        ]);
    }

    /** 操作主体は常にログイン本人。本文への記号追加や個人メッセージの送信は行わない。 */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', Rule::in(['chat', 'boss'])],
            'message_id' => ['required', 'integer', 'min:1'],
            'reaction' => ['present', 'nullable', 'string', Rule::in(ChatReactions::KINDS)],
        ]);

        return response()->json(ChatReactions::change(
            $request->user()->id, $data['source'], (int) $data['message_id'], $data['reaction']
        ));
    }
}
