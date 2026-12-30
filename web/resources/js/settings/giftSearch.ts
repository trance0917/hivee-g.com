// 表記の違いを吸収して、効果・カテゴリ・品名を組み合わせた検索にも対応する。
function normalize(value:string) {
    return value.normalize('NFKC').toLowerCase().replace(/[ァ-ヶ]/g, c=>String.fromCharCode(c.charCodeAt(0)-96));
}

export function giftSearch(query:string) {
    const words = normalize(query).split(/\s+/).filter(Boolean);
    return (parts:(string|null)[]) => {
        if (!words.length) return true;
        const text = normalize(parts.join(' '));
        return words.every(word=>text.includes(word));
    };
}
