import LogoutButton from './LogoutButton';
import {useLoginModalStore} from '@/stores/useLoginModalStore';
import {useUser} from '@/stores/useInitialDataStore';

// ヘッダーのログインと「今すぐプレイ」は同じSNS選択を開く。
export default function Header() {
    const openLoginModal = useLoginModalStore(state => state.openLoginModal);
    const user = useUser();
    const account = <>
        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.6">
            <circle cx="12" cy="7.5" r="4.1"/>
            <path d="M4 21v-1a8 6.2 0 0 1 16 0v1z"/>
        </svg>
        {user ? 'ログアウト' : 'ログイン'}
    </>;

    return <header className="home-header">
        <nav aria-label="メインメニュー">
            <a href="#home">ホーム</a>
            <a href="#guide">ゲーム紹介</a>
            <a href="#news">お知らせ</a>
        </nav>
        {user
            ? <LogoutButton className="home-account">{account}</LogoutButton>
            : <button type="button" onClick={openLoginModal} className="home-account">{account}</button>}
    </header>;
}
