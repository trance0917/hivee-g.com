<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Item;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LoginBonusController extends Controller
{
    public function index(Request $request)
    {
        $input = $request->validate(['day' => ['sometimes', 'integer', 'between:0,4294967295']]);
        $day = (int) ($input['day'] ?? 0);
        $schedule = DB::table('login_bonus_rewards as r')->join('items as i', 'i.id', '=', 'r.item_id')
            ->orderBy('r.streak_day')->orderBy('r.item_id')
            ->get(['r.streak_day', 'r.item_id', 'r.quantity', 'i.name'])->groupBy('streak_day');

        return view('settings.login-bonuses', ['day' => $day, 'schedule' => $schedule,
            'items' => Item::orderBy('name')->get(['id', 'name'])]);
    }

    public function save(Request $request)
    {
        $input = $request->validate([
            'day' => ['required', 'integer', 'between:0,4294967295'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'integer', 'distinct', 'exists:items,id'],
            'items.*.quantity' => ['required', 'integer', 'between:1,65535'],
        ]);
        $day = (int) $input['day'];
        DB::transaction(function () use ($day, $input) {
            DB::table('login_bonus_rewards')->where('streak_day', $day)->delete();
            $rows = [];
            foreach ($input['items'] as $item) {
                $rows[] = ['streak_day' => $day, 'item_id' => $item['item_id'], 'quantity' => $item['quantity']];
            }
            DB::table('login_bonus_rewards')->insert($rows);
        }, 3);

        return redirect()->route('settings.login-bonuses.index', ['day' => $day])->with('status', '報酬を保存しました。');
    }

    public function remove(Request $request)
    {
        $input = $request->validate(['day' => ['required', 'integer', 'between:1,4294967295']]);
        DB::table('login_bonus_rewards')->where('streak_day', $input['day'])->delete();

        return redirect()->route('settings.login-bonuses.index', ['day' => $input['day']])->with('status', 'この日を既定報酬に戻しました。');
    }
}
