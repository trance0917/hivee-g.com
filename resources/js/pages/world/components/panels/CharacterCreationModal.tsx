import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { useInitialDataStore, usePendingCharacter } from '@/stores/useInitialDataStore';
import { displayNameError } from '@/validation/displayName';
import { firstFairyDraft, rememberFirstFairy, type FirstFairy } from './firstFairy';
import './CharacterCreationModal.css';

// idはサーバーのCharacterSpecialty（1=狩猟、2=採集）に対応する。
// 採集系の選択用立ち絵はグレード3を使う。紋章とCSSクラスは系統名で指定する。
const choices = [
    { id: 1, label: '狩猟系', art: 'hunter', portrait: 'select-hunter-3.png', benefits: ['狩猟系アイテムを多く獲得', '収穫遠征の移動速度＋5～25%'] },
    { id: 2, label: '採集系', art: 'gatherer', portrait: 'select-gatherer-3.png', benefits: ['採集系アイテムを多く獲得', 'レア以上の出現率＋5～25%'] },
];

type PreviewProps = { onChoose?: (fairy: FirstFairy) => void; draft?: FirstFairy | null };

export default function CharacterCreationModal({ onChoose, draft }: PreviewProps) {
    const user = useInitialDataStore((state) => state.user);
    const characters = useInitialDataStore((state) => state.characters);
    const pending = usePendingCharacter();
    // 初回と有料枠でフォームを共用する。再読み込み時もDBの選択待ち状態から復帰する。
    if (!user || (characters.length > 0 && !pending)) return null;
    // ユーザーや対象の枠が切り替わった場合は、前の入力内容を破棄する。
    return <CreationForm key={user.id + '-' + (pending?.id ?? 'first')} owner={user.id} characterId={pending?.id}
        draft={draft} onChoose={onChoose} />;
}

