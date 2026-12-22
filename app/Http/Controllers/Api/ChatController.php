<?php

namespace App\Http\Controllers\Api;

use App\Enums\ChatMessageType;
use App\Events\ChatMessage as ChatMessageEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreChatMessageRequest;
use App\Models\ChatMessage;
use App\Models\ChatBan;
use App\Models\User;
use App\Services\ChatMutes;
use App\Services\NormalChat;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * チャット送信者とDM受信者はユーザー。村チャットは users.village_id で判定する。
 */
class ChatController extends Controller
{
    private const HISTORY_LIMIT = 50;

    public function index(Request $request, NormalChat $normal): JsonResponse
    {
        // タブは検索範囲を狭めるだけ。所属村、送受信者、通常の閲覧権限はサーバーで決める。
        $filter = $request->validate(['filter' => ['sometimes', 'string', 'in:all,village,direct,global,normal']])['filter'] ?? 'all';
        $user = $request->user('sanctum');
        $userId = $user?->id;
        $villageId = $user?->village_id;

        // 種別ごとの上限をミュート中の投稿で埋めない。自分から相手へ送った個人チャットは残す。
        $visible = ChatMessage::query()->orderByDesc('chat_messages.id')->limit(self::HISTORY_LIMIT);
        if ($userId !== null) {
            $visible->whereNotExists(ChatMutes::matchingAuthor($userId));
        }

        $messages = new Collection();
        if ($filter === 'all' || $filter === 'global') {
            $messages = (clone $visible)->where('type', ChatMessageType::Global->value)->get();
        }
        if ($villageId !== null && ($filter === 'all' || $filter === 'village')) {
            $messages = $messages->concat((clone $visible)
                ->where('type', ChatMessageType::VillageMember->value)
                ->where('target_id', $villageId)
                ->get());
        }
        if ($userId !== null && ($filter === 'all' || $filter === 'normal')) {
            // 送信時に近くにいた人だけが、移動後も同じ発言を読める。
            $messages = $messages->concat($normal->readableBy(clone $visible, $userId)->get());
        }

        $unread = [];
        if ($userId !== null) {
            // 個人の最新50件は送受信を合わせて判定。他のタブでは未読表示に必要な列だけを読む。
            $includeDirect = $filter === 'all' || $filter === 'direct';
            $direct = (clone $visible)->where('type', ChatMessageType::Direct->value);
            if (!$includeDirect) {
                $direct->select('id', 'recipient_user_id', 'recipient_read_at');
            }
            $sent = (clone $direct)->where('user_id', $userId)->get();
            $received = (clone $direct)->where('recipient_user_id', $userId)->get();
            $personal = $sent->concat($received)->unique('id')->sortByDesc('id')->take(self::HISTORY_LIMIT);
            if ($includeDirect) {
                $messages = $messages->concat($personal);
            }
            // 履歴に表示できる本人宛の未読だけを返す。送信者や一斉配信に既読情報を渡さない。
            $unread = $personal->filter(fn (ChatMessage $message) =>
                $message->recipient_user_id === $userId && $message->recipient_read_at === null)
                ->pluck('id')->reverse()->values();
        }

        $history = $messages->sortByDesc('id')->take(self::HISTORY_LIMIT)->reverse()->values();
        // 旧DM行にはユーザー公開IDスナップショットがないため、関係をまとめて取得する。
        // 氏名と画像を読み込むのは、選択したタブで実際に表示する最大50件だけ。
        $history->load(['user:id,name,text_id,avatar', 'recipient:id,name,text_id,avatar']);

        return response()->json([
            'messages' => $history->map(fn (ChatMessage $message): array => $message->toChatPayload()),
            'unread_direct_ids' => $unread,
            'village_id' => $villageId !== null ? (int) $villageId : null,
        ])->header('Cache-Control', 'private, no-store');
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
        // 以前のタブから既読要求が遅れて届いても、現在ミュート中の受信行は更新しない。
        $viewerId = $request->user()->id;
        ChatMessage::where('type', ChatMessageType::Direct->value)->where('recipient_user_id', $viewerId)
            ->whereNotExists(ChatMutes::matchingAuthor($viewerId))
            ->whereKey($ids)->whereNull('recipient_read_at')->toBase()->update(['recipient_read_at' => now(), 'mail_due_at' => null]);

        return response()->json(['ok' => true]);
    }

    public function location(Request $request, NormalChat $normal): Response
    {
        // 測位中に別アカウントに切り替わった場合、更新・解除ともに引き継がない。
        $user = $request->user();
        abort_unless($request->header('X-World-User-Id') === (string) $user->id, 409, 'ログイン状態が変わりました。');
        $leave = $request->isMethod('delete');
        $data = validator($request->json()->all(), [
            'location_id' => ['required', 'uuid'],
            'cell' => $leave ? ['prohibited'] : ['required', 'string', 'regex:/\A88[0-9a-f]{13}\z/'],
        ], ['cell.*' => '現在地のマスを確認できませんでした。'])->validate();
        if ($leave) {
            $normal->leave($user, $data['location_id']);
        } else {
            $normal->locate($user, $data['location_id'], $data['cell']);
        }

        return response()->noContent(204, ['Cache-Control' => 'private, no-store']);
    }

    public function store(StoreChatMessageRequest $request, NormalChat $normal): JsonResponse
    {
        $user = $request->user();
        $type = $request->chatType();
        [$message, $channels] = DB::transaction(function () use ($request, $user, $type, $normal): array {
            // 茶禁の設定・解除と同じユーザー行をロックし、送信受付後の変更も保存前に確認する。
            $sender = User::query()->lockForUpdate()->findOrFail($user->id);
            ChatBan::ensureCanSend($sender);
            $readers = $type === ChatMessageType::Normal
                ? $normal->audience($sender, $request->validated('location_id')) : [];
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
            // 受信者の行ロック取得後に最新のミュート状態を参照し、本文の保存や送信応答は変えない。
            if ($recipient?->acceptsWorldMail('email_direct')
                && ! ChatMutes::pair($recipient->id, $sender->id)->sharedLock()->exists()) {
                $message->mail_due_at = now()->addMinutes(30);
            }
            $message->message = $request->validated('message');
            $message->ip_address = $request->ip();
            $message->user_agent = mb_substr($request->userAgent() ?? '', 0, 512);
            $message->save();
            if ($type === ChatMessageType::Normal) {
                $normal->recordReaders($message->id, $readers);
            }

            // 保存時に候補を固定する。配信キューではこの中から転出者を除く。
            $channels = match ($type) {
                ChatMessageType::Global => ['chat.global'],
                ChatMessageType::Normal => array_map(fn ($id) => 'chat.user.'.$id, $readers),
                ChatMessageType::VillageMember => ChatMessageEvent::villageAudience([$message->target_id]),
                ChatMessageType::Direct => array_values(array_unique([
                    'chat.user.'.$user->id,
                    'chat.user.'.$message->recipient_user_id,
                ])),
            };

            return [$message->setRelation('user', $user)->setRelation('recipient', $recipient), $channels];
        }, attempts: 3);

        broadcast(new ChatMessageEvent($message, $channels));

        return response()->json(['message' => $message->toChatPayload()], 201);
    }
}
