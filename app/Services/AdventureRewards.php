<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class AdventureRewards
{
    // 進捗を別カウンターに複写せず、取り消しを除いた実際の帰着・奉納履歴から判定する。
    public function progress(User $player): array
    {
        $owner = $player->id;
        $today = CarbonImmutable::now('Asia/Tokyo')->startOfDay();
        $from = $today->setTimezone(config('app.timezone'));
        $until = $from->addDay();
        $returns = DB::table('harvest_expedition_members')->where('user_id', $owner)->where('cancelled', false)->whereNotNull('settled_at');
        $offerings = DB::table('spirit_tree_events')->where('user_id', $owner)->where('kind', 'offering');
        $steps = [
            ['村に入る', (bool) $player->village_id],
            ['妖精を収穫に送り、帰りを待つ', $returns->exists()],
            ['所属村から遠征し、帰着時に自動で荷下ろしする', (clone $returns)->where('unloaded_at_return', true)->exists()],
            ['精霊樹に素材を奉納する', $offerings->exists()],
        ];
        $day = $today->toDateString();
        $quests = [
            'tutorial' => ['はじめての冒険', ! in_array(false, array_column($steps, 1), true)],
            'return' => ['遠征から1回帰着', $returns->where('settled_at', '>=', $from)->where('settled_at', '<', $until)->exists()],
            'offering' => ['精霊樹に1回奉納', $offerings->where('created_at', '>=', $from)->where('created_at', '<', $until)->exists()],
        ];
        $items = DB::table('items')->whereIn('code', array_column(config('adventure'), 0))->get()->keyBy('code');
        $rewards = [];
        foreach ($quests as $key => [$label, $ready]) {
            [$code, $quantity] = config("adventure.$key");
            $id = $key === 'tutorial' ? $key : "$key:$day";
            $item = $items->get($code);
            $rewards[$id] = ['key' => $id, 'label' => $label, 'ready' => $ready && $item && $quantity > 0,
                'item' => $item?->name ?? '準備中', 'quantity' => $quantity, 'item_id' => $item?->id];
        }
        $claims = DB::table('player_reward_claims')->where('user_id', $owner)->whereIn('reward_key', array_keys($rewards))->pluck('reward_key');
        foreach ($rewards as $id => &$reward) {
            $reward['claimed'] = $claims->contains($id);
        }
        unset($reward);
        // 配布時点で存在した本人分か全員分だけ。受取済みの大量の配布履歴は表示しない。
        $gifts = DB::table('operator_gifts as g')->join('items as i', 'i.id', '=', 'g.item_id')
            ->where(fn ($q) => $q->where('g.user_id', $owner)->orWhere(fn ($all) => $all->whereNull('g.user_id')->where('g.last_user_id', '>=', $owner)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('player_reward_claims as c')->where('c.user_id', $owner)
                ->whereColumn('c.reward_key', 'g.reference'))
            ->orderBy('g.id')->limit(50)->get(['g.*', 'i.name']);
        foreach ($gifts as $gift) {
            $rewards[$gift->reference] = ['key' => $gift->reference, 'label' => $gift->title, 'ready' => true,
                'claimed' => false, 'item' => $gift->name, 'quantity' => $gift->quantity, 'item_id' => $gift->item_id];
        }

        return ['steps' => $steps, 'day' => $day, 'rewards' => array_values($rewards)];
    }

    public function receive(int $owner, string $key): void
    {
        DB::transaction(function () use ($owner, $key) {
            $player = User::lockForUpdate()->findOrFail($owner);
            $claim = ['user_id' => $owner, 'reward_key' => $key];
            if (DB::table('player_reward_claims')->where($claim)->exists()) {
                return;
            }
            // 日付を含むキーを照合し、日付変更前のボタンから翌日分を消費させない。
            $reward = collect($this->progress($player)['rewards'])->firstWhere('key', '===', $key);
            abort_unless($reward && $reward['ready'], 409, '受取条件を確認してください。');
            DB::table('player_reward_claims')->insert($claim + ['item_id' => $reward['item_id'], 'quantity' => $reward['quantity'], 'created_at' => now()]);
            WarehouseStock::change($owner, $reward['item_id'], $reward['quantity']);
        }, 3);
    }
}
