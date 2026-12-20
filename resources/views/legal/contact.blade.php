{{-- 販売業者と個人情報取扱事業者は同じ個人事業主。屋号と本人の氏名を併記する。 --}}
<dl>
    <dt>屋号</dt>
    <dd>{{ config('legal.trade_name') }}</dd>
    <dt>{{ $role }}</dt>
    <dd>{{ config('legal.operator') }}</dd>
    <dt>所在地</dt>
    <dd>{{ config('legal.address') }}</dd>
    <dt>電話番号</dt>
    <dd><a href="tel:{{ str_replace('-', '', config('legal.phone')) }}">{{ config('legal.phone') }}</a></dd>
    <dt>受付時間</dt>
    <dd>{{ config('legal.hours') }}</dd>
    <dt>お問い合わせ</dt>
    <dd><a href="mailto:{{ config('legal.email') }}">{{ config('legal.email') }}</a></dd>
</dl>
