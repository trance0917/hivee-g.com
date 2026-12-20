import { create } from 'zustand';

/** マップのデータと、表示するウィンドウの状態を分離。 */
type WorldWindow = 'hexInfo';
export type FairyPanel = { kind: 'bag' | 'actions'; fairyId: number } | null;

type WorldUIState = {
    windows: Record<WorldWindow, boolean>;
    // 村と妖精の操作対象は同時に一つ。チャットの開閉からは独立させる。
    fairyPanel: FairyPanel;
    setFairyPanel: (panel: FairyPanel) => void;
    villageSettingsHex: string | null;
    setVillageSettingsHex: (hex: string | null) => void;
    // 地図の選択が変わっても、確認中の奉納先は開いたときの村に固定する。
    treeHex: string | null;
    setTreeHex: (hex: string | null) => void;
    villageNameNotice: {owner: number; message: string} | null;
    setVillageNameNotice: (notice: WorldUIState['villageNameNotice']) => void;
    openWindow: (name: WorldWindow) => void;
    closeWindow: (name: WorldWindow) => void;
};

export const useWorldUIStore = create<WorldUIState>((set) => ({
    windows: { hexInfo: false },
    fairyPanel: null,
    setFairyPanel: fairyPanel => set(state => ({
        fairyPanel,
        windows: fairyPanel ? {...state.windows, hexInfo: false} : state.windows,
    })),
    villageSettingsHex: null,
    setVillageSettingsHex: villageSettingsHex => set({villageSettingsHex}),
    treeHex: null,
    setTreeHex: treeHex => set({treeHex}),
    villageNameNotice: null,
    setVillageNameNotice: villageNameNotice => set({villageNameNotice}),
    openWindow: (name) => set((state) => ({
        fairyPanel: null,
        windows: { ...state.windows, [name]: true },
    })),
    closeWindow: (name) => set((state) => ({
        windows: { ...state.windows, [name]: false },
    })),
}));
