import axios from 'axios';
import {useEffect, useState} from 'react';

export type DestinationMode = 'harvest' | 'station';
type Selection = {fairy: number; mode: DestinationMode};
export const destinationPrompt = {
    // 未開村のマスと村の周辺も狩場として選べる。
    harvest: '採集に行くマスを選んでください',
    station: '移動先の駐屯地を選んでください',
};
export const DESTINATION_GUIDE = 'world:destination-guide';

export function useFairyDestinations() {
    const [selection, setSelection] = useState<Selection | null>(null);
    const [result, setResult] = useState<{selection: Selection; hexes: Set<string>; range?: number; error?: string} | null>(null);
    useEffect(() => {
        if (!selection) return;
        const controller = new AbortController();
        // 装備による延長を含む距離は、候補と一緒にサーバーから受け取る。
        axios.get<{hexes: string[]; range: number}>('/api/characters/'+selection.fairy+'/destinations', {
            params: {mode: selection.mode}, signal: controller.signal, loadingScope: false,
        }).then(({data}) => {
            if (!controller.signal.aborted) setResult({selection, hexes: new Set(data.hexes), range:data.range});
        }).catch(error => {
            if (!controller.signal.aborted) setResult({selection, hexes: new Set(), error:
                (axios.isAxiosError(error) && error.response?.data?.message) || '行き先を取得できませんでした。'});
        });
        return () => controller.abort();
    }, [selection]);
    const current = result?.selection === selection ? result : null;
    return {selection, setSelection, hexes: current?.hexes,
        // 駐屯だけは、所属村の外周でもう一度制限されることを選択中にも示す。
        message: current?.error ?? (!current ? '行き先を確認中…' : !current.hexes.size ? '選べる行き先がありません。' : selection && destinationPrompt[selection.mode]
            + (selection.mode === 'station' ? '（所属村と駐屯地から各'+current.range+'マス以内・帰還自由）' : '（駐屯地から直線'+current.range+'マス以内）'))};
}
