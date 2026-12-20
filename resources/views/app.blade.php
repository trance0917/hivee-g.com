<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>setting.hivee-g.com</title>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/main.tsx'])
</head>
<body>
@if(session('login_error'))<p role="alert">{{ session('login_error') }}</p>@endif
<div id="app" data-model-stages="{{ json_encode($modelStages) }}"></div>
@if ($managed = session(\App\Services\ManagedLogin::KEY))
    @include('settings.users.session')
@endif
@include('settings.users.session-sync')
</body>
</html>
