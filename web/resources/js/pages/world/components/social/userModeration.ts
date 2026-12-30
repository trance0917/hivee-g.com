import {useEffect} from 'react';
import axios from 'axios';
import {create} from 'zustand';

export type MutedUser = {id:number; name:string; text_id:string|null; avatar_url:string|null};
// 通報時に発言者と閲覧権限を照合するためのIDだけを渡し、本文は手帳へ引き継がない。
export type ReportTarget = {source:'chat'|'boss'; message_id:number};
type State = {
    ownerId:number|null;
    users:MutedUser[];
    muted:ReadonlySet<number>;
    busy:ReadonlySet<number>;
    ready:boolean;
    loading:boolean;
    error:string|null;
    refresh:()=>Promise<void>;
    setMuted:(id:number, enabled:boolean)=>Promise<void>;
};

const empty = () => ({
    ownerId:null, users:[], muted:new Set<number>(), busy:new Set<number>(),
    ready:false, loading:false, error:null,
});
const updated = (users:MutedUser[]) => ({
    users, muted:new Set(users.map(user=>user.id)), ready:true, loading:false, error:null,
});
const syncKey = (owner:number) => 'hivee:mutes:'+owner;
let session = 0;
let revision = 0;

export const useUserModeration = create<State>((set,get)=>({
    ...empty(),
    async refresh() {
        if (!get().ownerId) return;
        const request = ++revision;
        set({loading:true, error:null});
        try {
            const {data} = await axios.get<{users:MutedUser[]}>('/api/world/mutes', {loadingScope:false});
            // 登録・解除前やログアウト前に発行した取得結果で巻き戻さない。
            if (revision === request) set(updated(data.users));
        } catch {
            if (revision === request) set({loading:false, error:'ミュート一覧を取得できませんでした。'});
        }
    },
    async setMuted(id, enabled) {
        const {ownerId,ready,busy} = get();
        if (!ownerId || !ready || busy.has(id) || ownerId === id) throw new Error('操作できません。');
        const current = session;
        set({busy:new Set(busy).add(id)});
        try {
            const {data} = await axios.request<{user:MutedUser}>({
                method:enabled ? 'put' : 'delete', url:'/api/world/users/'+id+'/mute', loadingScope:false,
            });
            if (session !== current) return;
            ++revision;
            const users = get().users.filter(user=>user.id !== id);
            if (enabled) users.unshift(data.user);
            set(updated(users));
            // 別タブには変更の合図のみ送り、相手や発言の情報を端末に保存しない。
            try { localStorage.setItem(syncKey(ownerId), String(Date.now())); } catch { /* フォーカス時にも同期する。 */ }
        } finally {
            if (session === current) {
                const next = new Set(get().busy);
                next.delete(id);
                set({busy:next});
            }
        }
    },
}));

/** 下書きと同様に、ユーザー切替をまたいでミュート情報を持ち越さない。 */
export function useModerationSession(ownerId?:number) {
    useEffect(()=>{
        if (!ownerId) return;
        useUserModeration.setState({...empty(), ownerId});
        const refresh = () => void useUserModeration.getState().refresh();
        const onStorage = (event:StorageEvent) => { if (event.key === syncKey(ownerId)) refresh(); };
        refresh();
        window.addEventListener('focus', refresh);
        window.addEventListener('storage', onStorage);
        return ()=>{
            ++session;
            ++revision;
            window.removeEventListener('focus', refresh);
            window.removeEventListener('storage', onStorage);
            useUserModeration.setState(empty());
        };
    }, [ownerId]);
}
