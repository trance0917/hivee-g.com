<?php

namespace App\Http\Controllers\Settings;

use App\Models\Item;
use App\Models\User;
use App\Services\RewardCatalog;
use App\Services\OperatorGifts;
use App\Services\ShopCatalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GiftController
{
    public function index(Request $request, OperatorGifts $gifts, ShopCatalog $shop)
    {
        $filter = $request->validate(['state' => 'nullable|in:active,done,stopped', 'user' => 'nullable|integer|min:1']);
        $rows = DB::table('operator_gifts as g')->leftJoin('users as u', 'u.id', '=', 'g.user_id')
            ->select('g.*', 'u.name as recipient', 'u.text_id')
            ->selectSub(DB::table('operator_gift_deliveries')->whereColumn('gift_id', 'g.id')->selectRaw('count(*)'), 'issued')
            ->when(($filter['state'] ?? '') === 'active', fn ($q) => $q->whereNotNull('g.next_at')->orderBy('g.next_at'))
            ->when(($filter['state'] ?? '') === 'done', fn ($q) => $q->whereNull('g.next_at')->whereNull('g.stopped_at'))
            ->when(($filter['state'] ?? '') === 'stopped', fn ($q) => $q->whereNotNull('g.stopped_at'))
            ->orderByDesc('g.id')->paginate(20)->appends($request->only('state'));

        // 祝福の累計報酬と同じ品目一覧を使う。
        $catalog = RewardCatalog::items($shop);
        $templates = DB::table('operator_gift_templates')->orderByDesc('id')->get()->map(fn ($row) => [
            'name' => $row->name, 'contents' => json_decode($row->contents, true, flags: JSON_THROW_ON_ERROR),
        ]);
        $recipient = isset($filter['user']) ? User::findOrFail($filter['user'], ['id', 'name', 'text_id']) : null;
        $props = ['items' => $catalog, 'templates' => $templates, 'recipient' => $recipient?->only('id', 'name', 'text_id'),
            'endpoint' => route('settings.gifts', [], false), 'token' => csrf_token()];

        return view('settings.operations.gifts', [
            'rows' => $rows, 'lines' => $gifts->lines($rows->pluck('id')->all()), 'props' => $props,
        ]);
    }

    public function recipients(Request $request)
    {
        // 送付相手を確認するための公開情報だけを返す。退会者は対象外。
        $term = $request->validate(['q' => 'required|string|max:80'])['q'];
        $users = User::query();
        if (preg_match('/^#?([0-9]+)$/D', $term, $m)) {
            $users->whereKey($m[1]);
        } elseif (str_starts_with($term, '@')) {
            $users->where('text_id', substr($term, 1));
        } else {
            $users->where('name', 'like', addcslashes($term, '\\%_').'%')->orWhere('text_id', $term);
        }

        return $users->orderBy('id')->limit(10)->get(['id', 'text_id', 'name'])->map(fn ($u) => $u->only('id', 'name', 'text_id'));
    }

    private function contents(Request $request): array
    {
        // 従来の単品フォームからの再送も、同じ明細検証を通す。
        $request->mergeIfMissing(['coins' => 0, 'items' => $request->has('item_id') ? [$request->only('item_id', 'quantity')] : []]);
        $data = $request->validate([
            'title' => 'required|string|max:80', 'message' => 'nullable|string|max:500',
            'coins' => 'required|numeric|integer|between:0,1000000',
            'items' => 'present|array|list|max:50', 'items.*' => 'array:item_id,quantity',
            'items.*.item_id' => 'required|numeric|integer|min:1|distinct',
            'items.*.quantity' => 'required|numeric|integer|between:1,999',
        ], [
            'title.required' => 'プレゼントのタイトルを入力してください。',
            'coins.*' => '無償コインは0〜1,000,000枚の整数で指定してください。',
            'items.max' => 'アイテムは50種類まで追加できます。',
            'items.*.item_id.distinct' => '同じアイテムの個数はまとめて指定してください。',
            'items.*.quantity.*' => '個数は1〜999個の整数で指定してください。',
        ]);
        if (! $data['items'] && ! $data['coins']) {
            throw ValidationException::withMessages(['items' => 'アイテムか無償コインを指定してください。']);
        }
        $ids = array_column($data['items'], 'item_id');
        if (count($ids) !== Item::whereKey($ids)->count()) {
            throw ValidationException::withMessages(['items' => '選択したアイテムが見つかりません。']);
        }

        return $data;
    }

    public function template(Request $request)
    {
        // 誤配布を防ぐため、宛先・確認チェック・配布予定はテンプレートに保存しない。
        $name = $request->validate(['name' => 'required|string|max:80'])['name'];
        $contents = $this->contents($request);
        try {
            DB::table('operator_gift_templates')->insert(['name' => $name,
                'contents' => json_encode($contents, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => '同名のテンプレートがあります。別の名前を指定してください。']);
        }

        return response()->json(compact('name', 'contents'), 201);
    }

    public function distribute(Request $request, OperatorGifts $gifts)
    {
        $request->mergeIfMissing(['mode' => 'now']);
        $data = $request->validate([
            'reference' => 'required|uuid', 'audience' => 'required|in:one,all',
            'user_id' => 'exclude_unless:audience,one|required|numeric|integer|min:1',
            'confirm_all' => 'required_if:audience,all|accepted_if:audience,all',
            'mode' => 'required|in:now,once,weekly',
            'starts_at' => 'exclude_if:mode,now|required|date_format:Y-m-d\TH:i|after:now',
            'last_on' => 'exclude_unless:mode,weekly|nullable|date_format:Y-m-d',
            'expires_at' => ['nullable', 'date_format:Y-m-d\TH:i', $request->input('mode') === 'now' ? 'after:now' : 'after:starts_at'],
        ], [
            'user_id.*' => '配布するユーザーを選んでください。', 'confirm_all.*' => '全員配布の確認が必要です。',
            'starts_at.*' => '配布日時は現在より後の日時を指定してください。',
            'expires_at.*' => '受取期限は配布日時より後の日時を指定してください。',
        ]);
        if (isset($data['user_id']) && ! User::whereKey($data['user_id'])->exists()) {
            throw ValidationException::withMessages(['user_id' => '対象ユーザーが見つかりません。']);
        }
        if (isset($data['last_on']) && $data['last_on'] < substr($data['starts_at'], 0, 10)) {
            throw ValidationException::withMessages(['last_on' => '終了日は初回配布日以降にしてください。']);
        }
        // 全員へ在庫を一斉に書き込まず、受取時に本人の倉庫へ反映する。
        $gifts->register($data + $this->contents($request));

        return $request->expectsJson() ? response()->noContent() : redirect()->route('settings.gifts')->with('message', 'プレゼントを登録しました。');
    }

    public function stop(int $id)
    {
        // 公開済みの回は変更せず、まだ発行していない分だけを止める。
        $count = DB::table('operator_gifts')->where('id', $id)->whereNotNull('next_at')
            ->update(['next_at' => null, 'stopped_at' => now()]);

        return back()->with('message', $count ? '今後の配布を停止しました。' : '停止できる予約はありません。');
    }
}
