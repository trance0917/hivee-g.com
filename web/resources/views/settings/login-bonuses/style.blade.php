<style>
    /* 管理画面内でのみ使う配色。アイテムの枠はレア度、選択状態は深緑とチェックで示す。 */
    :root {
        --ink: #493929; --muted: #786856; --line: #e8dcc7;
        --paper: #fffdf8; --green: #346452; --pale: #edf5eb; --brown: #825225;
    }
    [hidden] { display: none !important; }
    body {
        min-height: 100vh;
        margin: 0;
        background: radial-gradient(ellipse at 8% 0, #f0f3e5, transparent 42rem), #f8f4ea;
        color: var(--ink);
        font: 14px/1.6 system-ui, 'Hiragino Kaku Gothic ProN', Meiryo, sans-serif;
        font-variant-numeric: tabular-nums;
    }
    main { width: min(920px, 94%); margin: auto; padding: 28px 0 56px; }
    h1, h2 { font-family: 'Yu Mincho', 'Hiragino Mincho ProN', serif; font-weight: bold; }
    h1 { font-size: clamp(23px, 4vw, 30px); margin-top: 12px; letter-spacing: .04em; }
    h2 { font-size: 21px; }
    .back, .text-link { color: var(--brown); text-decoration: underline; text-underline-offset: 4px; }
    .back { text-decoration: none; }
    .sub, .caption { font-size: 13px; color: var(--muted); }
    .notice { margin-bottom: 14px; padding: 12px 16px; border-radius: 8px; background: #ffffffb3; color: var(--green); }
    .warning { color: #a53323; }
    button, input { font: inherit; }
    button:not(:disabled), label { cursor: pointer; }
    button:disabled { opacity: .5; cursor: default; }
    :focus-visible, #select-count input:focus-visible + span { outline: 3px solid #417259; outline-offset: 2px; }
    input:not([type=radio]) { border: 1px solid #d5c6b2; border-radius: 7px; background: white; padding: 7px 10px; }
    input::placeholder { color: #8b8175; }
    .primary, .secondary, .choose {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        min-height: 41px; padding: 8px 17px; border-radius: 8px; border: 1px solid #cfbea4;
        background: var(--paper); font-weight: 600; white-space: nowrap;
    }
    .primary {
        background: linear-gradient(#946634, #75471f); color: #fff9e9;
        border-color: #926332; box-shadow: inset 0 0 0 1px #ffe5ad45;
    }
    .choose { color: white; background: var(--green); border-color: #2d5848; }
    .primary:hover:enabled, .choose:hover { filter: brightness(1.1); }
    .secondary:hover, .remove-item:hover, #close-picker:hover { background: #f3e9d8; }
    .day-nav, .editor-heading, .editor-footer, .reward-line, .reward-info, .quantity, #select-count, .listing,
    .listing button, .picker-heading, .search-row, .chips, .selection, #picked, .picker-actions, .detail-heading {
        display: flex; align-items: center; gap: 10px;
    }
    .day-nav { margin: 22px 0 16px; flex-wrap: wrap; }
    .day-nav input { width: 106px; margin: 0 3px; }
    .day-nav .text-link { margin-left: auto; }
    .panel { border: 1px solid #dfcfb4; background: var(--paper); box-shadow: 0 4px 16px #5c411009; border-radius: 14px; }
    .editor { padding: clamp(14px, 3vw, 26px); }
    .editor-heading, .editor-footer, .picker-heading { justify-content: space-between; flex-wrap: wrap; }
    .caption { border-bottom: 1px solid var(--line); padding: 18px 0 6px; }
    #candidate-count { color: var(--green); font-weight: bold; margin-left: 6px; }
    .reward-line { padding: 10px 0; border-bottom: 1px solid var(--line); }
    .reward-info { min-width: 0; text-align: left; overflow-wrap: anywhere; }
    .reward-info:hover strong, .listing button:hover { color: var(--green); text-decoration: underline; }
    .reward-info strong { font-size: 16px; }
    .quantity { margin-left: auto; gap: 6px; }
    .quantity input { width: 95px; text-align: right; }
    .remove-item, #close-picker { flex: none; border-radius: 50%; width: 38px; height: 38px; font-size: 24px; line-height: 1; color: var(--muted); }
    #empty-rewards, #too-many { padding: 18px 0 0; }
    .editor-footer { margin-top: 20px; }
    #select-count { gap: 6px; }
    #select-count > span { margin-right: 6px; }
    #select-count input { position: absolute; width: 1px; height: 1px; opacity: 0; }
    #select-count label span, .chip { display: block; border-radius: 7px; padding: 7px 12px; border: 1px solid var(--line); }
    #select-count input:disabled + span { opacity: .38; cursor: default; }
    #select-count input:checked:enabled + span, .chip[aria-pressed=true] { background: var(--green); color: white; border-color: var(--green); }
    .reset-day { font-size: 13px; margin-top: 20px; color: var(--muted); }
    .list-heading { margin: 30px 0 10px; }
    .schedule { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; text-align: left; }
    th, td { padding: 12px 15px; white-space: nowrap; }
    th { font-weight: 600; }
    thead { color: var(--muted); font-size: 13px; background: #f6f0e3; }
    tbody tr { border-top: 1px solid var(--line); }
    tr[aria-current] { background: #f1f6eb; box-shadow: inset 3px 0 var(--green); }
    .listing { flex-wrap: wrap; gap: 6px 14px; }
    .listing button { font-size: 13px; gap: 5px; white-space: normal; text-align: left; }
    .listing .picture { width: 36px; }

    [data-grade] { --rim: #d8c29f; --tint: #f9f0df; --tone: #786044; }
    [data-grade=rare] { --rim: #90b7cc; --tint: #e3f2f9; --tone: #336184; }
    [data-grade=super_rare] { --rim: #bd9ada; --tint: #f1eafa; --tone: #764697; }
    [data-grade=epic] { --rim: #d79b34; --tint: #ffe9a5; --tone: #895112; }
    .picture {
        display: grid; place-items: center; flex: none; width: 52px; aspect-ratio: 1;
        background: radial-gradient(ellipse at 48% 30%, white 20%, var(--tint) 95%);
        border: 1px solid var(--rim); border-radius: 9px; box-shadow: inset 0 0 0 2px #ffffff80;
    }
    .picture img { width: 100%; height: 100%; object-fit: contain; border-radius: inherit; }
    .meta { display: block; font-size: 12px; color: var(--tone); }

    /* 一覧と詳細は独立してスクロールし、検索欄と選択した品は常に表示する。 */
    body:has(#item-picker[open]) { overflow: hidden; }
    #item-picker {
        position: fixed; inset: 0; margin: auto; padding: 0;
        width: min(990px, 96vw); height: min(750px, 94dvh); max-width: none; max-height: none;
        border: 1px solid #c8ab7e; border-radius: 16px; color: var(--ink); background: var(--paper);
        box-shadow: 0 20px 80px #30241440; overflow: hidden;
    }
    #item-picker::backdrop { background: #211f1abc; }
    .picker-shell { display: grid; height: 100%; grid-template-columns: minmax(0, 1fr); grid-template-rows: auto auto minmax(0, 1fr) auto; }
    .picker-heading { padding: 13px 18px 8px 22px; }
    .picker-hint { margin-right: auto; }
    .touch-hint { display: none; }
    @media (hover: none), (max-width: 740px) {
        .picker-hint { display: none; }
        .touch-hint { display: block; margin-right: auto; }
    }
    .filters { display: grid; gap: 9px; min-width: 0; padding: 0 22px 14px; }
    #item-search { width: 100%; min-width: 0; }
    #match-count { min-width: 48px; text-align: right; color: var(--muted); }
    .chips { gap: 6px; overflow-x: auto; scrollbar-width: thin; }
    .chip { white-space: nowrap; border-radius: 20px; font-size: 13px; padding: 4px 13px; }
    .chip:hover { border-color: var(--green); }
    .chips .chip:focus-visible { outline-offset: -3px; }
    .catalog {
        display: grid; grid-template-columns: minmax(0, 1fr) 28%; min-height: 0;
        border-block: 1px solid var(--line); background: #f6f1e6;
    }
    #item-grid {
        overflow-y: auto; overscroll-behavior: contain; display: grid; align-content: start;
        grid-template-columns: repeat(auto-fill, minmax(102px, 1fr)); gap: 9px; padding: 16px;
    }
    #no-items { grid-column: 1 / -1; text-align: center; margin: 2rem auto; }
    .item-card {
        position: relative; display: flex; flex-direction: column; align-items: center; gap: 6px;
        min-width: 0; padding: 10px 4px 8px; border-radius: 10px; color: var(--ink);
        background: var(--paper); border: 1px solid #e1d4bd; font-size: 13px; line-height: 1.4; overflow-wrap: anywhere;
    }
    .item-card .picture { width: 65px; }
    .item-card:hover, .item-card:focus-visible { border-color: var(--green); box-shadow: 0 2px 8px #355e4020; }
    .item-card[aria-pressed=true] { background: var(--pale); border-color: var(--green); box-shadow: inset 0 0 0 1px var(--green); }
    .item-card[aria-disabled=true] { cursor: help; color: var(--muted); }
    .item-card[aria-pressed=true]::after, .picked-item::after {
        content: '✓'; position: absolute; right: 4px; top: 4px; width: 21px; height: 21px; line-height: 21px;
        border-radius: 50%; background: var(--green); color: white; font-size: 14px; font-weight: bold;
    }
    #item-detail, #item-tip {
        padding: 18px; background: var(--paper); overflow-wrap: anywhere; line-height: 1.7;
    }
    #item-detail { overflow-y: auto; overscroll-behavior: contain; border-left: 1px solid var(--line); }
    #item-detail:focus-visible { outline-offset: -3px; }
    #item-tip {
        position: fixed; z-index: 3; width: min(330px, 92vw); max-height: 88dvh; overflow: hidden; pointer-events: none;
        border-radius: 12px; border: 1px solid #cfb78e; box-shadow: 0 6px 22px #38260524;
    }
    .detail-heading { margin-bottom: 12px; font-size: 17px; line-height: 1.5; }
    .detail-heading .picture { width: 64px; }
    .effects { color: #29513f; padding: 10px 12px; border-radius: 8px; background: var(--pale); font-size: 13px; }
    .effects li + li { margin-top: 6px; padding-top: 6px; border-top: 1px solid #d4e4d5; }
    .description { margin-top: 10px; white-space: pre-line; font-size: 13px; }
    .item-code { color: var(--muted); margin-top: 12px; font-size: 12px; }
    .picker-footer { padding: 14px 22px; display: flex; align-items: center; justify-content: space-between; gap: 10px; }
    .selection { color: var(--green); min-width: 0; }
    #pick-counter { flex: none; font-size: 13px; }
    #picked { padding: 5px; overflow-x: auto; gap: 7px; }
    .picked-item { position: relative; flex: none; }
    .picked-item .picture { width: 40px; }
    .picked-item::after { content: '×'; background: #715b44; top: -4px; right: -4px; font-size: 13px; width: 16px; height: 16px; line-height: 14px; }

    /* 縦長端末では候補の下に詳細を置く。タップ後も閉じずに内容を読んで選び直せる。 */
    @media (max-width: 740px) {
        .list-name { display: none; }
        th, td { padding: 9px 7px; font-size: 13px; white-space: normal; }
        th, td:last-child { white-space: nowrap; }
        td:nth-child(2) { min-width: 74px; }
        td:nth-child(2) b { display: block; }
        .listing { gap: 5px 10px; }
        .picker-footer { padding: 7px 12px 12px; flex-wrap: wrap; gap: 5px; }
        .selection { min-height: 44px; }
        .picker-actions { margin-left: auto; }
        #picked .picture { width: 34px; }
    }
    @media (max-width: 740px) and (orientation: portrait) {
        .catalog { grid-template-columns: minmax(0, 1fr); grid-template-rows: minmax(0, 1fr) min(18dvh, 154px); }
        #item-detail { border: none; border-top: 1px solid var(--line); padding: 9px 14px; }
        #item-detail .detail-heading { font-size: 15px; margin-bottom: 5px; }
        #item-detail .picture { width: 36px; }
        #item-detail .meta { display: inline; margin-left: 8px; }
        .effects { padding: 6px 9px; }
    }
    @media (max-width: 560px) {
        main { padding-top: 14px; }
        h2 { font-size: 18px; }
        input:not([type=radio]) { font-size: 16px; }
        .day-nav { gap: 8px; }
        .day-nav input { width: 75px; }
        .day-nav .text-link { font-size: 12px; }
        .choose, #save-reward, .selection, .picker-actions { width: 100%; }
        .reward-info, .reward-line, .quantity { gap: 5px; }
        .reward-info strong { font-size: 14px; }
        .reward-info .picture { width: 42px; }
        .quantity input { width: 72px; padding-inline: 4px; }
        .remove-item { width: 32px; }
        #select-count { gap: 4px; }
        #select-count label span { padding: 8px; }
        #item-picker { width: 100%; height: 100dvh; border: none; border-radius: 0; }
        .picker-heading { padding: 7px 10px 3px 14px; }
        .touch-hint { flex: 1; max-width: 14em; font-size: 11px; line-height: 1.35; }
        .filters { gap: 7px; padding: 0 12px 10px; }
        .chip { font-size: 12px; padding: 6px 9px; }
        #item-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); padding: 9px; gap: 6px; }
        .item-card { font-size: 12px; padding: 7px 2px; }
        .item-card .picture { width: 52px; }
        .picker-footer { padding-bottom: max(10px, env(safe-area-inset-bottom)); }
        .picker-actions button { flex: 1; }
    }
    @media (max-height: 560px) {
        #item-picker { height: 100dvh; }
        .picker-heading { padding: 2px 10px; }
        .picker-heading h2 { font-size: 17px; }
        .filters { padding: 0 10px 6px; gap: 4px; }
        .chip { padding-block: 3px; }
        .picker-footer { padding-block: 4px; }
        .picker-shell { overflow-y: auto; grid-template-rows: auto auto minmax(165px, 1fr) auto; }
    }
</style>
