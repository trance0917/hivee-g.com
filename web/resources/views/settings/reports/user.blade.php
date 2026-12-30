{{-- 論理削除後や外部キーが解除された後も、当時の通報は確認できるようにする。 --}}
@if ($user)
    <span class="block break-all font-semibold">{{ $user->name ?: '名前未設定' }}</span>
    <span class="block break-all text-sm text-slate-600">{{ $user->text_id ? '@'.$user->text_id : 'ID未設定' }}</span>
@else
    <span class="text-sm text-slate-500">退会済み</span>
@endif
