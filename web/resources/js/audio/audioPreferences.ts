import axios from 'axios';
import { createContext, useContext } from 'react';
import { createStore, useStore } from 'zustand';

export type AudioPreferences = { bgm: boolean; effects: boolean };
export const silent: AudioPreferences = { bgm: false, effects: false };

type AudioState = {
    chosen: boolean;
    enabled: AudioPreferences;
    saving: boolean;
    error: string;
    retry: AudioPreferences | null;
    save: (next: AudioPreferences) => Promise<void>;
};

// 初回の再生判定より先に読み、OFFで再訪したときに一瞬だけ鳴るのを防ぐ。
// 端末に残っている旧設定や文字列の "true" は、本人の同意として扱わない。
function preferences(value: unknown): AudioPreferences | null {
    if (!value || typeof value !== 'object' || !('bgm' in value) || !('effects' in value)) return null;
    const { bgm, effects } = value;
    return typeof bgm === 'boolean' && typeof effects === 'boolean' ? { bgm, effects } : null;
}

// ログインごとに作成し、アカウント切替前の通信結果を新しい画面に反映させない。
export function createAudioSession(owner: number | undefined, initial: unknown) {
    const saved = owner ? preferences(initial) : null;
    return createStore<AudioState>((set, get) => ({
        chosen: saved !== null,
        enabled: saved ?? silent,
        saving: false,
        error: '',
        retry: null,
        async save(next) {
            const { chosen, enabled, saving } = get();
            if (!owner || saving) return;

            // 保存できないブラウザでも、今開いている画面ではOFFに切り替えられるようにする。
            // ONだけは本人の選択とサーバーの保存結果が一致するまで待つ。
            set({
                enabled: { bgm: enabled.bgm && next.bgm, effects: enabled.effects && next.effects },
                saving: true, error: '', retry: null,
            });
            try {
                const { data } = await axios.put('/api/world/settings/audio', {
                    expected_user_id: owner, initial: !chosen, ...next,
                }, { loadingScope: false, timeout: 15000 });
                const result = preferences(data?.audio_preferences);
                if (data?.user_id !== owner || !result || result.bgm !== next.bgm || result.effects !== next.effects) {
                    throw new Error('音の設定を確認できませんでした。');
                }
                set({ chosen: true, enabled: result });
            } catch (error) {
                const status = axios.isAxiosError(error) ? error.response?.status : undefined;
                if (status === 409) {
                    set({ error: '別の画面で音の設定が保存されました。再読み込みしてください。' });
                } else if (status === 401 || status === 403 || status === 419) {
                    set({ enabled: silent, error: 'ログイン状態が変わりました。再読み込みしてください。' });
                } else {
                    set({ error: '音の設定を保存できませんでした。もう一度お試しください。', retry: next });
                }
            } finally {
                set({ saving: false });
            }
        },
    }));
}

export const AudioSessionContext = createContext<ReturnType<typeof createAudioSession> | null>(null);

export function useAudioSettings<T>(select: (state: AudioState) => T) {
    const session = useContext(AudioSessionContext);
    if (!session) throw new Error('音の設定が初期化されていません。');
    return useStore(session, select);
}
