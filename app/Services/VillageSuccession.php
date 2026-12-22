<?php

namespace App\Services;

use App\Models\User;
use App\Models\Village;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** 移籍と退会で同じ村長継承ルールを使い、候補は現在の村長本人だけに表示する。 */
final class VillageSuccession
{
    public static function preview(User $actor): array
    {
        if (! $actor->village_id || ! Village::whereKey($actor->village_id)->where('mayor_user_id', $actor->id)->exists()) {
            return ['is_mayor' => false, 'candidates' => []];
        }

        // 公開IDは表示専用。確認後にIDの変更・再利用があっても別人を指名しない。
        $candidates = self::candidates($actor)
            ->get(['users.id', 'users.name', 'users.text_id', 'c.contribution_bps'])
            ->map(fn (User $user) => [
                'id' => $user->id, 'text_id' => $user->text_id ?? '', 'name' => $user->name,
                'contribution' => (int) $user->contribution_bps / 100,
            ])->all();

        return ['is_mayor' => true, 'candidates' => $candidates];
    }

    /** 本人と旧村をロックした同じ取引内で、所属を変える直前に呼ぶ。 */
    public static function handOver(User $actor, ?Village $home, ?int $nominee): void
    {
        $isHome = $home && $home->id === $actor->village_id;
        if ($nominee !== null && (! $isHome || $home->mayor_user_id !== $actor->id)) {
            throw ValidationException::withMessages(['successor_id' => '後任を指名できるのは現在の村長だけです。']);
        }
        // 旧村の村長欄が空、または退会者を指していても、実際に残る村人で判定する。
        if (! $isHome || ($home->mayor_user_id !== $actor->id && $home->mayor_user_id !== null
            && $home->residents()->whereKey($home->mayor_user_id)->lockForUpdate()->first(['id']))) {
            return;
        }

        // 確認後に転出・退会した候補を見逃さず、指名失敗を自動継承にすり替えない。
        $next = self::candidates($actor)
            ->when($nominee !== null, fn ($q) => $q->whereKey($nominee))
            ->lockForUpdate()->first(['users.id']);
        if ($nominee !== null && ! $next) {
            throw ValidationException::withMessages(['successor_id' => '指名した村人が見つかりません。後任を選び直してください。']);
        }

        // 無人になっても7日間は村名・精霊樹・所属する土地を維持する。妖精の駐屯数は問わない。
        $home->mayor_user_id = $next?->id;
        if (! $next && $home->center_village_id === $home->id) {
            $home->disbands_at = now()->addDays(7);
        }
        $home->save();
    }

    /** 村民手帳と同じ村ごとの熟練度貢献を使う。同点は在籍開始の古い順、不明は最後。 */
    private static function candidates(User $actor): Builder
    {
        return User::query()->where('users.village_id', $actor->village_id)->where('users.id', '<>', $actor->id)
            ->leftJoin('village_mastery_contributions as c', fn ($join) => $join
                ->on('c.home_id', '=', 'users.village_id')->on('c.user_id', '=', 'users.id'))
            ->orderByRaw('COALESCE(c.contribution_bps, 0) DESC')
            ->orderByRaw('users.village_joined_at IS NULL')->orderBy('users.village_joined_at')->orderBy('users.id');
    }
}
