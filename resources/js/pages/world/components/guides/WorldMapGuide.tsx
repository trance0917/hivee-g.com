import GuideModal from './GuideModal';

/** ガイドの本文は画面ごとに管理する。段落の間には画像も配置できる。 */
export default function WorldMapGuide() {
    return (
        <GuideModal title="ワールドマップのガイド">
            <section>
                <h3 className="font-semibold">村を調べる</h3>
                <p>地図を指やマウスで動かして、色のついたマスを選びましょう。初めての方はここで所属する村を選べます。入村後は、選んだ村の村人や駐屯中の妖精の数、精霊樹のレベルを確認できます。</p>
            </section>
            <section>
                <h3 className="font-semibold">村の丸いボタンを使う</h3>
                <p>村を選ぶと、その村が地図の中央に移動して右側に丸いボタンが開きます。上から順に、村を中央に表示、拡大、縮小、初期位置に戻る、閉じる、の操作ができます。</p>
            </section>
            <section>
                <h3 className="font-semibold">所属村や妖精を見つける</h3>
                <p>緑の縁はあなたの所属村、青の縁は妖精の駐屯地です。下のパネルで村や妖精の名前の右にあるボタンを押すと、その場所に地図が移動します。</p>
            </section>
        </GuideModal>
    );
}
