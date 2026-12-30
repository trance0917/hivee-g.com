import { useLayoutEffect, useState, type PropsWithChildren } from 'react';
import PanelFrame from '@/pages/world/components/panels/PanelFrame';
import { AudioSessionContext, createAudioSession, silent, useAudioSettings, type AudioPreferences } from './audioPreferences';
import { installSoundEffects } from './soundEffects';

// AppのユーザーIDをキーにして、プロフィール更新や帰着時の古い応答で選択を巻き戻さない。
export function AudioSession({ owner, initial, children }: PropsWithChildren<{ owner?: number; initial: unknown }>) {
    const [session] = useState(() => createAudioSession(owner, initial));
    return (
        <AudioSessionContext.Provider value={session}>
            <AudioGate signedIn={owner != null}>{children}</AudioGate>
        </AudioSessionContext.Provider>
    );
}

function AudioGate({ signedIn, children }: PropsWithChildren<{ signedIn: boolean }>) {
    const chosen = useAudioSettings(state => state.chosen);
    const effects = useAudioSettings(state => state.enabled.effects);
    useLayoutEffect(() => {
        // クリックと地図操作の効果音は、OFF・未選択・ゲストなら音源の取得も行わない。
        if (effects) return installSoundEffects();
    }, [effects]);

    // 初回選択とプロフィール設定・ログイン報酬が重ならないよう、元のURLで待機する。
    if (!signedIn || chosen) return children;
    return (
        <main className="relative isolate grid h-dvh place-items-center overflow-y-auto bg-[#e9eddb] px-5 py-10">
            <picture className="fixed inset-0 -z-10">
                <source media="(orientation: portrait)" srcSet="/assets/images/index/valley-mobile.webp"/>
                <img src="/assets/images/index/valley.webp" alt="" className="size-full object-cover"/>
            </picture>
            <div className="w-full max-w-sm rounded-xl bg-[#fffcf1]/90">
                <PanelFrame isCenterDecoration>
                    <div className="px-4 py-6 text-center text-[#47371f] sm:px-7">
                        <img className="mx-auto mb-3 w-32" src="/assets/images/index/hivee.webp" alt="Hivee" width="1280" height="418"/>
                        <h1 className="text-xl font-bold">音を流しますか？</h1>
                        <p className="mt-2 mb-5 text-sm">ONにした音だけが、決定後に流れます。</p>
                        <AudioOptions firstTime/>
                    </div>
                </PanelFrame>
            </div>
        </main>
    );
}

const channels = { bgm: 'BGM', effects: '効果音' } as const;

export function AudioOptions({ firstTime = false }: { firstTime?: boolean }) {
    const { enabled, saving, error, retry, save } = useAudioSettings(state => state);
    // 初回は選択中の値を音源に渡さず、決定ボタンで両方をまとめて保存する。
    const [draft, setDraft] = useState<AudioPreferences>(silent);
    const values = firstTime ? draft : enabled;
    const reload = !!error && !retry;

    return <>
        <div className="space-y-2" aria-busy={saving}>
            {(Object.keys(channels) as (keyof AudioPreferences)[]).map(key => (
                <button key={key} type="button" role="switch" aria-checked={values[key]} disabled={saving || reload}
                    onClick={() => {
                        const next = { ...values, [key]: !values[key] };
                        if (firstTime) setDraft(next);
                        else void save(next);
                    }}
                    className="flex min-h-12 w-full items-center justify-between gap-3 rounded border border-amber-800/30 bg-white/60 px-4 py-3 font-semibold disabled:opacity-60">
                    {channels[key]}
                    <span aria-hidden="true" className="flex items-center gap-2 font-bold">
                        {values[key] ? 'ON' : 'OFF'}
                        <span className={`flex h-6 w-11 items-center rounded-full p-0.5 ${values[key] ? 'justify-end bg-emerald-800' : 'bg-stone-500'}`}>
                            <span className="size-5 rounded-full bg-white shadow-sm"/>
                        </span>
                    </span>
                </button>
            ))}
        </div>
        <p className="mt-3 text-sm leading-relaxed text-stone-700">
            設定はアカウントに保存されます。
            {firstTime && <><br/>あとから「設定」で変更できます。</>}
        </p>
        {error && <p role="alert" className="mt-3 text-sm text-red-800">{error}</p>}
        {reload ? (
            <button type="button" className="world-primary-button mt-4" onClick={() => window.location.reload()}>再読み込み</button>
        ) : firstTime ? (
            <button type="button" className="world-primary-button mt-5" disabled={saving} onClick={() => void save(draft)}>
                {saving ? '保存中…' : draft.bgm || draft.effects ? 'この設定で始める' : '音なしで始める'}
            </button>
        ) : retry ? (
            <button type="button" className="world-primary-button mt-3" onClick={() => void save(retry)}>もう一度保存する</button>
        ) : saving && <p role="status" className="mt-2 text-sm">保存中…</p>}
    </>;
}
