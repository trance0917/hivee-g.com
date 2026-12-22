// 商品一覧の履歴横にも同じ販売条件を単独で表示する。
const salesDisclosure = { href: '/tokushoho', label: '特定商取引法に基づく表記' } as const;

// 商品一覧とコイン購入では、選択中のプランを保ったまま販売条件だけを開けるようにする。
export function SalesDisclosureLink() {
    return (
        <a href={salesDisclosure.href} target="_blank" rel="noopener noreferrer" className="inline-flex items-center underline underline-offset-4">
            {salesDisclosure.label}<span className="sr-only">（新しいタブで開く）</span>
        </a>
    );
}

const pages = [
    ['/terms', '利用規約'],
    ['/privacy', 'プライバシーポリシー'],
    [salesDisclosure.href, salesDisclosure.label],
] as const;

// ログインやプラン選択を維持するため、ダイアログから開く文書だけ別タブにする。
// ショップは共通リンク群を置かず、一覧とコイン購入だけ SalesDisclosureLink を使う。
export default function LegalLinks({context}: {context: 'home' | 'login'}) {
    const inDialog = context !== 'home';
    return (
        <nav aria-label="利用条件と個人情報" className="legal-links flex flex-wrap items-center justify-center gap-x-4">
            {pages.map(([url, label]) => context === 'login' && url === salesDisclosure.href ? null : (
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
