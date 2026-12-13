import { create } from 'zustand';

/** マップのデータと、表示するウィンドウの状態を分離。 */
type WorldWindow = 'hexInfo';

type WorldUIState = {
    windows: Record<WorldWindow, boolean>;
    bottomPanelOpen: boolean;
    setBottomPanelOpen: (open: boolean) => void;
    villageSettingsHex: string | null;
    setVillageSettingsHex: (hex: string | null) => void;
    villageNameNotice: {owner: number; message: string} | null;
    setVillageNameNotice: (notice: WorldUIState['villageNameNotice']) => void;
    openWindow: (name: WorldWindow) => void;
    closeWindow: (name: WorldWindow) => void;
};

export const useWorldUIStore = create<WorldUIState>((set) => ({
    windows: { hexInfo: false },
    bottomPanelOpen: true,
    setBottomPanelOpen: bottomPanelOpen => set({bottomPanelOpen}),
    villageSettingsHex: null,
    setVillageSettingsHex: villageSettingsHex => set({villageSettingsHex}),
    villageNameNotice: null,
    setVillageNameNotice: villageNameNotice => set({villageNameNotice}),
    openWindow: (name) => set((state) => ({
        windows: { ...state.windows, [name]: true },
    })),
    closeWindow: (name) => set((state) => ({
        windows: { ...state.windows, [name]: false },
    })),
}));
