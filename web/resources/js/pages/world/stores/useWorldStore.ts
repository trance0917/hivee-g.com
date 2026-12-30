import { create } from 'zustand';

type WorldState = {
    activeHex: string | null;
    setActiveHex: (hex: string | null) => void;
};

export const useWorldStore = create<WorldState>((set) => ({
    // 初回表示は未選択。地図の選択色と村情報パネルが同じセルIDを参照する。
    activeHex: null,

    setActiveHex: (activeHex) => set({ activeHex }),
}));
