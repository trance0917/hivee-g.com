import {useEffect, useRef, useState} from 'react';
import axios from 'axios';
import {H3_RESOLUTION} from '../../map/config';
import {getChatCell} from './chatLocation';
import {chatError} from './chatError';

const endpoint = '/api/chat/location';
const refreshInterval = 45_000;

/** 通常を明示的に選んだ画面だけが現在地を更新する。未選択や非表示では測位しない。 */
export function useChatLocation(owner: number | undefined, enabled: boolean) {
    const [error, setError] = useState('');
    const [ready, setReady] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const refresh = useRef<() => Promise<string | undefined>>(undefined);

    useEffect(() => {
        setReady(false);
        setError('');
        if (!owner || !enabled) return;
        const headers = {'X-World-User-Id': String(owner)};
        let session: string | undefined;
        let timer: number | undefined;
        let permission: PermissionStatus | undefined;
        let disposed = false;
        const leave = (id: string) => {
            // 終了時の通信が届かない場合もサーバーで75秒後に失効する。
            void axios.delete(endpoint, {headers, data: {location_id: id}, loadingScope: false}).catch(() => {});
        };
        function stop() {
            window.clearTimeout(timer);
            if (session) leave(session);
            session = undefined;
            refresh.current = undefined;
            setReady(false);
        }
        function start() {
            if (disposed || session || document.hidden) return;
            if (!window.isSecureContext || !navigator.geolocation) {
                setError('位置情報を利用できません。HTTPSと位置情報の設定を確認してください。');
                return;
            }
            const id = crypto.randomUUID();
            session = id;
            setError('');
            let pending: Promise<string | undefined> | undefined;
            async function update() {
                window.clearTimeout(timer);
                try {
                    const cell = await getChatCell(H3_RESOLUTION);
                    if (session !== id) return;
                    await axios.put(endpoint, {location_id: id, cell}, {headers, loadingScope: false, timeout: 10_000});
                    // 送信待ちに別タブへ移った場合、遅れて完了した登録も解除する。
                    if (session !== id) { leave(id); return; }
                    setReady(true);
                    timer = window.setTimeout(() => void refresh.current?.(), refreshInterval);
                    return id;
                } catch (cause) {
                    if (session !== id) return;
                    stop();
                    setError(axios.isAxiosError(cause) ? chatError(cause)
                        : cause instanceof Error ? cause.message : '現在地を取得できませんでした。');
                }
            }
            // 定期更新と送信が重なっても測位・登録は一度で済ませる。
            refresh.current = () => pending ??= update().finally(() => { pending = undefined; });
            void refresh.current();
        }
        const visibility = () => document.hidden ? stop() : start();
        const permissionChanged = () => {
            if (permission?.state === 'granted') start();
            else {
                stop();
                setError('通常チャットには位置情報の許可が必要です。');
            }
        };
        // 許可の取り消しを通知できるブラウザは、次の定期更新を待たずに解除する。
        void navigator.permissions?.query({name: 'geolocation'}).then(status => {
            if (disposed) return;
            permission = status;
            permission.addEventListener('change', permissionChanged);
        }).catch(() => {});
        start();
        document.addEventListener('visibilitychange', visibility);
        window.addEventListener('pagehide', stop);
        window.addEventListener('pageshow', start);
        return () => {
            disposed = true;
            stop();
            document.removeEventListener('visibilitychange', visibility);
            window.removeEventListener('pagehide', stop);
            window.removeEventListener('pageshow', start);
            permission?.removeEventListener('change', permissionChanged);
        };
    }, [owner, enabled, attempt]);

    return {ready, error, retry: () => setAttempt(value => value + 1), refresh: () => refresh.current?.()};
}