function CreationForm({ owner, characterId, onChoose, draft }: PreviewProps & { owner: number; characterId?: number }) {
    const dialog = useRef<HTMLDialogElement>(null);
    // refは即座に更新されるため、busyが画面に反映される前の連打も防げる。
    const submitting = useRef(false);
    // nullは未選択。選択したidに対応するイラストだけカラー表示する。
    // 入村後に妖精の保存だけが失敗した場合も、購入した別の枠には下書きを引き継がない。
    const [initial] = useState(() => characterId ? null : draft ?? firstFairyDraft(owner));
    const [specialty, setSpecialty] = useState<number | null>(initial?.specialty ?? null);
    const selectedChoice = choices.find((choice) => choice.id === specialty);
    const [name, setName] = useState(initial?.name ?? '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(initial && !onChoose ? '村は決まりました。妖精の登録を再開してください。' : '');
    const setInitialData = useInitialDataStore((state) => state.setInitialData);
    // Unicodeコードポイント数で数える。サーバーでも16文字上限を検証する。
    const trimmedName = name.trim();
    const length = Array.from(trimmedName).length;
    // 作成APIと同じく、全角を含む十進数字だけの名前を弾く。
    const nameError = displayNameError(trimmedName);
    const canSubmit = !busy && specialty !== null && trimmedName !== '' && !nameError;

    useEffect(() => {
        // ネイティブdialogで背景操作を抑え、キーボードのフォーカスを内側に保つ。
        dialog.current?.showModal();
        const previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        // 作成完了や/worldからの移動で消えるときに、元のスクロール状態へ戻す。
        return () => { document.body.style.overflow = previousOverflow; };
    }, []);

    async function submit(event: React.FormEvent) {
        event.preventDefault();
        if (submitting.current || !canSubmit || specialty === null) return;
        if (onChoose) {
            // 最初の妖精の駐屯地は、続く地図で所属村を確定した後にサーバーが決める。
            onChoose({ specialty, name: trimmedName });
            return;
        }
        submitting.current = true;
        setBusy(true);
        setError('');
        try {
            const { data } = await axios.post('/api/characters', { character_id: characterId, specialty, name: trimmedName });
            if (useInitialDataStore.getState().user?.id !== owner) return;
            if (!characterId) rememberFirstFairy(owner, null);
            // POST成功レスポンスは/api/initial-dataと同じ形式。
            // 全ページ共通のストアを更新すると、上の所有数判定も更新される。
            setInitialData(data);
        } catch (cause) {
            let message = '作成できませんでした。時間をおいて再度お試しください。';
            if (axios.isAxiosError(cause)) {
                const errors = cause.response?.data?.errors;
                message = errors ? String(Object.values(errors).flat()[0]) : message;
                if (cause.response?.status === 401 || cause.response?.status === 419) {
                    message = 'ログインの有効期限が切れました。ページを再読み込みしてください。';
                }
            }
            setError(message);
        } finally {
            submitting.current = false;
            setBusy(false);
        }
    }

    return (
        // 作成が完了するまでEscキーで閉じない。
        <dialog ref={dialog} className="character-dialog" aria-labelledby="character-title" onCancel={(event) => event.preventDefault()}>
            <form className="character-scene" onSubmit={submit}>
                <header className="character-heading">
                    <h2 id="character-title" tabIndex={-1} autoFocus>キャラクターを選択してください</h2>
                    <p>{characterId ? 'お迎えありがとうございます' : 'あなたとともに、この世界を歩む'}<br />妖精を選び、名前をつけましょう。</p>
                </header>
                <div className="character-scroll-body">
                {/* 操作は中央の紋章に集約し、同じ選択状態を左右の立ち絵にも反映する。 */}
                <div className="character-portraits" aria-hidden="true">
                    {choices.map((choice) => (
                        <img key={choice.id} alt="" width={440} height={760}
                            className={`character-portrait ${choice.art}`} data-selected={specialty === choice.id}
                            src={`/assets/images/characters/${choice.portrait}`} />
                    ))}
                </div>
                <fieldset disabled={busy} className="character-choices">
                    <legend className="sr-only">職種の種類</legend>
                    {choices.map((choice) => (
                        <label key={choice.id} className="character-choice">
                            <input className="sr-only" type="radio" name="specialty" value={choice.id} aria-label={choice.label}
                                checked={specialty === choice.id} onChange={() => setSpecialty(choice.id)} required />
                            <img alt="" width={448} height={526} src={`/assets/images/characters/select-emblem-${choice.art}.png`} />
                        </label>
                    ))}
                </fieldset>
                <div className="character-details">
                    {/* 説明2行分を確保し、系統の選択で名前欄が動かないようにする。 */}
                    <div className="character-benefits" aria-live="polite">
                        {selectedChoice ? (
                            <ul>
                                {selectedChoice.benefits.map((benefit) => <li key={benefit}>{benefit}</li>)}
                            </ul>
                        ) : (
                            <p>職種を選ぶと、<br />その妖精の得意分野が表示されます。</p>
                        )}
                    </div>
                    <label className="character-name" htmlFor="character-name">キャラクター名</label>
                    <div className="character-input">
                        <input id="character-name" value={name} onChange={(event) => setName(event.target.value)} required disabled={busy} autoComplete="off" placeholder="名前を入力"
                            aria-invalid={Boolean(nameError)} aria-describedby={nameError ? 'character-name-limit character-name-error' : 'character-name-limit'} />
                        <span id="character-name-limit">{length} / 16</span>
                    </div>
                    {nameError && <p id="character-name-error" role="alert">{nameError}</p>}
                    {error && <p role="alert">{error}</p>}
                    <button className="world-primary-button mt-[25px]" disabled={!canSubmit}>
                        {busy ? '作成しています…' : onChoose ? 'この妖精と村を探す' : 'このキャラクターで始める'}
                    </button>
                </div>
                </div>
            </form>
        </dialog>
    );
}
