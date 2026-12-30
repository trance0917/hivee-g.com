type Portrait = { name: string; specialty: number; avatar_url?: string | null };

// 狩猟系は1、採集系は2。画像の未設定・削除時も設定画面と地図で同じ顔を使う。
function defaultPortrait(specialty: number) {
    return specialty === 2 ? '/assets/images/characters/avatar-gatherer.png' : '/assets/images/characters/avatar-hunter.png';
}

export function fairyAvatarUrl(fairy: Portrait) {
    return fairy.avatar_url || defaultPortrait(fairy.specialty);
}

export default function FairyAvatar({fairy, className = 'size-10'}: {fairy: Portrait; className?: string}) {
    // 差し替え直後に古いURLの読込が失敗しても、新しい画像は置き換えない。
    const src = fairyAvatarUrl(fairy);
    const fallback = defaultPortrait(fairy.specialty);
    return <img key={src} src={src} alt={fairy.name} draggable={false}
        className={`shrink-0 rounded-full object-cover ${className}`}
        onError={event => {
            if (event.currentTarget.getAttribute('src') !== fallback) event.currentTarget.src = fallback;
        }} />;
}
