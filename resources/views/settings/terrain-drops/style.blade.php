<style>
    /* 設定トップと同じ配色で、長い一覧でも狩猟・採集・共通の境を追いやすくする。 */
    :root { --ink:#203c34; --accent:#236451; --line:#dae2d9; --muted:#586d66; }
    [hidden] { display:none !important; }
    body { background:#f8f8f4; color:var(--ink); font:14px/1.55 system-ui,Meiryo,sans-serif; font-variant-numeric:tabular-nums; }
    main { width:min(96%,1640px); margin:20px auto 32px; }
    h1,h2 { font-family:"Yu Mincho","Hiragino Mincho ProN",serif; font-weight:bold; }
    h1 { font-size:clamp(23px,3vw,30px); }
    h2 { font-size:22px; }
    nav,header,.summary,.actions,.item { display:flex; align-items:center; justify-content:space-between; gap:10px; }
    nav a { color:var(--accent); text-decoration:underline; text-underline-offset:4px; }
    header { margin:14px 0 18px; flex-wrap:wrap; }
    header p,.summary,.hint,#item-info { font-size:13px; color:var(--muted); }
    input:not([type=checkbox]),select,textarea,button:not(.slot) { min-height:40px; border-radius:7px; border:1px solid #c4d1c8; background:white; padding:7px 11px; font-size:14px; color:var(--ink); }
    :focus-visible { outline:3px solid #36846d; outline-offset:1px; }
    button:not(.slot) { font-weight:600; white-space:nowrap; }
    button.primary { color:white; border-color:var(--accent); background:var(--accent); }
    button:not(.slot):hover:enabled { filter:brightness(.94); }
    button:disabled { opacity:.62; cursor:default; }
    #count { margin-left:6px; background:#ffffff23; padding:1px 7px; border-radius:12px; }
    .filters { display:flex; gap:12px; align-items:end; flex-wrap:wrap; padding:13px 16px; border:1px solid var(--line); border-radius:10px; background:white; }
    .filters label { display:grid; gap:4px; font-weight:600; font-size:12px; color:var(--muted); }
    .filters .search { flex:1 1 240px; min-width:0; }
    .filters select { min-width:120px; }
    .filters input,.filters select { min-width:0; font-weight:normal; }
    .summary { margin:10px 2px; }
    .summary label { display:flex; align-items:center; gap:6px; cursor:pointer; }
    .summary input { accent-color:var(--accent); width:17px; height:17px; }
    .sheet,.empty { background:white; }
    .sheet { max-height:max(55dvh,calc(100dvh - 282px)); overflow:auto; border:1px solid #cedbd1; border-radius:10px; }
    table { border-spacing:0; border-collapse:separate; width:100%; table-layout:fixed; }
    /* 地形列・見出しを同時に固定し、スクロール中も何の枠か分かるようにする。 */
    thead { position:sticky; top:0; z-index:2; }
    th,td { border-right:1px solid var(--line); border-bottom:1px solid var(--line); vertical-align:middle; }
    th { background:#edf2ed; font-weight:600; padding:7px 5px; }
    th:first-child:not([data-group]) { width:108px; position:sticky; left:0; z-index:1; }
    th[scope=row] { font-size:14px; background:#f3f6f2; }
    .hex { display:inline-block; vertical-align:-2px; width:15px; height:16px; clip-path:polygon(50% 0,100% 25%,100% 75%,50% 100%,0 75%,0 25%); }
    th[scope=colgroup] { letter-spacing:.2em; }
    th[scope=colgroup][data-group="1"] { background:#f2e7dd; color:#73452c; }
    th[scope=colgroup][data-group="2"] { background:#dfefe6; color:#1e5c45; }
    th[scope=colgroup][data-group="0"] { background:#f8edcd; color:#75511e; }
    th[data-grade] { background:#f9faf9; font-size:12px; }
    [data-grade=rare] { --grade:#126187; }
    [data-grade=super_rare] { --grade:#7349a2; }
    [data-grade=epic] { --grade:#855411; background:#fffcf2; }
    th[data-grade],.mobile-label { color:var(--grade,#53615d); }
    td { padding:0; overflow-wrap:anywhere; }
    tr:hover th[scope=row],tr:hover td { background:#f1f8f4; }
    .slot { display:flex; flex-wrap:wrap; gap:5px; align-items:center; width:100%; min-height:66px; padding:7px; text-align:left; font-size:13px; }
    .slot:hover,.slot:focus-visible { background:#e6f2eb; outline:2px solid #72a38e; outline-offset:-2px; }
    .slot .name { flex:1; }
    .slot img,.placeholder { width:clamp(32px,3.1vw,46px); aspect-ratio:1; object-fit:contain; }
    .placeholder { border-radius:6px; border:1px dashed #c9c5b5; display:grid; place-content:center; color:#76674c; background:#faf8f2; font-size:10px; line-height:1.3; padding:4px; text-align:center; }
    td[data-id=""] .name { color:var(--muted); text-align:center; }
    .mobile-label,.compact .slot img,.compact .slot .placeholder { display:none; }
    .compact .slot { min-height:40px; }
    .idea { flex-basis:100%; color:#855411; font-size:12px; font-weight:bold; }
    td.marked { box-shadow:inset 3px 0 #c38b3e; background:#fff9e9; }
    td.match .name { font-weight:bold; color:#145841; background:#dcf3df; border-radius:3px; }
    td.other .slot:not(:hover,:focus-visible) { color:#71807a; }
    td.other .slot:not(:hover,:focus-visible) img { opacity:.42; }
    .empty { padding:3em 1em; text-align:center; color:var(--muted); }
    /* 重複の警告は画像なし・文字のみの表示でも残す。 */
    #storage-warning,#conflicts,#review-conflicts,.duplicate { color:#963816; margin:8px 0; }
    .duplicate { background:#ffebdd; padding:2px 5px; margin:0; font-size:12px; border-radius:4px; }
    dialog { margin:auto; width:min(94vw,480px); max-height:90dvh; overflow:auto; background:#fffef9; color:var(--ink); padding:22px; border-radius:14px; box-shadow:0 15px 60px #182f2540; overflow-wrap:anywhere; }
    dialog::backdrop { background:#142e2c73; }
    .item { justify-content:start; margin:12px 0; }
    #art { flex:none; }
    #art:empty { display:none; }
    #art img { width:78px; height:78px; object-fit:contain; }
    #slot-label { color:var(--accent); font-weight:bold; }
    #description { padding-bottom:15px; border-bottom:1px solid var(--line); margin-bottom:14px; }
    dialog label { font-weight:bold; }
    dialog #replacement,dialog textarea { width:100%; margin:7px 0; font-size:16px; }
    .actions { flex-wrap:wrap; justify-content:end; margin-top:18px; gap:6px; }
    button#remove { margin-right:auto; color:#97411f; }
    /* スマートフォンでは1地形を狩猟3枠・採集3枠・共通1枠のまとまりで表示する。 */
    @media (max-width:950px) {
        .filters { display:grid; gap:8px; padding:10px; grid-template-columns:repeat(3,minmax(0,1fr)); }
        .filters .search { grid-column:1/3; }
        .filters #reset { grid-area:1/3; padding-inline:2px; font-size:12px; }
        .filters input,.filters select { font-size:16px; width:100%; padding-inline:4px; }
        .summary { flex-wrap:wrap; }
        .sheet { max-height:none; overflow:visible; background:transparent; border:0; }
        table,tbody { display:block; }
        thead { display:none; }
        tbody tr { display:grid; grid-template-columns:repeat(var(--columns,3),minmax(0,1fr)); margin-bottom:16px; border:1px solid var(--line); border-radius:10px; overflow:hidden; background:white; }
        th[scope=row]:first-child { grid-column:1/-1; width:auto; text-align:left; padding-left:10px; }
        td[data-group="0"] { grid-column:1/-1; }
        td .slot { flex-direction:column; height:100%; text-align:center; padding:8px 4px; }
        .slot .idea { flex-basis:auto; }
        .mobile-label { display:block; font-size:11px; }
        .slot img,.placeholder { width:42px; }
        .actions button { min-height:44px; }
    }
</style>
