<?php

namespace App\Services\Bosses;

use App\Models\BossEvent;
use App\Models\Village;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class BossSetup
{
    public const ZONE = 'Asia/Tokyo';

    public const LEADS = [0, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 48, 72, 96, 120, 144, 168];

    // 派遣や戦果は複製せず、登録時の最大HP・倍率適用前の反撃・日本時間の日時を復元する。
    public static function fromEvent(BossEvent $event): array
    {
        $at = fn ($time) => CarbonImmutable::createFromTimestamp($time, self::ZONE);
        $end = $at($event->ends_at);

        return [
            'hex' => $event->hex_id,
            'start' => $at($event->starts_at)->format('Y-m-d\TH:i'),
            'day' => $end->format('Y-m-d'),
            'hour' => $end->hour,
            'lead' => intdiv($event->starts_at - $event->visible_at, 3600),
            'period' => intdiv($event->period, 60),
            'counter' => $event->rules['base_counter'] ?? $event->rules['counter'],
        ] + $event->rules;
    }

    // 共通の許可項目だけを保存。使い回すテンプレートは日時・場所が未定でもよい。
    public static function validate(Request $r, bool $template = false): array
    {
        $required = $template ? 'nullable' : 'required';
        $input = $r->validate([
            'code' => ['required', 'string', Rule::in(array_keys(Catalog::BOSSES))],
            'hex' => [$required, 'string', 'max:32', 'exists:villages,hex_id'],
            'start' => [$required, 'date_format:Y-m-d\TH:i'],
            'day' => [$required, 'date_format:Y-m-d'],
            'hour' => [$required, 'integer', 'between:0,23'],
            'period' => 'required|integer|in:15,30,60',
            'lead' => ['required', 'integer', Rule::in(self::LEADS)],
            'hp' => 'required|integer|between:1,100000000', 'counter' => 'required|integer|between:1,100000',
            'scale' => 'required|integer|between:1,1000', 'exp' => 'required|integer|between:1,10000',
            'hunt' => 'required|integer|between:1,1000', 'gather' => 'required|integer|between:1,1000',
            'rates' => 'required|array|list|size:3', 'rates.*' => 'required|array|list|size:4',
            'rates.*.*' => 'bail|required|numeric|decimal:0,1|between:0,100',
            'names' => 'missing',
        ], [
            'hex.required' => '地図から出現マスを選んでください。',
            'hex.exists' => '登録済みのマスを選択してください。',
            'hp.between' => '最大HPは1〜100,000,000で入力してください。',
            'counter.between' => '基礎反撃は1〜100,000で入力してください。',
            'scale.between' => '反撃倍率は1〜1,000%で入力してください。',
            'hunt.between' => '狩猟から受ける倍率は1〜1,000%で入力してください。',
            'gather.between' => '採集から受ける倍率は1〜1,000%で入力してください。',
            'exp.between' => '1撃のEXPは1〜10,000で入力してください。',
            'rates.*.*' => '提供割合は0〜100%の範囲で0.1%単位で入力してください。',
            'names.missing' => '素材名は固定です。画面を再読み込みしてください。',
        ]);
        // 列ごとに抽選と同じ精度で確認し、小数の加算誤差による登録拒否を防ぐ。
        foreach ($input['rates'] as $pool => $rates) {
            $total = array_sum(RewardRates::weights($rates));
            if ($total !== RewardRates::TOTAL) {
                $label = ['参加', '貢献', '確定'][$pool];
                throw ValidationException::withMessages(['rates' => $label.'の提供割合は合計'.($total / 10).'%です。100%にしてください。']);
            }
            $input['rates'][$pool] = array_map('floatval', $rates);
        }
        if (isset($input['start'], $input['day'], $input['hour'])) {
            [$start, $end, $period] = self::times($input);
            if ($end - $start < $period) {
                throw ValidationException::withMessages(['day' => '終了は初戦以降にしてください。']);
            }
        }

        return $input;
    }

    private static function times(array $input): array
    {
        return [
            CarbonImmutable::parse($input['start'], self::ZONE)->timestamp,
            CarbonImmutable::parse($input['day'], self::ZONE)->setTime((int) $input['hour'], 0)->timestamp,
            (int) $input['period'] * 60,
        ];
    }

    public static function schedule(array $input): BossEvent
    {
        [$start, $end, $period] = self::times($input);

        return DB::transaction(function () use ($start, $end, $period, $input) {
            // 同じマスへの並行登録は、村のロックを取ってから予告を含む期間を照合する。
            $v = Village::where('hex_id', $input['hex'])->lockForUpdate()->first();
            if (! $v) {
                throw ValidationException::withMessages(['hex' => '登録済みのマスを選択してください。']);
            }
            if ($start < now()->startOfMinute()->timestamp) {
                throw ValidationException::withMessages(['start' => '出現開始を現在以降に変更してください。']);
            }
            $visible = $start - $input['lead'] * 3600;
            if (BossEvent::where('village_id', $v->id)->whereNull('ended_at')->where('visible_at', '<', $end)->where('ends_at', '>', $visible)->exists()) {
                throw ValidationException::withMessages(['hex' => '同じマスの予告・出現期間が重なっています。']);
            }
            // 素材はアイテムマスタから開催時点の名前を保存し、開催設定からは変更しない。
            $rules = Catalog::templates()[$input['code']];
            foreach (['exp', 'hp', 'hunt', 'gather', 'scale'] as $k) {
                $rules[$k] = (int) $input[$k];
            }
            $rules['base_counter'] = (int) $input['counter'];
            $rules['counter'] = max(1, intdiv($rules['base_counter'] * $rules['scale'], 100));
            $rules['area'] = $v->terrain->name;
            $rules['rates'] = $input['rates'];

            return BossEvent::create(['rules' => $rules, 'village_id' => $v->id, 'hp' => $rules['hp'], 'starts_at' => $start, 'ends_at' => $end,
                'period' => $period, 'visible_at' => $visible, 'next_at' => $start + $period]);
        }, 3);
    }
}
