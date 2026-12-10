import { useEffect, useRef, useState, type FormEvent } from 'react';
import LogoutButton from '@/components/LogoutButton';
import axios from 'axios';
import { useInitialDataStore } from '@/stores/useInitialDataStore';
import { displayNameError } from '@/validation/displayName';
import { toHalfWidthId } from '@/validation/publicId';

const TEXT_ID_PATTERN = /^[A-Za-z0-9_-]{3,16}$/;
const TAKEN_MESSAGE = 'この公開IDはすでに使われています。';
const fieldClass = 'mt-1 w-full rounded-lg border border-amber-200 bg-white/90 px-3 py-2 text-stone-900 focus-visible:outline-2 focus-visible:outline-amber-700';
type FieldErrors = { name?: string[]; text_id?: string[] };

export default function ProfileSetup() {
    const [name, setName] = useState('');
    const [textId, setTextId] = useState('');
    const [composingId, setComposingId] = useState(false);
    const [saving, setSaving] = useState(false);
    const submitting = useRef(false);
    const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});
    const [saveError, setSaveError] = useState('');
    const [availability, setAvailability] = useState<{ id: string; available: boolean } | null>(null);
    const setInitialData = useInitialDataStore((state) => state.setInitialData);
    const trimmedName = name.trim();
    const trimmedId = textId.trim();
    const normalizedId = trimmedId.toLowerCase();
    const validTextId = !composingId && TEXT_ID_PATTERN.test(trimmedId);
    const textIdAvailable = availability?.id === normalizedId ? availability.available : undefined;
    const nameIssue = displayNameError(trimmedName) || fieldErrors.name?.[0];
    const textIdIssue = fieldErrors.text_id?.[0] || (!composingId && trimmedId && !validTextId
        ? '公開IDは半角英数字・ハイフン・アンダースコアで3〜16文字にしてください。'
        : textIdAvailable === false ? TAKEN_MESSAGE : '');
    const canSave = Boolean(trimmedName && !nameIssue && validTextId && !textIdIssue && !saving);

    useEffect(() => {
        if (!validTextId) return;
        // 入力が落ち着いてから確認し、別のIDに変えた場合は前の応答を使わない。
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const { data } = await axios.get<{ available: boolean }>('/api/profile/setup/text-id', {
                    params: { text_id: normalizedId },
                    signal: controller.signal,
                    loadingScope: false,
                });
                if (!controller.signal.aborted) setAvailability({ id: normalizedId, available: data.available });
            } catch {
                // 入力中の通信が失敗しても、保存APIで重複を検証できる。
            }
        }, 400);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [normalizedId, validTextId]);

    async function submit(event: FormEvent) {
        event.preventDefault();
        if (!canSave || submitting.current) return;
        submitting.current = true;
        setSaving(true);
        setFieldErrors({});
        setSaveError('');
        try {
            const { data } = await axios.post('/api/profile/setup', { name: trimmedName, text_id: normalizedId });
            // 初期データを差し替えると初回設定の判定が外れ、村選択へ進む。
            setInitialData(data);
        } catch (error) {
            if (axios.isAxiosError<{ errors?: FieldErrors }>(error)) {
                const status = error.response?.status;
                if (status === 422 && error.response?.data.errors) {
                    setFieldErrors(error.response.data.errors);
                    return;
                }
                if (status === 401 || status === 419) {
                    setSaveError('ログインの有効期限が切れました。再読み込みしてログインしてください。');
                    return;
                }
            }
            setSaveError('プロフィールを保存できませんでした。時間をおいて再度お試しください。');
        } finally {
            submitting.current = false;
            setSaving(false);
        }
    }

    return (
        <main className="grid min-h-dvh place-items-center bg-stone-100 px-4 py-10 text-stone-900">
            <section className="relative w-full max-w-md rounded-2xl border border-amber-200 bg-amber-50/80 p-6 shadow-sm sm:p-8">
                <img className="pointer-events-none absolute -top-4 -left-2 w-12 select-none sm:-left-3 sm:w-16"
                    src="/assets/images/decoration-a-corner-br.png" alt="" />
                <img className="pointer-events-none absolute -right-2 -bottom-4 w-12 select-none sm:-right-3 sm:w-16"
                    src="/assets/images/decoration-a-corner-tl.png" alt="" />
                <h1 className="mb-6 text-center text-2xl font-semibold">プロフィールを設定</h1>
                <form className="space-y-5" onSubmit={submit}>
                    <div>
                        <label htmlFor="profile-name" className="text-sm font-semibold">表示名</label>
                        <input id="profile-name" className={fieldClass} value={name} required disabled={saving}
                            autoComplete="nickname" aria-invalid={Boolean(nameIssue)}
                            aria-describedby="profile-name-hint profile-name-error"
                            onChange={(event) => {
                                setName(event.target.value);
                                setFieldErrors((previous) => ({ ...previous, name: undefined }));
                            }} />
                        <p id="profile-name-hint" className="mt-1 text-xs text-stone-600">ゲーム内で表示される名前です。16文字以内。</p>
                        <p id="profile-name-error" className="text-sm text-red-700" aria-live="polite">{nameIssue}</p>
                    </div>
                    <div>
                        <label htmlFor="profile-text-id" className="text-sm font-semibold">公開ID</label>
                        <input id="profile-text-id" className={fieldClass} value={textId} required disabled={saving}
                            autoComplete="off" autoCapitalize="none" spellCheck={false} aria-invalid={Boolean(textIdIssue)}
                            aria-describedby="profile-text-id-hint profile-text-id-status"
                            onCompositionStart={() => setComposingId(true)}
                            onCompositionEnd={(event) => {
                                setComposingId(false);
                                setTextId(toHalfWidthId(event.currentTarget.value));
                            }}
                            onChange={(event) => {
                                const value = event.currentTarget.value;
                                setTextId(composingId ? value : toHalfWidthId(value));
                                setFieldErrors((previous) => ({ ...previous, text_id: undefined }));
                            }} />
                        <p id="profile-text-id-hint" className="mt-1 text-xs text-stone-600">
                            DMの宛先に使います。半角英数字・-・_ で3〜16文字。英字は小文字で保存します。
                        </p>
                        <p id="profile-text-id-status" className={`text-sm ${textIdIssue ? 'text-red-700' : 'text-green-800'}`} aria-live="polite">
                            {textIdIssue || (textIdAvailable ? 'この公開IDは使えます。' : '')}
                        </p>
                    </div>
                    <p className="text-center text-xs text-stone-600">※ 名前とIDは、あとから変更できます</p>
                    {saveError && <p className="text-sm text-red-700" role="alert">{saveError}</p>}
                    <button type="submit" className="world-primary-button w-full" disabled={!canSave}>
                        {saving ? '登録中…' : '登録'}
                    </button>
                </form>
                <LogoutButton className="mt-4 block text-center text-sm text-stone-600 underline">ログアウト</LogoutButton>
                <a href="/account/withdraw" className="mt-4 block text-center text-xs underline">退会手続き</a>
            </section>
        </main>
    );
}
