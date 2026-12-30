@extends('settings.operations.layout',['title'=>'ユーザー詳細'])
@section('content')
{{-- 退会情報と取引を同じ内部IDで表示する。 --}}
<section><h2>{{ $player->name ?: '名前未設定' }}　{{ '@'.$player->text_id }}　#{{ $player->id }}</h2>
<p>{{ $player->trashed() ? '退会済み' : ($player->is_test_user ? 'テスト' : '利用中') }}　所属村ID {{ $player->village_id ?: '未所属' }}　登録 {{ $player->created_at }}</p>
<p>最終取引後 {{ $balance?->balance_after ?? 0 }} コイン（有料 {{ $balance?->paid_balance_after ?? 0 }}）</p>
<div class="row"><a href="{{ route('settings.ledger',['user'=>$player->id]) }}">取引履歴</a>
@if(!$player->trashed())<a href="{{ route('settings.gifts',['user'=>$player->id]) }}">この人に配布</a>@endif</div></section>
<section><h2>妖精</h2>@forelse($fairies as $fairy)<p>{{ $fairy->name }}　Lv.{{ $fairy->level }}　駐屯地ID {{ $fairy->village_id }}　{{ $fairy->boss_sortie_id ? '討伐に参加' : ($fairy->harvest_expedition_id ? '収穫遠征に参加' : '') }}</p>@empty 未登録 @endforelse</section>
<section><h2>倉庫（装備品を除く）</h2>@forelse($stock as $item)<p>{{ $item->name }} ×{{ $item->quantity }}　確保中 {{ $item->reserved_quantity }}</p>@empty 品目なし @endforelse{{ $stock->links() }}</section>
@endsection
