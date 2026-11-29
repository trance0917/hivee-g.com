import axios from 'axios';
import { useEffect, useId, useState } from 'react';
import { useWorldStore } from '../../stores/useWorldStore';
import { useWorldUIStore } from '../../stores/useWorldUIStore';
import PanelFrame from './PanelFrame';

type VillageDetails = {
    id: number;
    name: string | null;
    residents_count: number;
    stationed_characters_count: number;
    level: number;
};

type Result = { hex: string; village: VillageDetails } | { hex: string; error: string };

/** 右上に、最後にクリックした村の情報を表示する。 */
export default function HexInfoPanel() {
    const activeHex = useWorldStore((state) => state.activeHex);
    const isOpen = useWorldUIStore((state) => state.windows.hexInfo);
    const closeWindow = useWorldUIStore((state) => state.closeWindow);
    const loadingScope = useId();
    const [result, setResult] = useState<Result | null>(null);

    useEffect(() => {
        if (!isOpen || !activeHex) return;
        const controller = new AbortController();
        setResult(null);
        // 連続してセルをクリックしたときは、古い村の応答で上書きしない。
        axios.get<VillageDetails>('/api/villages/' + encodeURIComponent(activeHex), {
            signal: controller.signal, loadingScope,
        }).then(({ data }) => {
            if (!controller.signal.aborted) setResult({ hex: activeHex, village: data });
        }).catch((error) => {
            if (controller.signal.aborted) return;
            const status = axios.isAxiosError(error) ? error.response?.status : undefined;
            const message = status === 404 ? 'このマスに村は登録されていません。'
                : status === 401 ? '村の情報を見るにはログインしてください。'
                    : '村の情報を取得できませんでした。';
            setResult({ hex: activeHex, error: message });
        });
        return () => controller.abort();
    }, [isOpen, activeHex, loadingScope]);

    if (!isOpen) return null;
    const current = result?.hex === activeHex ? result : null;
    const village = current && 'village' in current ? current.village : null;

    return (
        <div className="pointer-events-auto absolute right-[30px] top-[50px] z-20 w-72 max-w-[calc(100vw-2rem)]">
            <PanelFrame title={village?.name || '村の情報'} titleTooltip={village ? '村ID: ' + village.id : undefined}
                loadingScope={loadingScope} onClose={() => closeWindow('hexInfo')}>
                {village ? (
                    <dl className="space-y-2 px-2 py-1 text-sm">
                        <div className="flex justify-between gap-2"><dt>村人</dt><dd>{village.residents_count} 人</dd></div>
                        <div className="flex justify-between gap-2"><dt>駐屯中の妖精</dt><dd>{village.stationed_characters_count} 体</dd></div>
                        <div className="flex justify-between gap-2"><dt>精霊樹のレベル</dt><dd>Lv {village.level}</dd></div>
                    </dl>
                ) : (
                    <p className="px-2 py-1 text-sm text-slate-500" role="status">
                        {current && 'error' in current ? current.error : activeHex ? '村の情報を読み込み中…' : 'マップ上のマスを選んでください。'}
                    </p>
                )}
            </PanelFrame>
        </div>
    );
}
