import { create } from 'zustand';

const storageKey = 'hivee.bgm';

function readEnabled(): boolean {
    // 初回の再生判定より先に読み、OFFで再訪したときに一瞬だけ鳴るのを防ぐ。
    try {
        return localStorage.getItem(storageKey) !== 'off';
    } catch {
        return true;
    }
}

export const useBgmPreference = create<{
    enabled: boolean;
    setEnabled: (enabled: boolean) => void;
}>((set) => ({
    enabled: readEnabled(),
    setEnabled(enabled) {
        set({ enabled });
        try {
            localStorage.setItem(storageKey, enabled ? 'on' : 'off');
        } catch {
            // 保存できないブラウザでも、今開いている画面では切り替えられるようにする。
        }
    },
}));
