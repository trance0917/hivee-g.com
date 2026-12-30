// 絵文字のUnicode表現は端末により異なるため、保存・集計・送信には短い共通コードを使う。
export const reactions = {
    like: ['👍', 'いいね'], thanks: ['🙏', 'ありがとう'], cheer: ['🔥', 'がんばれ'],
    laugh: ['😄', '楽しい'], wow: ['✨', 'すごい'], leaf: ['🌱', 'おつかれさま'],
} as const;
export type Reaction = keyof typeof reactions;
export type Summary = {counts:Partial<Record<Reaction, number>>; mine:Reaction | null};
export type ReactionNotice = {source:'chat'|'boss'; message_id:number};
export type Totals = Record<ReactionNotice['source'], Record<number,Summary>>;

// 画面上では討伐だけ負数。API側は発言元と正のIDを分け、同じ番号の発言が混ざらないようにする。
export function reactionTarget(id:number):ReactionNotice {
    return {source:id < 0 ? 'boss' : 'chat', message_id:Math.abs(id)};
}

export function reactionBatch(ids:number[]) {
    return {chat:ids.filter(id=>id>0), boss:ids.filter(id=>id<0).map(Math.abs)};
}

export function nextReaction(mine:Reaction|null, choice:Reaction) {
    return mine === choice ? null : choice;
}
