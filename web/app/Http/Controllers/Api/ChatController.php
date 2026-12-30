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
use App\Services\PlazaChat;
use Illuminate\Database\Eloquent\Builder;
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
        $data = $request->validate([
            'filter' => ['sometimes', 'string', 'in:all,village,plaza,direct,global,normal'],
            'village_id' => ['sometimes', 'integer', 'min:1'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $filter = $data['filter'] ?? 'all';
        // 非表示は「すべて」の履歴だけに適用。個別に開いた部屋の読み書きや未読には使わない。
        $hidden = $this->hiddenRooms($filter === 'all' ? $request->query('hidden') : null);
        $user = $request->user('sanctum');
        $userId = $user?->id;
        $villageId = $user?->village_id;

        // 種別ごとの上限をミュート中の投稿で埋めない。自分から相手へ送った個人チャットは残す。
        $visible = ChatMessage::query()->orderByDesc('chat_messages.id')->limit(self::HISTORY_LIMIT);
        if ($userId !== null) {
            $visible->whereNotExists(ChatMutes::matchingAuthor($userId));
        }

        $messages = new Collection();
        if ($filter === 'global' || ($filter === 'all' && ! isset($hidden['global']))) {
            $messages = (clone $visible)->where('type', ChatMessageType::Global->value)->get();
        }
        if ($villageId !== null && ($filter === 'village' || ($filter === 'all' && ! isset($hidden['village'])))) {
            $messages = $messages->concat((clone $visible)
                ->where('type', ChatMessageType::VillageMember->value)
                ->where('target_id', $villageId)
                ->get());
        }
        if ($villageId !== null && ($filter === 'all' || $filter === 'plaza')) {
            // 所属村の履歴と混ぜず、交流広場に今も参加できる村の発言だけを対象にする。
            $plaza = (clone $visible)->where('type', ChatMessageType::Plaza->value)
                ->whereIn('target_id', PlazaChat::readableIds($userId))
                ->whereNotIn('target_id', $hidden['plaza']);
            if ($filter === 'plaza' && isset($data['village_id'])) {
                $plaza->where('target_id', $data['village_id']);
            }
            $messages = $messages->concat($plaza->get());
        }
        if ($userId !== null && ($filter === 'normal' || ($filter === 'all' && ! isset($hidden['normal'])))) {
            // 送信時に近くにいた人だけが、移動後も同じ発言を読める。
            $messages = $messages->concat($normal->readableBy(clone $visible, $userId)->get());
        }

        $unread = $partners = [];
        $includeDirect = $filter === 'all' || $filter === 'direct';
        if ($userId !== null) {
            // 個人の最新50件は送受信を合わせて判定。他のタブでは未読表示に必要な列だけを読む。
            $partnerId = $filter === 'direct' && isset($data['user_id']) ? (int) $data['user_id'] : null;
            $filtered = $partnerId !== null || $hidden['direct'] !== [];
            $direct = (clone $visible)->where('type', ChatMessageType::Direct->value);
            $recent = clone $direct;
            if (! $includeDirect || $filtered) {
                $recent->select('id', 'user_id', 'recipient_user_id', 'recipient_read_at');
            }
            $personal = $this->directHistory($recent, $userId);
            if ($includeDirect) {
                // 会話を絞っても他の相手の未読・切替候補は残し、その相手との過去50件を別途読む。
                $partners = $this->directPartners($personal, $userId);
                $messages = $messages->concat($filtered
                    ? $this->directHistory($direct, $userId, $partnerId, $hidden['direct']) : $personal);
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
            ...($includeDirect ? ['direct_partners' => $partners] : []),
            'village_id' => $villageId !== null ? (int) $villageId : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** 「すべて」で非表示にする部屋だけを受け取る。指定されたIDから参加資格は推測しない。 */
    private function hiddenRooms(mixed $input): array
    {
        $hidden = ['direct' => [], 'plaza' => []];
        if ($input === null || $input === '') {
            return $hidden;
        }
        // 最長は direct: と19桁のID、区切り1文字。保存上限を超えた201件目は判定だけに使う。
        $rooms = is_string($input) && strlen($input) <= 5400 ? explode(',', $input, 201) : [];
        if (! $rooms || count($rooms) > 200) {
            throw ValidationException::withMessages(['hidden' => '非表示の部屋は200件まで指定できます。']);
        }
        foreach ($rooms as $room) {
            if (in_array($room, ['village', 'normal', 'global'], true)) {
                $hidden[$room] = true;
            } elseif (preg_match('/\A(direct|plaza):([1-9][0-9]{0,18})\z/', $room, $match)
                && (string) (int) $match[2] === $match[2]) {
                $hidden[$match[1]][] = (int) $match[2];
            } else {
                throw ValidationException::withMessages(['hidden' => '非表示にする部屋を確認してください。']);
            }
        }

        return $hidden;
    }

    /** 受信箱と送信箱を本人に固定した上で、件数を絞る前に相手を指定する。 */
    private function directHistory(Builder $direct, int $userId, ?int $partnerId = null, array $hiddenIds = []): Collection
    {
        $sent = (clone $direct)->where('user_id', $userId);
        $received = (clone $direct)->where('recipient_user_id', $userId);
        if ($partnerId !== null) {
            $sent->where('recipient_user_id', $partnerId);
            $received->where('user_id', $partnerId);
        }
        if ($hiddenIds) {
            // 部屋の非表示は送受信の両方、ミュートは相手の発言だけに効く。宛先が消えた旧送信控えも残す。
            $sent->where(fn ($q) => $q->whereNull('recipient_user_id')->orWhereNotIn('recipient_user_id', $hiddenIds));
            $received->whereNotIn('user_id', $hiddenIds);
        }

        return $sent->get()->concat($received->get())->unique('id')->sortByDesc('id')->take(self::HISTORY_LIMIT);
    }

    /** 最近の相手を新着順で返す。送信履歴に残っていても、ミュート中・退会済みの相手は候補から外す。 */
    private function directPartners(Collection $personal, int $userId): array
    {
        $ids = $personal->toBase()->map(static fn (ChatMessage $line) =>
            (int) $line->user_id === $userId ? $line->recipient_user_id : $line->user_id)
            ->filter()->unique()->diff([$userId]);
        if ($ids->isEmpty()) {
            return [];
        }
        $users = User::whereKey($ids->all())->whereNotExists(ChatMutes::matchingAuthor($userId, 'users.id'))
            ->get(['id', 'name', 'text_id'])->keyBy('id');

        return $ids->map(static fn ($id) => $users->get($id)?->only(['id', 'name', 'text_id']))
            ->filter()->values()->all();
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
            // 駐屯状況と廃村期限を保存時に再確認し、本人が交流できない中心IDの指定を防ぐ。
            if ($type === ChatMessageType::Plaza) {
                PlazaChat::ensureCanSend($sender, (int) $request->validated('village_id'));
            }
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

            // 別端末の移籍と直列化し、古い画面の下書きを新しい所属村へ転送しない。
            $villageId = null;
            if ($type === ChatMessageType::VillageMember) {
                $villageId = $sender->village_id;
                if ($villageId === null) {
                    throw ValidationException::withMessages([
                        'message' => 'ユーザーの所属村が設定されていません。',
                    ]);
                }
                abort_if((int) $villageId !== $request->integer('village_id'), 409, '所属村が変わったため、送信しませんでした。');
            }

            $message = new ChatMessage();
            if ($type === ChatMessageType::VillageMember && $request->filled('mention_user_id')) {
                // @の後の文字列を解釈せず、選択した村民の在籍と表示名を保存直前に確認する。
                $member = User::whereKey($request->integer('mention_user_id'))->where('village_id', $villageId)
                    ->where('id', '<>', $sender->id)->sharedLock()->first(['id', 'name']);
                if (! $member) {
                    throw ValidationException::withMessages(['mention_user_id' => '所属村のほかの村民を選び直してください。']);
                }
                $message->mention_user_id = $member->id;
                $message->mention_name = $member->name;
            }
            $message->user_id = $user->id;
            $message->sender_user_text_id = $user->text_id;
            $message->type = $type;
            $message->target_id = match ($type) {
                ChatMessageType::VillageMember => (int) $villageId,
                ChatMessageType::Plaza => (int) $request->validated('village_id'),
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
                ChatMessageType::Plaza => PlazaChat::audience((int) $message->target_id),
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
