/** 表示名と妖精名の入力時チェック。保存時はLaravelでも同じルールを検証する。 */
export function displayNameError(name: string): string {
    if (Array.from(name).length > 16) return '名前は16文字以内で入力してください。';
    if (/^\p{Nd}+$/u.test(name)) return '数字だけの名前は使えません。';
    if (name && !/^[\p{L}\p{Nd}]+$/u.test(name)) return '名前に記号・絵文字・空白は使用できません。';
    return '';
}
