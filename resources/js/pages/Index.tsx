import {useEffect, useState} from 'react';
import {Link, useNavigate} from 'react-router-dom';
import Header from '@/components/Header';
import LegalLinks from '@/components/LegalLinks';
import {useLoginModalStore} from '@/stores/useLoginModalStore';
import {useUser} from '@/stores/useInitialDataStore';
import LoginBonus from './world/components/LoginBonus';
import {bossAssetUrl} from './world/bossAssets';
import Announcements from './Announcements';
import './Home.css';

const chapters = [
    {
        title: '妖精と出会う',
        image: '/assets/images/index/companions.webp',
        text: '弓を携えた狩猟系と、草花を集める採集系。最初の相棒を選び、名前をつけましょう。同じ場所を訪れても、妖精によって持ち帰るものが変わります。',
    },
    {
        title: '地図を旅して、村を育てる',
        image: '/assets/images/index/village.webp',
        text: '現実の地図に広がる六角形のマスが冒険の舞台。妖精を収穫に送り、集めた素材を村の精霊樹に捧げましょう。村のみんなの力で、木は少しずつ大きくなります。',
    },
    {
        title: '仲間とボスに挑む',
        // トップの討伐紹介にも、地図と討伐詳細に対応する烏天狗の立ち絵を使う。
        image: bossAssetUrl('yuki', 'webp'),
        text: '山や海にボスが現れたら、妖精を現地へ。戦闘の時刻になると、集まった妖精たちが力を合わせて戦います。討伐に成功すると、貢献度に応じて追加の報酬も。',
    },
];

export default function Index() {
    const openLoginModal = useLoginModalStore(state => state.openLoginModal);
    const user = useUser();
    const navigate = useNavigate();
    const [leaving, setLeaving] = useState(false);

    useEffect(() => {
        if (!user && new URLSearchParams(window.location.search).get('is_login') === '1') openLoginModal();
        // SPAの初期化後も、管理画面などからの見出しへの直接リンクを有効にする。
        const target = location.hash.slice(1);
        if (target === 'guide' || target === 'news') document.getElementById(target)?.scrollIntoView();
    }, [user, openLoginModal]);

    useEffect(() => {
        if (!leaving) return;
        // アニメーション完了後に遷移。別画面へ移った場合に遅れて再遷移しない。
        const timer = window.setTimeout(() => navigate('/world'), 420);
        return () => window.clearTimeout(timer);
    }, [leaving, navigate]);

    const play = user ? (
        <Link to="/world" className="home-play" onClick={event => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0 ||
                matchMedia('(prefers-reduced-motion: reduce)').matches) return;
            event.preventDefault();
            setLeaving(true);
        }}>ワールドへ</Link>
    ) : <button type="button" className="home-play" onClick={openLoginModal}>今すぐプレイ</button>;

    return <>
        {/* ワールドと同様、受取状態を画面名とユーザーIDの組み合わせで区別する。 */}
        {user && !user.profile_setup_required && <LoginBonus key={'login-bonus-' + user.id} owner={user.id}/>}
        <div id="home" className={'home-page' + (leaving ? ' is-leaving' : '')}>
            <Header/>
            <main>
                <section className="home-hero" aria-label="Hivee">
                    {/* 横と縦で構図を変え、村人と2人の妖精の顔をタイトルから離す。 */}
                    <picture>
                        <source media="(orientation: portrait)" srcSet="/assets/images/index/valley-mobile.webp"/>
                        <img src="/assets/images/index/valley.webp" alt="" fetchPriority="high" width="1774" height="887"/>
                    </picture>
                    <div className="home-title">
                        <h1>
                            <img src="/assets/images/index/hivee.webp" alt="Hivee" width="1280" height="418" fetchPriority="high"/>
                            <span>ハイビー</span>
                        </h1>
                        <p>いつもの街で、妖精と村を育てよう。</p>
                        {play}
                    </div>
                    <a href="#news" className="home-scroll" aria-label="お知らせへ">
                        <svg viewBox="0 0 30 16" width="26" fill="none" stroke="currentColor" strokeWidth="1.5" aria-hidden="true"><path d="M2 2l13 10L28 2"/></svg>
                    </a>
                </section>
                {/* ニュースコンテンツは管理画面から公開した記事だけを表示する。 */}
                <Announcements/>
                <section id="guide" className="home-guide" aria-labelledby="guide-title">
                    <div className="home-section-heading">
                        <small lang="en">Guide</small>
                        <h2 id="guide-title">ゲーム紹介</h2>
                    </div>
                    <div className="home-chapters">
                        {chapters.map((chapter, i) => <article key={chapter.title}>
                            <img loading="lazy" src={chapter.image} alt="" width="600" height="375"/>
                            <div><small aria-hidden="true">0{i+1}</small><h3>{chapter.title}</h3></div>
                            <p>{chapter.text}</p>
                        </article>)}
                    </div>
                    {/* ゲーム開始前にも、地図や奉納の操作を確認できる。 */}
                    <a className="home-play-guide" href="/guide">遊び方ガイドを読む →</a>
                    {play}
                </section>
            </main>
            <footer className="home-footer">
                <small>© Hivee</small>
                {/* SNS連携を始める前でも、販売条件と個人情報の扱いを確認できる。 */}
                <LegalLinks context="home" />
                <a href="#home">ページの先頭へ ↑</a>
            </footer>
        </div>
    </>;
}
