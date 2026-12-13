import type { PropsWithChildren } from 'react';
import { FairyActionIcon } from '../FairyActionButtons';
import GuideModal from './GuideModal';

// 地図を見ながら読み返せるよう、知りたい項目だけを展開する。
function GuideTopic({ title, children }: PropsWithChildren<{ title: string }>) {
    return (
        <details className="border-t border-amber-800/20">
            <summary className="cursor-pointer rounded py-2.5 font-semibold text-amber-950 marker:text-amber-700 hover:text-amber-800 focus-visible:outline-2 focus-visible:outline-amber-700">
                {title}
            </summary>
            <div className="space-y-2 pb-4">{children}</div>
        </details>
    );
}

/** ガイドの本文は画面ごとに管理する。段落の間には画像も配置できる。 */
export default function WorldMapGuide() {
    return (
        <GuideModal title="ワールドマップのガイド">
            <section className="space-y-2">
                <h3 className="font-semibold text-amber-950">はじめての収穫</h3>
                <p>まずは地図を指やマウスで動かし、色のついたマスを選びましょう。初めての方は「入村する」を押して、最初の妖精を作ります。</p>
                <ol className="list-decimal space-y-2 rounded-lg border border-amber-800/20 bg-amber-50/60 py-3 pr-3 pl-8 marker:font-bold marker:text-amber-800">
                    <li>収穫したいマスを選び、右上の <FairyActionIcon action="harvest" /> <strong>稲穂</strong>を押します。</li>
                    <li>妖精と「所要時間」を確認し、<strong>「出発を予約する」</strong>を押します。持ち込み品はなくても大丈夫です。</li>
                    <li>妖精が戻ったら、左上の<strong>「遠征手帳」→「収穫結果」</strong>で、獲得した品と届け先を確認しましょう。</li>
                </ol>
                <p>妖精は収穫後、出発した村に戻ります。<strong>所属村に戻れば倉庫へ、それ以外の村なら妖精のバッグへ</strong>収穫品が入ります。</p>
            </section>

            <div>
                <GuideTopic title="地図の色と線は何の目印？">
                    <p>画面下の村名や妖精名の右にある「⌖」を押すと、その場所に地図が移動します。</p>
                    <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-2">
                        <dt className="font-semibold text-green-800">緑の縁</dt><dd>あなたの所属村。荷下ろしをする本拠地です。</dd>
                        <dt className="font-semibold text-blue-800">青の縁</dt><dd>妖精の駐屯地。所属村と重なると緑と青の両方が見えます。</dd>
                        <dt className="font-semibold text-purple-800">紫の破線</dt><dd>駐屯地を移す妖精の目的地。マスを選ぶと村の情報で移動中の妖精を確認できます。</dd>
                        <dt className="font-semibold"><span className="text-red-800">赤</span>・<span className="text-blue-800">青</span>の線</dt><dd>遠征中の妖精をタップすると、行きの道は赤、帰りの道は青で表示されます。</dd>
                    </dl>
                </GuideTopic>

                <GuideTopic title="妖精から行き先を選ぶには？">
                    <p>地図上で駐屯中の妖精をタップするか、画面下の妖精名の右にある「⌖」を押します。</p>
                    <p><FairyActionIcon action="harvest" /> <strong>採集に行く</strong>　薄赤のマスから、往復できる収穫先を選びます。</p>
                    <p><FairyActionIcon action="station" /> <strong>駐屯地を移動する</strong>　薄青のマスから、新しい拠点を選びます。到着後はそこから遠征できます。あなたの所属村は変わりません。</p>
                    <p>選択中は、画面上部で採集先と駐屯地を切り替えられます。選んだ妖精と地図の位置はそのままです。「×」で選択を終了します。</p>
                    <p>村から選ぶときは真上の旗で駐屯地を変更します。灰色の旗は駐屯できないマスです。丸いメニューは外側をタップするか、Escキーで閉じられます。</p>
                </GuideTopic>

                <GuideTopic title="村の収穫品や住人を調べるには？">
                    <p>マスを選び、画面左下の村の情報を見ましょう。情報が隠れているときは下のパネルを開きます。</p>
                    <p><strong>収穫できるアイテム</strong>の絵をタップすると、品名やレア度などが分かります。★はその村独自の品です。在庫がなくなると一覧から消えます。</p>
                    {/* 駐屯できないマスには人数欄がないため、表示条件も案内する。 */}
                    <p>精霊樹のある村では、村名の下に精霊樹のレベルが表示されます。「村人」や「駐屯中の妖精」を押すと、それぞれの一覧を開けます。</p>
                    <p>自分の所属村を変えるには、移籍先で「この村に移籍」を選びます。次に移籍できるまでの期間を確認してから決めましょう。</p>
                </GuideTopic>

                <GuideTopic title="収穫にはどのくらい時間がかかる？">
                    <p>妖精の候補に出る時間は<strong>片道</strong>です。「所要時間」には出発待ち・往路・収穫・復路が含まれます。合同収穫では仲間の到着を待つこともあります。</p>
                    <p>今いるマスでの<strong>駐屯地収穫</strong>は単独限定で、妖精1体につき1日3回までです。日付は日本時間の午前0時に切り替わります。0マスでも行きと帰りに各1マス分の時間がかかります。</p>
                    <p>進み具合は「遠征手帳」→「遠征状況」で確認できます。全員が出発前なら、遠征の詳細から持ち込み品の変更や取り消しができます。</p>
                </GuideTopic>

                <GuideTopic title="仲間と合同収穫するには？">
                    <p><strong>仲間を募る</strong>　駐屯地以外の収穫先で「合同収穫を受け入れる」をオンにし、待ち時間を選んで「同行を募集する」を押します。主催を含めて3体そろうと、待ち時間が残っていても出発します。</p>
                    <p><strong>募集に参加する</strong>　収穫先のマスに立つ募集の旗を押し、募集を選びます。「参加する妖精を選ぶ」から「参加して出発する」を押すと、参加した妖精はすぐに出発します。</p>
                    <p>主催が出発した後でも、空きがあり、主催の到着予定に間に合えば参加できます。全員がそろってから収穫が始まります。</p>
                    <p><strong>同行ボーナス</strong>　2体なら各自に＋1回、3体なら各自に＋2回、収穫の抽選が増えます。獲得品は妖精ごとに決まります。</p>
                </GuideTopic>

                <GuideTopic title="鈴・花蜜・狩場の理解度の効果は？">
                    <p>出発前に「インベントリの持ち込み品」で「＋」「−」を使って調整します。合同収穫では仲間の持ち込み品も全員に効果があります。</p>
                    <p><strong>鈴</strong>は収穫の抽選を増やします。持ち込める効果は妖精1体につき合計＋3回まで。<strong>花蜜</strong>は獲得EXPを増やし、1体につき1個まで持ち込めます。</p>
                    <p><strong>狩場の理解度</strong>は同じ場所で収穫するほど上がります。妖精1体が収穫するたびに個人は1ポイント、出発時の所属村は0.2ポイント上昇します。上限はそれぞれ100％です。</p>
                    <p>次の遠征から、個人と所属村の理解度に応じて別々に追加収穫を抽選します。今の値はそのマスの村の情報で確認できます。</p>
                </GuideTopic>

                <GuideTopic title="倉庫に届かない・バッグがいっぱいのとき">
                    <p>「遠征手帳」→「収穫結果」で<strong>「帰着時はバッグに保管」</strong>と出たら、「バッグを開く」で今の中身を確認しましょう。地図上の妖精の右にある <FairyActionIcon action="bag" className="inline size-4 align-middle" /> バッグからも開けます。</p>
                    <p>所属村以外に駐屯中なら、妖精の右下の家か、バッグの「所属村へ帰還」を選びます。移動時間を確認して<strong>「帰還する」</strong>を押すと、所属村に着いたときに自動で荷下ろしします。</p>
                    {/* メニューの灰色表示と、所属村への帰還で解除できることを結び付ける。 */}
                    <p>バッグがいっぱいになると「採集に行く」がグレーになり、荷下ろしをすると再び選べます。荷下ろし後の品は「インベントリ」で確認できます。遠征手帳の届け先は帰着したときの記録なので、後から荷下ろししても変わりません。</p>
                </GuideTopic>
            </div>
        </GuideModal>
    );
}
