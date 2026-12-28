export type Recruitment = {
    recruitment_message: string | null;
    recruitment_updated_at: string | null;
};

// 方針は所属する村の詳細だけに返る。募集文と異なり、入村前の案内には含めない。
export type VillagePolicyDetails = {
    policy_message?: string | null;
    policy_updated_at?: string | null;
};

/** 村の設定と、入村・移籍前の確認画面で同じ日本時間を表示する。 */
export function RecruitmentUpdated({ at }: { at: string | null }) {
    if (!at) return null;
    return <time dateTime={at} className="text-xs text-stone-600">
        最終更新 {new Date(at).toLocaleString('ja-JP', {timeZone: 'Asia/Tokyo', dateStyle: 'short', timeStyle: 'short'})}（日本時間）
    </time>;
}

/** 募集文は任意。未設定の村も同じ手順で入村できる。 */
export default function VillageRecruitment({ village }: { village: Recruitment }) {
    if (!village.recruitment_message) return null;
    return <section className="my-2 rounded-md border border-amber-800/20 bg-amber-50/60 px-3 py-2 text-left text-sm">
        <h3 className="font-semibold text-amber-950">募集メッセージ</h3>
        <p dir="auto" className="my-1 max-h-32 overflow-y-auto whitespace-pre-wrap [overflow-wrap:anywhere]">{village.recruitment_message}</p>
        <RecruitmentUpdated at={village.recruitment_updated_at} />
    </section>;
}

/** 村長や募集文の交代後も残る村内の方針を、村の情報と設定の両方で表示する。 */
export function VillagePolicy({village}: {village: VillagePolicyDetails}) {
    if (!village.policy_message) return null;
    return <section className="my-2 rounded-md border border-emerald-900/20 bg-emerald-50/60 px-3 py-2 text-left text-sm">
        <h3 className="font-semibold text-emerald-950">村の方針 <span className="ml-1 text-xs font-normal">村民限定</span></h3>
        <p dir="auto" className="my-1 max-h-40 overflow-y-auto whitespace-pre-wrap [overflow-wrap:anywhere]">{village.policy_message}</p>
        <RecruitmentUpdated at={village.policy_updated_at ?? null} />
    </section>;
}
