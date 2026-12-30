@extends('settings.operations.layout',['title'=>'隠し宝箱'])
@push('assets')
@vite('resources/js/settings/villageDrops.ts')
@endpush
@section('content')
{{-- 候補だけを送る。実際の配置先はサーバーが選ぶ。 --}}
<section><div class="row"><h2>{{ $chest ? '宝箱を編集' : '新しい宝箱' }}</h2>@if($chest)<a href="{{ route('settings.treasures') }}">新規作成に戻る</a>@endif</div>
<form method="post" action="{{ route('settings.treasures.save',$chest?->id) }}">@csrf
<label>宝箱の名前<input class="wide" name="name" value="{{ old('name',$chest?->name) }}" maxlength="60" required></label>
@include('settings.operations.item',['max'=>99])
<label>配置 <select name="enabled"><option value="1">有効</option><option value="0" @selected((string)old('enabled',$chest->enabled ?? 1)==='0')>停止</option></select></label>
<p>候補を2〜500マス選んでください。実際の配置は1か所です。発見されるたびにほかの候補へ移ります。</p>
<button class="primary" type="button" data-village-map>地図から候補を選ぶ</button>
{{-- 候補が多くても保存操作を隠さない。マスの一覧は確認したいときだけ開く。 --}}
<details style="margin:14px 0"><summary style="cursor:pointer"><span id="candidate-count">候補 {{ count($cells) }} マス</span>　選択内容を確認</summary>
<div id="treasure-cells" class="row" style="margin-top:10px;max-height:220px;overflow:auto">@foreach((array)old('cells',$cells) as $cell)@if(is_string($cell))<input type="hidden" name="cells[]" value="{{ $cell }}">@endif @endforeach</div></details>
<button type="submit">宝箱を保存</button></form></section>
@foreach($rows as $r)<article><div class="row"><a href="?edit={{ $r->id }}">{{ $r->name }} を編集</a>
<strong>{{ $r->item }} ×{{ $r->quantity }}</strong> {{ $r->enabled ? '有効' : '停止中' }}　候補 {{ $r->candidates }}マス　発見 {{ $r->generation-1 }}回</div><small>現在地 {{ $r->hex_id }}</small></article>@endforeach
{{ $rows->links() }}
<dialog id="village-map-picker" style="width:min(94vw,1050px);margin:auto;padding:14px;border-radius:14px">
<div class="row"><h2 id="selected-count">候補を選ぶ</h2><button type="button" data-close-map>選択を終える</button></div>
<p>マスを押すと追加、もう一度押すと解除します。</p>
<div id="village-map" style="height:60dvh"></div>
<input type="hidden" name="hex"><strong id="map-village"></strong><p id="map-status"></p></dialog>
@endsection
