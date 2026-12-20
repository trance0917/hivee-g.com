import axios from 'axios';
import {useEffect, useState} from 'react';

type Post = {id: number; title: string; body: string; category: string; published_at: string};
type Feed = {items: Post[]; has_more: boolean};

// ゲームの起動処理から分離し、お知らせの読み込み中や失敗時にもログインできるようにする。
export default function Announcements() {
    const [feed, setFeed] = useState<Feed | null>(null);
    const [page, setPage] = useState(1);
    const [failed, setFailed] = useState(false);
    const [attempt, retry] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        setFailed(false);
        setFeed(null);
        axios.get<Feed>('/api/announcements', {
            params: {page}, signal: controller.signal, loadingScope: false,
        }).then(({data}) => {
            if (!controller.signal.aborted) setFeed(data);
        }).catch(() => {
            if (!controller.signal.aborted) setFailed(true);
        });
        return () => controller.abort();
    }, [page, attempt]);

    const move = (next: number) => {
        setPage(next);
        // 長い本文の末尾から移っても、新しいページの先頭から読めるようにする。
        const heading = document.getElementById('news');
        heading?.focus({preventScroll: true});
        heading?.scrollIntoView({block: 'start'});
    };

    return <section id="news" tabIndex={-1} className="home-news" aria-labelledby="news-title">
        <div className="home-section-heading">
            <small lang="en">News</small>
            <h2 id="news-title">お知らせ</h2>
        </div>
        <div className="home-feed" aria-live="polite">
            {failed ? <p>お知らせを読み込めませんでした。<button type="button" onClick={() => retry(a => a + 1)}>再読み込み</button></p>
                : !feed ? <p>お知らせを読み込んでいます…</p>
                : feed.items.length === 0 ? <p>現在、公開中のお知らせはありません。</p>
                : feed.items.map(post =>
                    <details key={post.id} name="news-entry">
                        <summary>
                            {/* 日時はAPIが返した日本時間をそのまま表示し、本文はプレーンテキストで扱う。 */}
                            <time dateTime={post.published_at}>{post.published_at.slice(0, 10).replaceAll('-', '.')}</time>
                            <span>{post.category}</span>
                            <strong>{post.title}</strong>
                        </summary>
                        <p>{post.body}</p>
                    </details>
                )}
        </div>
        {(page > 1 || feed?.has_more) && <nav aria-label="お知らせのページ">
            {page > 1 && <button type="button" onClick={() => move(page - 1)}>‹ 新しいお知らせ</button>}
            {feed?.has_more && <button type="button" onClick={() => move(page + 1)}>以前のお知らせ ›</button>}
        </nav>}
    </section>;
}
