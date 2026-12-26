<?php

namespace App\Events;

use App\Models\User;
use App\Services\Bosses\ActiveBosses;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** 出現時に接続している人への一時案内。通知箱・メール・チャット履歴には記録しない。 */
final class BossAppeared implements ShouldBroadcast
{
    private const WINDOW = 120;

    // 一時的な配信障害では短い間隔で再試行し、期限を過ぎたら配信先を返さない。
    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(private readonly int $region, private readonly array $pin) {}

    public static function announceDue(): void
    {
        // 開始分の途中で登録した開催も拾い、停止から復旧したときに古い案内を一斉配信しない。
        $now = now()->timestamp;
        $events = ActiveBosses::query($now)->where('b.starts_at', '>', $now - self::WINDOW)
            ->whereNotNull('p.id')->get();
        foreach ($events as $event) {
            $key = 'boss:appearance:'.$event->id;
            if (! Cache::add($key, true, self::WINDOW + 60)) {
                continue;
            }
            try {
                event(new self($event->prefecture_id, ActiveBosses::pin($event)));
            } catch (\Throwable $e) {
                // キューへ渡せなかった開催は次の確認で再試行する。
                Cache::forget($key);
                report($e);
            }
        }
    }

    public function broadcastAs(): string
    {
        return 'boss-appeared';
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        // キュー待ちの間に終了した開催や地域が変わったマスは案内しない。
        $now = now()->timestamp;
        if (! ActiveBosses::query($now)->where('b.id', $this->pin['id'])->where('p.id', $this->region)
            ->where('b.starts_at', '>', $now - self::WINDOW)->exists()) {
            return [];
        }

        // 遠征中は帰着先の駐屯地を使う。移転中や廃村で失った拠点・未選択枠は数えない。
        $cells = DB::table('villages')->where('prefecture_id', $this->region)->select('id');
        $visitors = DB::table('characters')->whereIn('village_id', $cells)->whereNotNull('specialty')
            ->whereNull('destination_village_id')->where('station_lost', false)->select('user_id');

        // 所属と複数の駐屯先が重なっても、退会していない所有者の個人チャンネルへ1回だけ配信。
        return User::whereNotNull('village_id')
            ->where(fn ($q) => $q->whereIn('village_id', $cells)->orWhereIn('id', $visitors))
            ->pluck('id')->map(fn ($id) => new PrivateChannel('chat.user.'.$id))->all();
    }

    public function broadcastWith(): array
    {
        return $this->pin;
    }
}
