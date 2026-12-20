import { useRef } from 'react';
import 'maplibre-gl/dist/maplibre-gl.css';
import { useWorldMap, type WorldMapInteractions } from '@/pages/world/hooks/useWorldMap';

/** マップ表示専用。ボタンやパネルはここへ入れない。 */
export default function WorldMap(interactions: WorldMapInteractions) {
    const containerRef = useRef<HTMLDivElement>(null);
    // 入村中だけクリック先を村の確認画面へ渡す。
    const { loading, failed, empty, retry } = useWorldMap(containerRef, interactions);
    // 案内・確認を閉じて候補を探している間のみ、未登録の範囲と取得失敗を見分けられるようにする。
    const selecting = !!interactions.onVillagePick && !interactions.cellSelectionLocked && !interactions.villageCandidate;

    return <>
        <div ref={containerRef} className="h-full w-full" aria-label="ワールドマップ" />
        {selecting && (failed || loading || empty) && (
            <div role="status" className="pointer-events-none absolute top-1/3 left-1/2 z-10 w-max max-w-[92vw] -translate-x-1/2 rounded border border-amber-300 bg-amber-50/95 px-4 py-3 text-center text-sm text-stone-800 shadow">
                {failed ? <>
                    村の候補を取得できませんでした。
                    <button type="button" className="world-primary-button pointer-events-auto ml-2" onClick={retry}>再試行</button>
                </> : loading ? '村の候補を探しています…' : 'この付近に登録済みの土地はありません。地図を動かして探しましょう。'}
            </div>
        )}
    </>;
}
