<?php

namespace App\Http\Controllers\Api;

use App\Enums\ChatMessageType;
use App\Events\ChatMessage as ChatMessageEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreChatMessageRequest;
use App\Models\ChatMessage;
use App\Models\ChatBan;
use App\Models\User;
use App\Services\ShoutChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * チャット送信者とDM受信者はユーザー。村チャットは users.village_id で判定する。
 */
class ChatController extends Controller
{
    public function index(Request $request, ShoutChat $shout): JsonResponse
    {
        $user = $request->user('sanctum');
        $userId = $user?->id;
        $villageId = $user?->village_id;
        $limit = 200;

        // 旧DM行にはユーザー公開IDスナップショットがないため、関係をまとめて取得する。
        $withUsers = ['user:id,name,text_id', 'recipient:id,name,text_id'];

        $global = ChatMessage::query()
            ->with($withUsers)
            ->where('type', ChatMessageType::Global->value)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $village = $villageId !== null
            ? ChatMessage::query()
                ->with($withUsers)
                ->where('type', ChatMessageType::VillageMember->value)
                ->where('target_id', $villageId)
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
            : collect();

        $messages = $global->concat($village);

        if ($userId !== null) {
            $sent = ChatMessage::query()
                ->with($withUsers)
                ->where('type', ChatMessageType::Direct->value)
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            $received = ChatMessage::query()
                ->with($withUsers)
                ->where('type', ChatMessageType::Direct->value)
                ->where('recipient_user_id', $userId)
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            $messages = $messages->concat($sent)->concat($received)->concat($shout->history($user, $limit, $withUsers));
        }

        return response()->json([
            'messages' => $messages
                ->unique('id')
                ->sortByDesc('id')
                ->take($limit)
                ->sortBy('id')
                ->values()
                ->map(fn (ChatMessage $message): array => $message->toChatPayload()),
            'village_id' => $villageId !== null ? (int) $villageId : null,
        ]);
    }

    /** 公開IDの完全一致で、個人チャットの送り先を送信前に確認する。 */
    public function recipient(Request $request): JsonResponse
    {
        $data = $request->validate(['text_id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{3,255}\z/']], [
            'text_id.*' => '相手の公開IDを入力してください。',
        ]);
        $recipient = User::query()->matchingTextId($data['text_id'])->first(['id', 'name', 'text_id']);
        if (! $recipient || $recipient->is($request->user())) {
            throw ValidationException::withMessages([
                'text_id' => $recipient ? '自分自身には送れません。' : '宛先のユーザー公開IDが見つかりません。',
            ]);
        }

        return response()->json(['recipient' => $recipient->only(['id', 'name', 'text_id'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function read(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:200'], 'ids.*' => ['integer', 'min:1']])['ids'];
        ChatMessage::where('type', ChatMessageType::Direct->value)->where('recipient_user_id', $request->user()->id)
       ->whereKey($ids)->whereNull('recipient_read_at')->toBase()->update(['recipient_read_at' => now(), 'mail_due_at' => null]);

        return response()->json(['ok' => true]);
    }

    public function store(StoreChatMessageRequest $request, ShoutChat $shout): JsonResponse
    {
        $user = $request->user();
        $type = $request->chatType();
        $origin = $request->validated('origin_h3');
        $steps = $type->radius();
        $shoutChannels = $steps === null ? [] : $shout->channels($user, $origin, $steps);

        $message = DB::transaction(function () use ($request, $user, $type, $origin): ChatMessage {
            // 茶禁の設定・解除と同じユーザー行をロックし、送信受付後の変更も保存前に確認する。
            $sender = User::query()->lockForUpdate()->findOrFail($user->id);
            ChatBan::ensureCanSend($sender);
            $recipient = null;
            if ($type === ChatMessageType::Direct) {
                $recipient = User::query()->matchingTextId($request->validated('recipient_text_id'))
                    ->whereKey($request->validated('recipient_user_id'))->lockForUpdate()->first();
                if (! $recipient || $recipient->is($user)) {
                    throw ValidationException::withMessages([
                        'recipient_text_id' => $recipient ? '自分自身には送れません。' : '宛先が変更されたため、相手の公開IDを確認してください。',
                    ]);
                }
            }

            // 所属村を移動する処理が将来追加されても、旧所属村への誤送信を防ぐ。
            $villageId = null;
            if ($type === ChatMessageType::VillageMember) {
                $villageId = $sender->village_id;
                if ($villageId === null) {
                    throw ValidationException::withMessages([
                        'message' => 'ユーザーの所属村が設定されていません。',
                    ]);
                }
            }

            $message = new ChatMessage();
            $message->user_id = $user->id;
            $message->sender_user_text_id = $user->text_id;
            $message->type = $type;
            $message->target_id = match ($type) {
                ChatMessageType::VillageMember => (int) $villageId,
                default => null,
            };
            $message->recipient_user_id = $recipient?->id;
            $message->recipient_user_text_id = $recipient?->text_id;
            $message->origin_h3 = $origin;
            if ($recipient?->acceptsWorldMail('email_direct')) {
                $message->mail_due_at = now()->addMinutes(30);
            }
            $message->message = $request->validated('message');
            $message->ip_address = $request->ip();
            $message->user_agent = mb_substr($request->userAgent() ?? '', 0, 512);
            $message->save();

            return $message->setRelation('user', $user)->setRelation('recipient', $recipient);
        }, attempts: 3);

        $channels = match ($type) {
            ChatMessageType::Global => ['chat.global'],
            ChatMessageType::Nearby3, ChatMessageType::Nearby6 => $shoutChannels,
            ChatMessageType::VillageMember => ChatMessageEvent::villageAudience([$message->target_id]),
            ChatMessageType::Direct => array_values(array_unique([
                'chat.user.'.$user->id,
                'chat.user.'.$message->recipient_user_id,
            ])),
        };

        broadcast(new ChatMessageEvent($message, $channels));

        return response()->json(['message' => $message->toChatPayload()], 201);
    }
}
