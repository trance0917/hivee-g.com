@extends('settings.operations.layout',['title'=>'討伐工房の必要素材数'])
@section('content')
{{-- 変更は次の製作から適用する。 --}}
@foreach($rows as $r)<section><form method="post" class="row" action="{{ route('settings.forge.cost',$r->id) }}">@csrf @method('PATCH')
<label>{{ $r->name }} × <input aria-label="必要数" name="quantity" type="number" min="1" max="999" value="{{ $r->quantity }}" required></label>
<span>→ {{ $r->product }} ×1</span><button type="submit">保存</button></form></section>@endforeach
@endsection
