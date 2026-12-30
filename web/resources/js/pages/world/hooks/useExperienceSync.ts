import { useEffect } from 'react';
import axios from 'axios';
import { useInitialDataStore, useUser } from '@/stores/useInitialDataStore';

/** コミット後の通知と再接続時に、所有妖精・所属村の最新値を同じ初期データAPIから取得する。 */
export function useExperienceSync() {
    const user = useUser();
    const userId = user?.id;
    const villageId = user?.village_id;
    useEffect(() => {
        if (!userId) return;
        const controller = new AbortController();
        let running = false;
        let pending = false;
        let retry: number | undefined;
        let arrivalTimer: number | undefined;

        // 移動がある間だけ、最初の到着予定に合わせて同じ初期データを読み直す。
        function scheduleArrival() {
            window.clearTimeout(arrivalTimer);
            const times = useInitialDataStore.getState().characters
                .filter(character => character.arrives_at)
                .map(character => Date.parse(character.arrives_at)).filter(Number.isFinite);
            // 妖精が未作成のユーザーも移籍先に着いたら表示を更新する。
            const journey = useInitialDataStore.getState().user?.village_journey;
            if (journey) times.push(journey.end * 1000);
            if (times.length) {
                const delay = Math.min(...times) - Date.now() + 200;
                arrivalTimer = window.setTimeout(refresh, Math.min(2147483647, Math.max(1500, delay)));
            }
        }
        const unsubscribe = useInitialDataStore.subscribe((state, previous) => {
            if (state.characters !== previous.characters) scheduleArrival();
        });
        scheduleArrival();

        async function refresh() {
            if (controller.signal.aborted || document.hidden) return;
            pending = true;
            if (running) return;
            running = true;
            try {
                // 通信中に届いた追加通知をまとめ、最後の加算も必ず取り直す。
                while (pending && !controller.signal.aborted) {
                    pending = false;
                    const before = useInitialDataStore.getState().initData;
                    const { data } = await axios.get('/api/initial-data', {
                        signal: controller.signal, loadingScope: false,
                        responseType: 'json', transitional: { silentJSONParsing: false },
                    });
                    if (controller.signal.aborted) return;
                    const store = useInitialDataStore.getState();
                    if (store.user?.id !== userId || store.user?.village_id !== villageId) return;
                    // 入村・妖精作成の応答が先に届いた場合は古いGETで上書きしない。
                    if (store.initData === before) store.setInitialData(data);
                    else pending = true;
                }
            } catch {
                if (!controller.signal.aborted) {
                    window.clearTimeout(retry);
                    retry = window.setTimeout(refresh, 10000);
                }
            } finally {
                running = false;
            }
        }

        const channels = [`progress.user.${userId}`];
        if (villageId != null) channels.push(`progress.village.${villageId}`);
        for (const channel of channels) {
            window.Echo.private(channel).listen('.experience.updated', refresh).subscribed(refresh);
        }
        document.addEventListener('visibilitychange', refresh);
        window.addEventListener('hivee:eagle-collected', refresh);
        // 奉納した本人はブロードキャストの到着前でも村の最新EXPを確認できるようにする。
        window.addEventListener('hivee:tree-offered', refresh);
        return () => {
            controller.abort();
            unsubscribe();
            window.clearTimeout(arrivalTimer);
            window.clearTimeout(retry);
            document.removeEventListener('visibilitychange', refresh);
            window.removeEventListener('hivee:eagle-collected', refresh);
            window.removeEventListener('hivee:tree-offered', refresh);
            for (const channel of channels) window.Echo.leave(channel);
        };
    }, [userId, villageId]);
}
