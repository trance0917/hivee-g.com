import GuideAnswer from './GuideAnswer';
import GuideModal from './GuideModal';
import { topics, type TopicId } from './playGuide';

// 操作中の小窓には最も関係の深い答えを表示し、関連項目は必要なときだけ開く。
export default function PanelGuide({ topic, related = [] }: { topic: TopicId; related?: TopicId[] }) {
    return <GuideModal compact title="遊び方ガイド">
        <section>
            <h3 className="mb-3 text-base font-bold text-emerald-950">{topics[topic].question}</h3>
            <GuideAnswer id={topic}/>
        </section>
        {related.length > 0 && <div>
            {related.map(id => <details key={id} className="border-t border-amber-800/25">
                <summary className="cursor-pointer py-2 font-semibold text-amber-950">{topics[id].question}</summary>
                <GuideAnswer id={id}/>
            </details>)}
        </div>}
        <a className="block py-2 text-center text-emerald-900 underline underline-offset-4"
            href={'/guide#' + topic} target="_blank" rel="noopener">遊び方ガイドを別タブで読む ↗</a>
    </GuideModal>;
}
