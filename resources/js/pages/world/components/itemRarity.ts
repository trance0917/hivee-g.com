export const rarities = {
    normal: { label: 'ノーマル', frame: 'border-stone-300 bg-stone-50' },
    rare: { label: 'レア', frame: 'border-sky-400 bg-sky-50' },
    super_rare: { label: 'スーパーレア', frame: 'border-violet-400 bg-violet-50' },
    epic: { label: 'エピック', frame: 'border-amber-500 bg-amber-50' },
};

export type ItemRarity = keyof typeof rarities;
