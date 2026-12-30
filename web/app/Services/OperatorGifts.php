<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OperatorGifts
{
    /** 配布内容は登録後に変更しない。初回も再送時も同じ受付番号で1件に集約する。 */
    public function register(array $data): void
    {
        DB::transaction(function () use ($data) {
            $now = CarbonImmutable::now()->startOfSecond();
            $start = $data['mode'] === 'now' ? $now : CarbonImmutable::parse($data['starts_at']);
            $expires = isset($data['expires_at']) ? CarbonImmutable::parse($data['expires_at']) : null;
            abort_if($expires && $expires <= $start, 422, '受取期限は配布後にしてください。');

            // 旧単品欄は単品だけに残し、実際の付与はすべて明細から行う。
            $single = count($data['items']) === 1 ? $data['items'][0] : null;
            $record = [
                'reference' => $data['reference'], 'user_id' => $data['user_id'] ?? null,
                'title' => $data['title'], 'message' => $data['message'] ?? null, 'coins' => $data['coins'],
                'item_id' => $single['item_id'] ?? null, 'quantity' => $single['quantity'] ?? 0,
                'last_user_id' => 0, 'mode' => $data['mode'], 'created_at' => $now,
                'starts_at' => $start, 'next_at' => $start, 'last_on' => $data['last_on'] ?? null,
                // 毎週の期限も初回と同じ間隔。即時配布の秒端数は指定した分の先頭に揃える。
                'claim_minutes' => $expires ? (int) $start->startOfMinute()->diffInMinutes($expires) : null,
            ];
            try {
                $id = DB::table('operator_gifts')->insertGetId($record);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // 通信断後に宛先・内容を変更して再送しても、別の配布を成功扱いしない。
                $old = DB::table('operator_gifts')->where('reference', $record['reference'])->lockForUpdate()->firstOrFail();
                $oldItems = DB::table('operator_gift_items')->where('gift_id', $old->id)->pluck('quantity', 'item_id');
                $newItems = collect($data['items'])->pluck('quantity', 'item_id');
                $same = $old->user_id === (isset($record['user_id']) ? (int) $record['user_id'] : null)
                    && $old->title === $record['title'] && $old->message === $record['message']
                    && $old->coins === (int) $record['coins'] && $oldItems->all() == $newItems->all()
                    && $old->mode === $record['mode'] && $old->last_on === $record['last_on']
                    && ($record['mode'] === 'now' || $old->starts_at === $start->toDateTimeString())
                    && ($old->claim_minutes ? CarbonImmutable::parse($old->starts_at)->startOfMinute()
                        ->addMinutes($old->claim_minutes)->toDateTimeString() : null) === $expires?->toDateTimeString();
                if (! $same) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'reference' => 'この受付番号の配布は登録済みです。閉じて配布一覧を確認してください。',
                    ])->status(409);
                }

                return;
            }
            if ($data['items']) {
                DB::table('operator_gift_items')->insert(array_map(
                    fn ($line) => ['gift_id' => $id, 'item_id' => $line['item_id'], 'quantity' => $line['quantity']],
                    $data['items']
                ));
            }
            if ($start <= $now) {
                $this->publishDue($id, $now);
            }
        }, 3);
    }

    /** 全ユーザーへ一斉に書き込まず、配布1回につき1行だけ作る。遅延時も元の予定日時を使う。 */
    private function publishDue(int $id, CarbonImmutable $now): void
    {
        $gift = DB::table('operator_gifts')->where('id', $id)->where('next_at', '<=', $now)->lockForUpdate()->first();
        if (! $gift) {
            return;
        }
        $at = CarbonImmutable::parse($gift->next_at);
        $limit = $gift->user_id ?? User::max('id') ?? 0;
        DB::table('operator_gift_deliveries')->insert([
            'gift_id' => $id, 'available_at' => $at, 'last_user_id' => $limit,
            'reference' => $gift->starts_at === $gift->next_at ? $gift->reference : (string) Str::uuid(),
            'expires_at' => $gift->claim_minutes ? $at->startOfMinute()->addMinutes($gift->claim_minutes) : null,
        ]);
        $next = $at->addWeek();
        $repeat = $gift->mode === 'weekly' && (! $gift->last_on || $next->toDateString() <= $gift->last_on);
        DB::table('operator_gifts')->where('id', $id)->update(['next_at' => $repeat ? $next : null]);
    }

    public function runDue(): void
    {
        $now = CarbonImmutable::now();
        // 予定時刻の索引から少量ずつ処理し、再起動後の未発行分は次の実行でも拾う。
        $ids = DB::table('operator_gifts')->where('next_at', '<=', $now)->orderBy('next_at')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(fn () => $this->publishDue($id, $now), 3);
        }
    }

    /** 一覧と受取で同じ宛先・期限を確認し、遅延中に登録した人に過去分を渡さない。 */
    private function available(User $player): Builder
    {
        $now = now();
        return DB::table('operator_gift_deliveries as d')->join('operator_gifts as g', 'g.id', '=', 'd.gift_id')
            ->where('d.available_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('d.expires_at')->orWhere('d.expires_at', '>', $now))
            ->where(fn ($q) => $q->where('g.user_id', $player->id)->orWhere(fn ($all) => $all
                ->whereNull('g.user_id')->where('d.last_user_id', '>=', $player->id)
                ->when($player->created_at, fn ($a) => $a->where('d.available_at', '>=', $player->created_at))))
            ->select('d.reference', 'd.gift_id', 'd.available_at', 'd.expires_at', 'g.title', 'g.message', 'g.coins');
    }

    public function lines(array $ids): Collection
    {
        // 全品目を一括取得。装備を含め、購入時と同じ画像・レアリティで受取内容を表示する。
        return DB::table('operator_gift_items as l')->join('items as i', 'i.id', '=', 'l.item_id')
            ->join('item_categories as c', 'c.id', '=', 'i.category_id')->whereIn('l.gift_id', $ids)
            ->orderBy('l.item_id')->get(['l.gift_id', 'l.item_id', 'l.quantity', 'i.name', 'i.code', 'i.rarity', 'c.code as category'])
            ->groupBy('gift_id');
    }

    public function pending(User $player): array
    {
        // 配布時点で存在した本人分か全員分だけ。受取済みの大量の配布履歴は表示しない。
        $gifts = $this->available($player)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('player_reward_claims as c')->where('c.user_id', $player->id)
                ->whereColumn('c.reward_key', 'd.reference'))
            ->orderBy('d.id')->limit(50)->get();
        $lines = $this->lines($gifts->pluck('gift_id')->all());
        $rewards = [];
        foreach ($gifts as $gift) {
            $items = $lines->get($gift->gift_id, collect());
            $single = $items->count() === 1 ? $items->first() : null;
            $rewards[$gift->reference] = ['key' => $gift->reference, 'label' => $gift->title, 'ready' => true,
                'claimed' => false, 'message' => $gift->message, 'coins' => $gift->coins,
                'available_at' => $gift->available_at, 'expires_at' => $gift->expires_at, 'items' => $items->values(),
                'item' => $single?->name, 'quantity' => $single?->quantity ?? 0, 'item_id' => $single?->item_id];
        }

        return $rewards;
    }

    /** 呼び出し元でユーザーをロック済み。全明細・無償分・受取記録をまとめて確定する。 */
    public function claim(User $player, string $key): void
    {
        $gift = $this->available($player)->where('d.reference', $key)->first();
        abort_unless($gift && $gift->reference === $key, 409, '対象外または受取期限を過ぎたプレゼントです。');
        $items = $this->lines([$gift->gift_id])->get($gift->gift_id, collect());
        $single = $items->count() === 1 ? $items->first() : null;
        DB::table('player_reward_claims')->insert(['user_id' => $player->id, 'reward_key' => $key,
            'item_id' => $single?->item_id, 'quantity' => $single?->quantity ?? 0, 'created_at' => now()]);
        foreach ($items as $line) {
            WarehouseStock::change($player->id, $line->item_id, $line->quantity);
        }
        if ($gift->coins > 0) {
            ShopWallet::gift($player->id, $key, $gift->title, $gift->coins);
        }
    }
}
