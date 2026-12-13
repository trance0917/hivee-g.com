// 各組は [このサイズになる最初のレベル, モデルの最も長い辺（地図上のm）]。
// /world と設定画面の両方で使う。各段階の中では開始レベルの低い順に並べる。
const stages: { name: string; sizes: [number, number][] }[] = [
    { name: '種', sizes: [[1, 110], [2, 160]] },
    { name: '発芽', sizes: [[3, 280], [4, 350]] },
    { name: '双葉', sizes: [[5, 350], [6, 450], [7, 550]] },
    { name: '苗', sizes: [[8, 400], [9, 550], [10, 700]] },
    { name: '幼木', sizes: [[11, 620], [14, 680]] },
    { name: '若木', sizes: [[16, 700], [21, 760]] },
    { name: '成木', sizes: [[26, 780], [34, 840]] },
    { name: '巨木', sizes: [[41, 860], [51, 920]] },
    { name: '霊木', sizes: [[61, 940], [76, 1000]] },
    { name: '大精霊樹', sizes: [[91, 1020], [96, 1200]] },
];

export function createSpiritTreeGrowth(availableStages: number[]) {
    let modelStage: number | undefined;
    return stages.flatMap(({ name, sizes }, index) => {
        const stage = index + 1;
        // 専用GLBが揃うまでは直前のモデルを使い、大きさだけは本来のレベルに合わせる。
        if (availableStages.includes(stage)) modelStage = stage;
        return sizes.map(([level, meters], column) => {
            const nextLevel = sizes[column + 1]?.[0] ?? stages[index + 1]?.sizes[0][0] ?? 101;
            const levels = nextLevel === level + 1 ? `Lv${level}` : `Lv${level}〜${nextLevel - 1}`;
            const size = column === 0 ? '小' : column === sizes.length - 1 ? '大' : '中';
            return { stage, name, size, column, level, levels, meters, modelStage,
                modelName: modelStage ? stages[modelStage - 1].name : undefined,
                url: modelStage ? `/assets/images/trees/stage-${modelStage}.glb` : undefined };
        });
    });
}

export type SpiritTreeGrowth = ReturnType<typeof createSpiritTreeGrowth>;

export function readSpiritTreeGrowth() {
    const root = document.querySelector<HTMLElement>('[data-model-stages]');
    return createSpiritTreeGrowth(JSON.parse(root?.dataset.modelStages ?? '[]'));
}

export function treeAtLevel(growth: SpiritTreeGrowth, level: number) {
    return growth.findLast(variant => level >= variant.level);
}

// 代用GLBや同じ段階内の大小に左右されず、種は0m、発芽で50m、以降は25mずつ上げる。
const VILLAGE_SPROUT_HEIGHT_METERS = 50;
const VILLAGE_HEIGHT_STEP_METERS = 25;

export function villageHeight(level: number): number {
    const stage = stages.findLastIndex(entry => level >= entry.sizes[0][0]) + 1;
    return stage < 2 ? 0 : VILLAGE_SPROUT_HEIGHT_METERS + (stage - 2) * VILLAGE_HEIGHT_STEP_METERS;
}
