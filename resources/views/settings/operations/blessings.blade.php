@extends('settings.operations.layout', ['title' => '祝福の累計報酬'])
@push('assets')
@viteReactRefresh
@vite('resources/js/settings/blessings.tsx')
@endpush
@section('content')
{{-- 変更した段階だけ保存する。選択中の品目は検索してもリストから落とさない。 --}}
<p>奉納で集めた祝福を地形ごとに数え、各段階で1回ずつ付与します。報酬内容は全地形共通です。</p>
<p>アイテムは倉庫に届き、無償コインは残高に加わります。未設定の段階は設定後の初回奉納で付与し、配布済みの段階は再配布しません。</p>
<div id="blessing-editor" data-props="{{ json_encode($props, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE) }}">
    <p>報酬設定を読み込んでいます…</p>
</div>
@endsection
