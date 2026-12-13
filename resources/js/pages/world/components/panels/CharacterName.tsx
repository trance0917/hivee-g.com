const emblems = {
    1: { key: 'hunter', label: '狩猟系' },
    2: { key: 'gatherer', label: '採集系' },
};

type Props = { name: string; specialty: keyof typeof emblems; level: number; compact?: boolean; hideLevel?: boolean };

// 紋章と村民手帳の立ち絵に共通の表示段階。能力値には影響しない。
export function fairyAppearance(specialty: Props['specialty'], level: number) {
    const grade = Math.min(5, Math.max(1, Math.ceil(level / 10)));
    return { ...emblems[specialty], grade };
}

export function SpecialtyEmblem({ specialty, level = 1, size = 'size-6' }: {
    specialty: Props['specialty']; level?: number; size?: 'size-4' | 'size-5' | 'size-6';
}) {
    const { key, label, grade } = fairyAppearance(specialty, level);
    return key && <img src={`/assets/images/characters/emblem-${key}-${grade}.png`} alt={label} title={label + '・紋章 ' + grade}
        className={`${size} shrink-0 object-contain`} />;
}

export default function CharacterName({ name, specialty, level, compact = false, hideLevel = false }: Props) {
    return (
        <strong className="inline-flex max-w-full items-center gap-1.5 align-middle">
            <SpecialtyEmblem specialty={specialty} size={compact ? 'size-4' : 'size-6'} level={level} />
            <span className="break-all">{name}</span>
            {!hideLevel && <span className="shrink-0 text-xs font-normal text-stone-600">Lv {level}</span>}
        </strong>
    );
}
