<style>
    /* 管理画面は一覧の見通しを優先し、編集時だけモーダルの本文をスクロールさせる。 */
    :root { color:#19354b; background:#f5f8fb; font:15px/1.55 "Yu Mincho","Hiragino Mincho ProN",serif; --line:#d8e2eb; --muted:#587086; --blue:#214b70 }
    * { box-sizing:border-box }
    body,h1,h2,p,fieldset,legend { margin:0 }
    body:has(dialog[open]) { overflow:hidden }
    main { max-width:1250px; margin:auto; padding:28px 24px 60px }
    a { color:#295981; text-underline-offset:3px; text-decoration:underline }
    .title-row,.filter-actions,footer,.portrait { display:flex; align-items:center; gap:12px }
    .title-row { justify-content:space-between; margin:18px 0 }
    h1,h2,legend,strong { font-weight:700 }
    h1 { font-size:clamp(20px,3vw,26px) }
    h2 { font-size:19px }
    small,.count { font-size:13px; font-weight:400; color:var(--muted); display:block }
    .count { display:inline-block; margin-left:6px; padding:1px 9px; border-radius:30px; background:#e4edf5 }
    .panel,dialog { border:1px solid var(--line); background:white; border-radius:12px; box-shadow:0 2px 5px #143a5707; overflow:hidden }
    .filters,.fields,.setup { display:grid; gap:14px; align-items:end }
    .filters { grid-template-columns:1.1fr 1fr 1.45fr 1fr 1fr auto; padding:18px; margin-bottom:26px }
    .filter-actions { white-space:nowrap; padding-bottom:1px; font-size:14px }
    label { display:grid; gap:5px; font-size:14px; min-width:0 }
    input,select,button { font:inherit; background:#fff; padding:8px 10px; border:1px solid #b4c6d6; border-radius:6px; color:inherit; min-width:0; min-height:40px }
    input,select { width:100% }
    button { white-space:nowrap; font-size:14px; cursor:pointer; color:var(--blue); padding:7px 15px; font-weight:600 }
    button:hover { background:#eef5fb; border-color:#7d9ab3 }
    button.primary { color:white; background:var(--blue); border-color:var(--blue); padding-inline:24px }
    button.primary:hover { background:#163754 }
    button:disabled { opacity:.55; cursor:wait }
    :focus-visible { outline:2px solid #357bb7; outline-offset:2px }
    .empty { padding:60px 18px; text-align:center }
    .empty p { font-size:17px; font-weight:600; margin-bottom:8px }
    table { border-collapse:collapse; width:100%; font-size:14px; font-variant-numeric:tabular-nums }
    th,td { text-align:left; padding:13px 15px; border-bottom:1px solid #e6ecf1 }
    thead th { font-size:13px; color:#45627b; background:#eef4fa; white-space:nowrap }
    .events tbody tr:last-child td { border-bottom:none }
    .events tbody tr:hover { background:#f8fbfd }
    .events td { overflow-wrap:anywhere }
    .events td:nth-child(3) { max-width:175px }
    .portrait img,.setup img { flex:none; width:64px; height:52px; border-radius:6px; object-fit:cover; object-position:85% center }
    .portrait strong { white-space:nowrap; font-size:15px }
    .badge { display:inline-block; white-space:nowrap; padding:3px 9px; border-radius:20px; font-weight:600; font-size:13px; background:#eef1f4; color:#566576 }
    .scheduled { background:#ebf1ff; color:#385c9a }
    .preview,.settling { background:#fff3da; color:#88500f }
    .active { background:#ddf7ef; color:#096951 }
    .won { background:#f1ecfb; color:#64449d }
    progress { display:block; width:100%; height:7px; margin-top:5px; accent-color:#29816d; border-radius:8px; overflow:hidden }
    progress::-webkit-progress-bar { background:#e0e9ed }
    progress::-webkit-progress-value { background:#29816d }
    main nav { margin-top:16px }
    dialog { margin:auto; padding:0; width:min(960px,96vw); max-width:96vw; max-height:94dvh; color:inherit; box-shadow:0 20px 70px #0f294a30 }
    dialog[open] { display:flex; flex-direction:column }
    dialog::backdrop { background:#142a406b }
    dialog .title-row,footer { margin:0; padding:13px 22px; flex:none; border-bottom:1px solid var(--line) }
    button.close { border:0; width:40px; font:24px/1 sans-serif; padding:0; color:var(--muted) }
    #editor-body,.name-body { padding:18px 22px; overflow:auto; overscroll-behavior:contain; min-height:0 }
    #editor-body[aria-busy=true] { opacity:.55 }
    .setup { grid-template-columns:auto 1fr 1.2fr; padding:14px; border-radius:8px; background:#eef4fa }
    .setup img { width:120px; height:68px }
    fieldset { border:1px solid var(--line); padding:12px 16px 16px; border-radius:8px; margin-top:16px; min-width:0 }
    legend { font-size:16px; padding:0 6px 0 0 }
    .fields { grid-template-columns:repeat(4,minmax(0,1fr)) }
    /* 確定したマスのIDはボタン下に添え、日時の入力欄と高さを揃える。 */
    .fields:not(.strength) { align-items:start }
    .location { display:grid; gap:5px; font-size:14px; min-width:0 }
    #pick-cell { display:flex; align-items:center; gap:7px; padding-inline:10px; text-align:left; background:#f1f7fc }
    #pick-cell svg { flex:none }
    #cell-name { text-overflow:ellipsis; white-space:nowrap; overflow:hidden }
    #cell-id { overflow-wrap:anywhere; font-size:12px }
    [hidden] { display:none !important }
    #location-picker { height:min(780px,94dvh); overflow:auto }
    #cell-search { display:flex; gap:8px; padding:10px 16px }
    #cell-results { max-height:20dvh; overflow-y:auto; flex:none; padding:0 16px 8px }
    #cell-results button { width:100%; text-align:left; white-space:normal; overflow-wrap:anywhere; border:0; border-bottom:1px solid var(--line) }
    #cell-map { flex:1; min-height:165px; background:#edf2f5 }
    #cell-map button { min-height:0; padding:0; border:0 }
    #cell-map .maplibregl-ctrl-attrib { font:11px/16px sans-serif }
    .map-info { padding:10px 16px; overflow-wrap:anywhere }
    #cell-status { font-size:13px; color:var(--muted) }
    #confirm-cell:disabled { cursor:default }
    .strength { grid-template-columns:repeat(3,minmax(0,1fr)) }
    .fields + small,.name-body small { margin-top:10px }
    /* 品目選択だけを内部スクロールにして、確率や合計の行は表ごとに揃える。 */
    .drop-picker { margin-top:10px }
    .drop-picker summary { display:inline-block; border:1px solid #b4c6d6; border-radius:6px; padding:8px 12px; font-size:14px; color:var(--blue); cursor:pointer }
    .drop-picker[open] summary,.drop-picker summary:hover { background:#eef5fb }
    .drop-picker[open] summary::after { content:"　閉じる"; color:var(--muted); font-size:12px }
    .drop-search { display:grid; grid-template-columns:1fr min(42%,170px); gap:8px; margin:10px 0 }
    .drop-options { display:grid; grid-template-columns:repeat(auto-fill,minmax(min(100%,175px),1fr)); gap:6px; max-height:min(36dvh,270px); overflow:auto; overscroll-behavior:contain; margin-bottom:6px }
    .drop-options button { padding:6px; text-align:left; white-space:normal; gap:6px; font-size:13px; overflow-wrap:anywhere }
    .drop-options button:disabled { background:#eef4fa; cursor:default }
    .drop-options .portrait img { width:34px; height:34px; object-fit:contain }
    .rates { table-layout:fixed; margin-top:10px }
    .rates th,.rates td { padding:7px; text-align:center }
    .rates th:first-child { text-align:left; overflow-wrap:anywhere }
    .rates th:not(:first-child) { width:22% }
    .rates th:last-child { width:82px }
    .rates .portrait { gap:8px; font-weight:400 }
    .rates .portrait img { width:40px; height:40px; object-fit:contain }
    .rates button { font-weight:400; padding:6px 9px }
    .rates button:hover { color:#a43128; background:#fff7f4; border-color:#d9baba }
    .rates input { text-align:right }
    .rates tfoot { font-weight:bold; color:#126451; background:#f4faf9 }
    .rates output.invalid,[role=alert],#notice.error { color:#a43128 }
    footer { border-top:1px solid var(--line); border-bottom:0; justify-content:space-between }
    #naming { width:min(400px,94vw); overflow:auto }
    #naming footer { justify-content:flex-end }
    #notice,.success,[role=alert] { padding:10px 20px; font-size:14px; overflow-wrap:anywhere }
    #notice { flex:none; max-height:18dvh; overflow:auto; white-space:pre-line }
    #notice,.success { background:#edf9f4; color:#096951 }
    .success { margin-bottom:16px }
    #notice.error,[role=alert] { background:#fff4f1 }
    @media (max-width:1100px) {
        .filters { grid-template-columns:repeat(3,minmax(0,1fr)) }
        .events th,.events td { padding:10px 7px }
        .events .portrait { gap:6px }
        .events .portrait img { width:44px; height:44px }
    }
    /* 狭い画面では開催単位でカード化。複製と状態が別の開催に見えないようにする。 */
    @media (max-width:960px) {
        .events,.events tbody { display:block }
        .events thead { display:none }
        .events tr { display:grid; grid-template-columns:1fr 1fr; padding:15px; align-items:center; gap:12px; border-bottom:1px solid var(--line) }
        .events tr:last-child { border:0 }
        .events td,.events td:nth-child(3) { padding:0; max-width:none; border:0 }
        .events td[data-label]::before { content:attr(data-label); display:block; color:var(--muted); font-size:12px }
        .events .state-cell { justify-self:end }
        .events .action-cell { grid-column:1/-1; text-align:right }
        .fields { grid-template-columns:repeat(2,minmax(0,1fr)) }
    }
    @media (max-width:650px) {
        main { padding:14px 12px 36px }
        .filters { grid-template-columns:repeat(2,minmax(0,1fr)); padding:12px; gap:10px }
        .search,.filter-actions { grid-column:1/-1 }
        .filter-actions { justify-content:flex-end }
        dialog .title-row,footer,#editor-body,.name-body { padding:10px 12px }
        dialog .title-row { padding-block:6px }
        .setup { grid-template-columns:auto 1fr; gap:8px; padding:10px }
        .setup img { width:68px; height:62px }
        .setup label:last-child { grid-column:1/-1 }
        .fields { gap:10px }
        .location,.fields:not(.strength) label:nth-child(2) { grid-column:1/-1 }
        fieldset { padding:8px; margin-top:12px }
        dialog button,dialog button.primary { padding-inline:9px; font-size:13px }
        input,select { padding:6px; font-size:16px }
        .rates th,.rates td { padding:5px 2px; font-size:12px; overflow-wrap:anywhere }
        .rates th:not(:first-child) { width:21% }
        .rates th:last-child { width:43px }
        .rates button { padding-inline:4px; font-size:12px }
        .drop-options { grid-template-columns:repeat(2,minmax(0,1fr)) }
        .drop-options .portrait img { width:26px; height:26px }
        .drop-options button,.drop-options small { font-size:11px }
        .drop-search select { font-size:13px }
        .rates input { padding:2px; font-size:14px; text-align:center; appearance:textfield }
        .rates input::-webkit-inner-spin-button { appearance:none }
        .rates .portrait { gap:3px; line-height:1.35 }
        .rates .portrait img { width:27px; height:27px }
        .rates small { font-size:11px }
        .rates .portrait > div { min-width:0 }
        .events .portrait strong { white-space:normal }
        footer { gap:4px }
    }
</style>
