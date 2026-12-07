export function toHalfWidthId(value: string): string {
    return value.replace(/[Ａ-Ｚａ-ｚ０-９－＿]/g, character => String.fromCharCode(character.charCodeAt(0) - 0xfee0));
}
