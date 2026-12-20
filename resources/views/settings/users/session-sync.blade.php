<script>
    // 同じブラウザの別タブで、前のユーザーのまま操作したり、個人チャンネルを購読し続けたりしない。
    (() => {
        const key = 'hivee:managed-login-changed';
        @if (session('managed_switched'))
            try { localStorage.setItem(key, String(Date.now())); } catch {}
        @endif
        const lastSwitch = () => {
            try { return localStorage.getItem(key); } catch { return null; }
        };
        const initialSwitch = lastSwitch();
        window.addEventListener('storage', event => {
            if (event.key === key) location.reload();
        });
        // 戻る操作で古いCSRFトークンや対象者の画面を復元しない。
        window.addEventListener('pageshow', event => {
            if (event.persisted && initialSwitch !== lastSwitch()) location.reload();
        });
        @if (isset($managed))
            // サーバーでの期限判定に加えて、操作のない画面でも購読を終了する。
            setTimeout(() => location.reload(), @js(max(1, $managed['expires_at'] - now()->timestamp + 1) * 1000));
        @endif
    })();
</script>
