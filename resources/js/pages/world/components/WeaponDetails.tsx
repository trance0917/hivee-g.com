import { SpecialtyEmblem } from './panels/CharacterName';

export type WeaponInfo = { type: string; specialty: 1 | 2; base: string[]; bonus: string[] };

export function WeaponAffinity({ weapon }: { weapon: WeaponInfo }) {
    return <span className="inline-flex items-center gap-1 text-xs text-amber-900">
        <SpecialtyEmblem specialty={weapon.specialty} size="size-4" />
        {weapon.specialty === 1 ? '狩猟系' : '採集系'}ボーナス
    </span>;
}

export function WeaponDetails({ weapon }: { weapon: WeaponInfo }) {
    return <div className="space-y-1 text-sm">
        <p>{weapon.type} · 全妖精が装備可能</p>
        <p>基本効果　{weapon.base.join('、') || 'なし'}</p>
        <p className="flex flex-wrap items-center gap-x-2"><WeaponAffinity weapon={weapon} />
            {weapon.bonus.join('、') || 'なし'}
        </p>
    </div>;
}
