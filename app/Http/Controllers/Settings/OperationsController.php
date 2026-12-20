<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\SupportController;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OperationsController
{
    // テスト・未決済・コイン消費を売上に加算しない。日付の境界は日本時間。
    private function paid()
    {
        return DB::table('shop_orders')->where(['provider' => 'stripe', 'stripe_live' => true, 'kind' => 'topup', 'status' => 'completed']);
    }

    public function index()
    {
        $today = now()->startOfDay();
        $metrics = [
            '本日の新規登録' => User::where('created_at', '>=', $today)->count().' 人',
            '本日の決済総額' => number_format($this->paid()->where('completed_at', '>=', $today)->sum('amount_jpy')).' 円',
            '未対応のお問い合わせ' => DB::table('support_requests')->where('status', 'open')->count().' 件',
            '出現中のボス' => DB::table('boss_events')->whereNull('ended_at')->where('starts_at', '<=', time())->where('ends_at', '>', time())->count().' 体',
        ];

        return view('settings.operations.dashboard', compact('metrics'));
    }

    public function player(int $id)
    {
        // 退会後の取引も元のIDで追えるようにする。メールアドレスで再登録先に結び直さない。
        $player = User::withTrashed()->findOrFail($id);
        $fairies = DB::table('characters')->where('user_id', $id)->orderBy('id')->get(['name', 'level', 'village_id', 'boss_sortie_id', 'harvest_expedition_id']);
        $stock = DB::table('user_items as s')->join('items as i', 'i.id', '=', 's.item_id')->where('s.user_id', $id)
            ->orderBy('i.name')->paginate(30, ['i.name', 's.quantity', 's.reserved_quantity']);
        $balance = DB::table('shop_coin_entries')->where('user_id', $id)->latest('id')->first();

        return view('settings.operations.player', compact('player', 'fairies', 'stock', 'balance'));
    }

    public function transactions(Request $request, bool $onlyPurchases = false)
    {
        $filter = $request->validate(['user' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:255', 'status' => 'nullable|in:completed,pending,cancelled,failed']);
        $orders = DB::table('shop_orders as o')->leftJoin('users as u', 'u.id', '=', 'o.user_id')
            ->leftJoin('shop_coin_entries as e', 'e.order_id', '=', 'o.id')
            ->select('o.*', 'u.name', 'u.text_id', 'u.deleted_at', 'e.delta', 'e.balance_after', 'e.paid_balance_after');
        if ($onlyPurchases) {
            $orders->where('o.kind', 'topup');
        }
        if ($filter['user'] ?? null) {
            $orders->where('o.user_id', $filter['user']);
        }
        if ($q = $filter['q'] ?? null) {
            $orders->where(fn ($b) => $b->where('o.reference', $q)->orWhere('o.payment_intent', $q)
                ->orWhere('o.provider_reference', $q)->orWhere('u.text_id', ltrim($q, '@'))->orWhere('u.name', $q));
        }
        if ($filter['status'] ?? null) {
            $orders->where('o.status', $filter['status']);
        }
        // 確定日時がない注文は確認待ちに絞り込んだ時に受付の新しい順に表示する。
        $rows = $orders->orderByDesc('o.completed_at')->orderByDesc('o.id')->paginate(30)->withQueryString();

        return view('settings.operations.transactions', compact('rows', 'onlyPurchases'));
    }

    public function sales(Request $request)
    {
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now()->format('Y-m');
        $start = CarbonImmutable::createFromFormat('!Y-m', $month);
        $query = $this->paid()->where('completed_at', '>=', $start)->where('completed_at', '<', $start->addMonth());
        $total = (clone $query)->selectRaw('COUNT(*) AS sales, COUNT(DISTINCT user_id) AS buyers, SUM(amount_jpy) AS yen')->first();
        $rows = $query->selectRaw('DATE(completed_at) AS day, COUNT(*) AS sales, COUNT(DISTINCT user_id) AS buyers, SUM(amount_jpy) AS yen')
            ->groupByRaw('DATE(completed_at)')->orderByDesc('day')->get();

        return view('settings.operations.sales', compact('total', 'rows', 'month'));
    }

    public function support(Request $request)
    {
        $status = $request->validate(['status' => 'nullable|in:open,working,closed'])['status'] ?? null;
        $rows = DB::table('support_requests')->when($status, fn ($q) => $q->where('status', $status))
            ->latest('id')->paginate(20)->withQueryString();

        return view('settings.operations.support', compact('rows', 'status') + ['categories' => SupportController::CATEGORIES]);
    }

    public function respond(Request $request, int $id)
    {
        // 進捗のみを記録し、自動返信は送らない。
        $input = $request->validate(['status' => 'required|in:open,working,closed']);
        DB::table('support_requests')->where('id',$id)->update($input + ['updated_at' => now()]);

        return back()->with('message','対応状況を更新しました。');
    }
}
