import {useEffect, useRef} from 'react';
import DismissibleDialog from './DismissibleDialog';
import { useLoginModalStore } from "@/stores/useLoginModalStore";

export default function LoginModal() {
    const isOpen = useLoginModalStore((state) => state.isOpen);
    const closeLoginModal = useLoginModalStore((state) => state.closeLoginModal);
    const dialog = useRef<HTMLDialogElement>(null);
    useEffect(() => {
        const node = dialog.current;
        if (!isOpen || !node) return;
        node.showModal();
        return () => node.close();
    }, [isOpen]);

    if (!isOpen) return null;

    return (
        <DismissibleDialog ref={dialog} aria-label="ログイン" className="login-dialog"
            onCancel={event => {event.preventDefault();closeLoginModal();}}>
            <div
                className="login-frame relative flex w-full flex-col rounded-[28px] border-2 border-[#e3d1ac] bg-gradient-to-b from-[rgba(253,247,245,0.85)] to-[rgba(244,236,208,0.75)] p-[25px] pt-[50px] pb-[35px] shadow-[0_20px_50px_rgba(15,23,20,0.35),inset_0_0_0_1px_rgba(255,255,255,0.7)] backdrop-blur-[12px]
                     before:pointer-events-none before:absolute before:inset-[4px] before:rounded-[22px] before:border before:border-[rgba(194,159,102,0.3)] before:content-['']
                "
            >

                <img className="absolute top-[-46px] w-[220px] left-1/2 -translate-x-1/2 pointer-events-none" src="/assets/images/decoration-a-top.png?" alt=""/>
                <img className="absolute bottom-[-26px] w-[160px] left-1/2 -translate-x-1/2 pointer-events-none" src="/assets/images/decoration-a-bottom.png" alt=""/>
                <img className="absolute top-[-30px] left-[-20px] w-[70px] pointer-events-none" src="/assets/images/decoration-a-corner-br.png" alt=""/>
                <img className="absolute right-[-20px] bottom-[-30px] w-[70px] pointer-events-none" src="/assets/images/decoration-a-corner-tl.png" alt=""/>

                {/* 閉じるボタン */}
                <button
                    type="button"
                    onClick={closeLoginModal}
                    className="absolute right-[20px] top-[20px] flex size-6 items-center justify-center text-xl text-[#8e7a63] transition hover:scale-110 hover:text-[#524434]"
                    aria-label="閉じる"
                >
                    ✕
                </button>

                {/* モーダルヘッダー */}
                <div className="login-heading mb-[40px] shrink-0">
                    <h2 className="flex justify-center">
                        <img className="h-auto w-[380px] max-w-full"
                             src="/assets/images/login-title.png"
                             alt="ログイン"
                        />
                    </h2>
                    <div
                        className="mt-[12px] flex items-center justify-center gap-[6px] text-[12px] tracking-[0.08em] text-[#8e7960]">
                        <span><img className="w-[60px] -scale-x-100" src="/assets/images/needle-1.png" alt=""/></span>
                        <span>ログインして、精霊樹の成長をはじめよう</span>
                        <span><img className="w-[60px]" src="/assets/images/needle-1.png" alt=""/></span>
                    </div>
                </div>

                <div className="min-h-0 overflow-y-auto overscroll-contain">
                <div className="buttons flex flex-col items-center gap-[12px] text-[14px]">
                    <a href="login/google" className="buttonFrame color-google">
                        <img className="decoration left" src="/assets/images/decoration-side-2.png" alt=""/>
                        Googleでログイン
                        <img className="decoration right" src="/assets/images/decoration-side-2.png" alt=""/>
                    </a>
                    <a href="login/twitter" className="buttonFrame color-x">
                        <img className="decoration left" src="/assets/images/decoration-side-2.png" alt=""/>
                        Xでログイン
                        <img className="decoration right" src="/assets/images/decoration-side-2.png" alt=""/>
                    </a>
                    <a href="login/line" type="button" className="buttonFrame color-line">
                        <img className="decoration left" src="/assets/images/decoration-side-2.png" alt=""/>
                        LINEでログイン
                        <img className="decoration right" src="/assets/images/decoration-side-2.png" alt=""/>
                    </a>
                </div>

                {/* フッター規約案内 */}
                <div className="mt-[35px] border-t border-[rgba(196,173,135,0.35)] pt-[20px] text-center">
                    <p className="text-[11px] leading-[1.6] text-[#867563]">
                        ログインすることで
                        <a href="#" className="underline hover:text-[#4d3d2e] mx-0.5">利用規約</a>・
                        <a href="#"
                           className="underline hover:text-[#4d3d2e] mx-0.5">プライバシーポリシー</a>
                        に同意したものとみなされます。
                    </p>
                </div>
                </div>
            </div>
        </DismissibleDialog>
    );
}
