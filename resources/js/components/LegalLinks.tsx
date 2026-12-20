const pages = [
    ['/terms', '利用規約'],
    ['/privacy', 'プライバシーポリシー'],
    ['/tokushoho', '特定商取引法に基づく表記'],
] as const;

// ログインやプラン選択を維持するため、ダイアログから開く文書だけ別タブにする。
export default function LegalLinks({context}: {context: 'home' | 'login' | 'shop'}) {
    const inDialog = context !== 'home';
    return (
        <nav aria-label="利用条件と個人情報" className="legal-links flex flex-wrap items-center justify-center gap-x-4">
            {pages.map(([url, label]) => context === 'login' && url === '/tokushoho' ? null : (
                <a key={url} href={url} className="inline-flex min-h-9 items-center underline underline-offset-4"
                   target={inDialog ? '_blank' : undefined} rel={inDialog ? 'noopener noreferrer' : undefined}>
                    {label}{inDialog && <span className="sr-only">（新しいタブで開く）</span>}
                </a>
            ))}
            {/* ゲームや決済の途中でも注文番号を手元に残して問い合わせられる。 */}
            {context !== 'login' && <><a href="/faq" className="py-2 underline" target={inDialog ? '_blank' : undefined} rel="noopener">よくある質問</a>
                <a href="/contact" className="py-2 underline" target={inDialog ? '_blank' : undefined} rel="noopener">お問い合わせ</a></>}
        </nav>
    );
}
