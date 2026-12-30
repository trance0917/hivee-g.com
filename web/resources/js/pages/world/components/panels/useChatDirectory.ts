import {useEffect, useReducer, useState} from 'react';
import axios from 'axios';
import {useCharacters, useInitialDataStore} from '@/stores/useInitialDataStore';
import {useBossBoard} from '../bosses/state';
import type {Trip} from '../expeditions/types';
import type {RoomDirectory} from './chatRoomState';

// 妖精の出発・帰着は資格の再照会のきっかけにだけ使う。周囲マスの所属や駐屯の判定はサーバーが行う。
export function useChatDirectory(owner:number | undefined, village:number | null, trips:Trip[], open:boolean, hidden:string|undefined,
    mutedKey:string, onUpdate:(data:RoomDirectory, history:boolean)=>void) {
    const stays = useCharacters().map(c=>[c.id,c.village_id,c.destination_village_id].join(':')).join(',');
    const raids = useBossBoard(s=>s.active.map(a=>[a.character_id,a.event_id,a.next_at].join(':')).join(','));
    const journeys = trips.flatMap(t=>t.members.filter(m=>m.mine && !m.settled_at && t.state !== 'done')
        .map(m=>[t.id,m.id,m.departed_at,t.departed_at].join(':'))).join(',');
    const activity = [stays, raids, journeys].join('/');
    const [result, setResult] = useState<{activity:string; data:RoomDirectory; receivedAt:number}>();
    const [failure, setFailure] = useState('');
    const [changed, setChanged] = useState(false);
    const [version, refresh] = useReducer(n=>n+1, 0);
    // 入村前も個人・公開の絞り込みを共有し、別端末での初回入村も検知する。
    const enabled = !!owner;

    useEffect(()=>{
        if (!enabled) return;
        const controller = new AbortController();
        let timer:number | undefined;
        async function load(history:boolean) {
            try {
                const {data} = await axios.get<RoomDirectory>('/api/chat/rooms', {
                    params:{history:history ? 1 : 0, hidden:history ? hidden : undefined}, loadingScope:false, signal:controller.signal,
                });
                if (controller.signal.aborted) return;
                if (data.user_id !== owner || data.village_id !== village) {
                    // 別端末の移籍後は旧村の本文と入力を即座に外す。所属変更が確定すればセッションごと作り直す。
                    setChanged(true);
                    setResult(undefined);
                    setFailure('所属村が変わりました。画面を再読み込みしてください。');
                    const initial = await axios.get('/api/initial-data',{signal:controller.signal,loadingScope:false});
                    if (!controller.signal.aborted && useInitialDataStore.getState().user?.id === owner) {
                        useInitialDataStore.getState().setInitialData(initial.data);
                    }
                    return;
                }
                setChanged(false);
                setFailure('');
                data.receivedAt = Date.now();
                setResult({activity, data, receivedAt:performance.now()});
                onUpdate(data, history);
                // 集計直後は短く再確認する。通常は展開中だけ、本文を伴わない部屋一覧を更新。
                const check = Math.min(60, ...data.bosses.filter(b=>!b.until && b.next).map(b=>Math.max(5, b.next! - data.now + 1)));
                if (open) timer = window.setTimeout(()=>{ if (!document.hidden) void load(false); }, check*1000);
            } catch {
                if (controller.signal.aborted) return;
                setFailure('交流・討伐の参加先を確認できませんでした。');
                setResult(undefined);
                if (open) timer = window.setTimeout(refresh, 30_000);
            }
        }
        void load(true);
        return ()=>{
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [activity, enabled, open, owner, village, version, onUpdate, hidden, mutedKey]);
    // 閉室は端末の時計に依存させない。再照会の途中でも、時刻が来たら本文と下書きを外す。
    useEffect(()=>{
        if (!result || result.activity !== activity) return;
        const {data, receivedAt} = result;
        const closing = Math.min(...data.bosses.map(b=>b.until ?? Infinity));
        if (!Number.isFinite(closing)) return;
        const deadline = window.setTimeout(()=>{
            const current = {...data, now:closing, receivedAt:Date.now(), bosses:data.bosses.filter(b=>!b.until || b.until > closing), boss_messages:[]};
            setResult({activity, data:current, receivedAt:performance.now()});
            onUpdate(current, false);
            refresh();
        }, Math.max(0, (closing-data.now)*1000 - (performance.now()-receivedAt)));
        return ()=>window.clearTimeout(deadline);
    }, [activity, result, onUpdate]);
    // 移動直前の応答で一瞬でも前の広場を出さない。
    const directory = result?.activity === activity ? result.data : undefined;
    return {directory, refresh, failure, changed, waiting:enabled && !directory && !failure};
}
