import { topics, type TopicId } from './playGuide';
import './GuideAnswer.css';

// ページと小窓のどちらでも、結論の下に操作や具体例を並べる。
export default function GuideAnswer({ id }: { id: TopicId }) {
    const topic = topics[id];
    return <div className="guide-answer">
        <p>{topic.answer}</p>
        <dl>
            {topic.notes.map(([label, text]) => <div key={label}>
                <dt>{label}</dt>
                <dd>{text}</dd>
            </div>)}
        </dl>
    </div>;
}
