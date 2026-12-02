const emblems = {
    1: { src: '/assets/images/characters/emblem-hunter.png', label: '狩猟系' },
    2: { src: '/assets/images/characters/emblem-gatherer.png', label: '採集系' },
};

type Props = { name: string; specialty: keyof typeof emblems; level?: number; compact?: boolean };

export default function CharacterName({ name, specialty, level, compact = false }: Props) {
    const emblem = emblems[specialty];
    return (
        <strong className="inline-flex max-w-full items-center gap-1.5 align-middle">
            {emblem && <img src={emblem.src} alt={emblem.label} title={emblem.label}
                className={`${compact ? 'size-4' : 'size-6'} shrink-0 object-contain`} />}
            <span className="break-all">{name}</span>
            {level !== undefined && <span className="shrink-0 text-xs font-normal text-stone-600">Lv {level}</span>}
        </strong>
    );
}
