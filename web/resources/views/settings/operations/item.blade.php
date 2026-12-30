{{-- 在庫変更では同名の品をコードで識別する。 --}}
<label>アイテム<select name="item_id" class="wide" required><option value="">選択してください</option>
@foreach($items as $item)<option value="{{ $item->id }}" @selected((int)old('item_id',$chest->item_id ?? 0)===$item->id)>{{ $item->name }} （{{ $item->code }}）</option>@endforeach
</select></label>
<label>個数 <input name="quantity" type="number" min="1" max="{{ $max }}" value="{{ old('quantity',$chest->quantity ?? 1) }}" required></label>
