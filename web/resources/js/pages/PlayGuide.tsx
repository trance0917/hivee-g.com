import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { chapters, matchesTopic, topics, type TopicId } from './world/components/guides/playGuide';
import GuideAnswer from './world/components/guides/GuideAnswer';
import './PlayGuide.css';

// 3つの操作からも、ゲームの各小窓からも同じ設問へ案内する。
const steps = [
    { id: 'start', label: '妖精を送る', text: '近くのマスで稲穂を選ぶ', image: 'characters/avatar-gatherer.png' },
    { id: 'results', label: '収穫を確認する', text: '遠征手帳で届け先を見る', image: 'items/harvest/wild_grape.webp' },
    { id: 'offering', label: '村を育てる', text: '倉庫の素材を精霊樹に奉納', image: 'trees/stage-4.webp' },
] satisfies { id: TopicId; label: string; text: string; image: string }[];

function PlayGuide() {
    const [query, setQuery] = useState('');
    const matches = new Set(chapters.flatMap(chapter => chapter.ids).filter(id => matchesTopic(id, query)));

    useEffect(() => {
        // 初回描画前のフラグメント移動と、戻る・進むで開いた設問にも対応する。
        function reveal() {
            const topic = document.getElementById(window.location.hash.slice(1));
            if (!(topic instanceof HTMLDetailsElement)) return;
            if (topic.closest('[hidden]')) setQuery('');
            topic.open = true;
            requestAnimationFrame(() => {
                topic.querySelector('summary')?.focus({ preventScroll: true });
                topic.scrollIntoView({ block: 'start' });
            });
        }
        reveal();
        window.addEventListener('hashchange', reveal);
        return () => window.removeEventListener('hashchange', reveal);
    }, []);

    return <>
        <nav className="guide-steps" aria-label="最初にやること">
            {steps.map(({ id, label, text, image }, index) => <a href={'#' + id} key={id}
                onClick={event => {
                    // 同じリンクをもう一度押した場合も閉じた設問を開く。
                    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                    setQuery('');
                    const topic = document.getElementById(id);
                    if (topic instanceof HTMLDetailsElement) topic.open = true;
                }}>
                <img src={'/assets/images/' + image} alt="" width="72" height="72"/>
                <span><strong><i>0{index + 1}</i>{label}</strong>{text}</span>
            </a>)}
        </nav>
        <div className="guide-search">
            <h2>知りたいことを探す</h2>
            <label>
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.7" aria-hidden="true">
                    <circle cx="10" cy="10" r="6.5"/><path d="m15 15 6 6"/>
                </svg>
                <input type="search" value={query} aria-label="遊び方を検索" placeholder="例　バッグ、駐屯、鈴"
                    onChange={event => setQuery(event.target.value)}/>
            </label>
        </div>
        <div className="guide-result" role="status">
            {query.trim() && (matches.size ? matches.size + '件の解説が見つかりました' : '見つかりませんでした。短い言葉でもう一度お試しください。')}
            {query && <button type="button" onClick={() => setQuery('')}>すべて表示</button>}
        </div>
        {/* 絞り込んでも開閉状態とリンク先を保持する。 */}
        {chapters.map(({ title, ids }) => <section className="guide-chapter" key={title} hidden={!ids.some(id => matches.has(id))}>
            <h3>{title}</h3>
            <div>{ids.map(id => <details key={id} id={id} hidden={!matches.has(id)}>
                <summary>{topics[id].question}</summary>
                <GuideAnswer id={id}/>
            </details>)}</div>
        </section>)}
        <footer><a href="#">ページの先頭へ ↑</a></footer>
    </>;
}

createRoot(document.getElementById('play-guide')!).render(<PlayGuide/>);
