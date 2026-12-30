<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class SpiritTreeController extends Controller
{
    private const SOURCES = ['harvest' => '収穫物', 'boss' => 'ボス素材'];
    private const GRADES = ['normal' => 'ノーマル', 'rare' => 'レア', 'super_rare' => 'スーパーレア', 'epic' => 'エピック'];
    private const MAX_COUNT = 999999;

    public function index(Request $request): View
    {
        $levels = $this->levels();
        $selected = $request->query('level', array_key_first($levels));
        abort_unless(is_scalar($selected) && isset($levels[$selected]), 404);
        $level = (int) $selected;
        // 選択肢は5刻みなので、直前の1レベル分は全レベルの累計EXP表から求める。
        $curve = config('progression.spirit_tree');
        $requiredExp = $curve[$level] - $curve[$level - 1];

        // 各節目の保存済み条件を一覧とフォームの両方で使う。未設定時の行は閲覧だけでは作らない。
        $settings = DB::table('spirit_tree_requirements')->whereIn('level', array_keys($levels))
            ->pluck('requirements', 'level');

        return view('settings.spirit-tree', [
            'level' => $level, 'levels' => $levels,
            'requiredExp' => $requiredExp,
            'settings' => $settings->map(fn ($value) => json_decode($value, true, flags: JSON_THROW_ON_ERROR)),
            'version' => $this->version($level, $settings->get($level)),
            'sources' => self::SOURCES, 'grades' => self::GRADES, 'maxCount' => self::MAX_COUNT,
        ]);
    }

    public function update(Request $request, string $level): RedirectResponse
    {
        abort_unless(isset($this->levels()[$level]), 404);
        $level = (int) $level;
        // 全8欄を明示して送る。空欄は0個とし、欠落した欄を意図せず解除しない。
        $input = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'requirements' => ['required', 'array:'.implode(',', array_keys(self::SOURCES)), 'size:'.count(self::SOURCES)],
            'requirements.*' => ['required', 'array:'.implode(',', array_keys(self::GRADES)), 'size:'.count(self::GRADES)],
            'requirements.*.*' => ['bail', 'nullable', 'numeric', 'integer', 'between:0,'.self::MAX_COUNT],
        ], [
            'version.*' => '設定画面を開き直してください。',
            'requirements.*.*.*' => '必要数には0〜'.number_format(self::MAX_COUNT).'の整数を入力してください。',
            'requirements.*' => '収穫物とボス素材の全グレードを指定してください。',
        ]);
        $requirements = array_map(fn ($counts) => array_map('intval', $counts), $input['requirements']);
        $saved = DB::transaction(function () use ($level, $input, $requirements): bool {
            // 別の管理者が同じLvを先に変更した場合は、古い編集内容で上書きしない。
            $query = DB::table('spirit_tree_requirements')->where('level', $level);
            $current = $query->lockForUpdate()->value('requirements');
            if ($this->version($level, $current) !== $input['version']) {
                return false;
            }
            $row = ['requirements' => json_encode($requirements, JSON_THROW_ON_ERROR), 'updated_at' => now()];
            if ($current === null) {
                return (bool) $query->insertOrIgnore(['level' => $level] + $row);
            }
            $query->update($row);

            return true;
        }, 3);

        $redirect = to_route('settings.spirit-tree.index', ['level' => $level]);

        return $saved
            ? $redirect->with('status', "Lv.{$level}の成長条件を保存しました。")
            : $redirect->withErrors(['version' => '別の画面で更新されたため保存しませんでした。最新の内容を確認してください。']);
    }

    private function levels(): array
    {
        // レベル上限を解放したときも、必要EXP表に存在する5の倍数だけを編集対象にする。
        return array_filter(config('progression.spirit_tree'), fn ($level) => $level > 0 && $level % 5 === 0, ARRAY_FILTER_USE_KEY);
    }

    private function version(int $level, ?string $requirements): string
    {
        return hash('sha256', serialize([$level, $requirements]));
    }
}
