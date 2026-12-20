<style>
    /* 各設定画面と共通のアイボリーに、選択中の収穫方法と設定済みの村を緑で示す。 */
    :root {
        --paper: #fffdf8; --line: #e5d8c2; --ink: #493929; --accent: #346452; --tint: #edf5eb;
        font-family: system-ui, Meiryo, sans-serif;
    }
    [hidden] { display: none !important; }
    body { background: #f8f4ea; color: var(--ink); font: 14px/1.6 system-ui, Meiryo, sans-serif; font-variant-numeric: tabular-nums; }
    main { width: min(950px, 94%); margin: 24px auto 60px; }
    h1, h2 { font-family: 'Yu Mincho', 'Hiragino Mincho ProN', serif; font-weight: bold; }
    h1 { margin: 12px 0 4px; font-size: clamp(23px, 4vw, 30px); }
    h2 { font-size: 21px; }
    a { color: #835523; text-decoration: underline; text-underline-offset: 4px; }
    button, .links a, .methods a {
        display: inline-flex; align-items: center; justify-content: center; gap: 4px;
        min-height: 39px; padding: 7px 13px; border-radius: 8px; background: var(--paper);
        color: var(--ink); border: 1px solid #d6c6ac; text-decoration: none; white-space: nowrap;
    }
    button:hover:enabled, .links a:hover, .methods a:hover { border-color: var(--accent); filter: brightness(.97); }
    button:disabled { opacity: .5; cursor: default; }
    input { background: white; border: 1px solid #cdbea6; border-radius: 6px; min-width: 0; min-height: 38px; padding: 6px 8px; }
    input[type=number] { text-align: right; }
    :focus-visible { outline: 3px solid #568271; outline-offset: 1px; }
    .note, .placement small { color: #71614e; font-size: 13px; }
    .sheet, .notice { margin-top: 20px; border-radius: 14px; border: 1px solid var(--line); padding: clamp(14px, 3vw, 24px); background: var(--paper); }
    .notice { background: var(--tint); color: var(--accent); padding: 12px 16px; }
    .error { color: #983826; background: #ffefea; }
    .heading, .search, .summary, footer, .village, .links, .pages, .methods, .identity, #categories, .picker-actions {
        display: flex; align-items: center; gap: 10px;
    }
    .heading, footer, .village { justify-content: space-between; flex-wrap: wrap; }
    .heading > div, .village > div, .identity > div { min-width: 0; overflow-wrap: anywhere; }
    .methods { margin: 16px 0; }
    .methods a { flex: 1; font-weight: 600; }
    .methods [aria-current], .add, #categories [aria-pressed=true] { color: white; background: var(--accent); border-color: var(--accent); }
    .summary { background: var(--tint); padding: 12px; justify-content: space-around; text-align: center; color: #335745; border-radius: 10px; margin-bottom: 9px; }
    .summary strong { font-size: 18px; margin-left: 8px; }
    .pool, footer { margin-top: 18px; border-top: 1px solid var(--line); padding-top: 16px; }
    .rate { font-size: 15px; font-weight: bold; }
    .rate input { width: 100px; margin-left: 6px; }
    .vacant { margin-top: 12px; background: #f8f4ea; padding: 12px; text-align: center; border-radius: 8px; }
    .placement {
        display: grid; grid-template-columns: minmax(150px, 1fr) repeat(2, minmax(90px, .52fr)) minmax(104px, .5fr) minmax(90px, .45fr) auto;
        gap: 12px; align-items: center; padding: 12px 0 2px;
    }
    .placement + .placement { border-top: 1px dashed var(--line); margin-top: 10px; }
    .placement.removed > :not(.remove) { opacity: .55; text-decoration: line-through; }
    .placement .remove { font-size: 13px; color: #914729; }
    .placement.removed .remove { color: var(--accent); }
    .placement img, #choices img { width: 46px; aspect-ratio: 1; flex: none; border-radius: 8px; border: 1px solid var(--line); background: #fffaf0; object-fit: contain; }
    .identity small { display: block; font-size: 11px; }
    .placement label, .placement > span { font-size: 12px; color: #75644e; }
    .placement > span { text-align: right; }
    .placement input, .placement > span strong { width: 100%; font-size: 14px; color: var(--ink); }
    .placement > span strong { display: block; line-height: 38px; }
    .placement > span .chance { color: var(--accent); }
    footer > div { max-width: 610px; flex: 1 1 340px; }
    .save { color: white; background: linear-gradient(#936334, #71461d); border-color: #875426; padding: 9px 16px; font-weight: bold; }
    .search { margin: 12px 0; }
    .search input { flex: 1; }
    .village { margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--line); }
    .links span { color: var(--accent); font-size: 11px; }
    .pages { justify-content: center; margin-top: 18px; gap: 16px; }

    /* 地図を広く取り、マスを選んでも両方の収穫方法を画面内に残す。 */
    #village-map-picker { margin: auto; padding: 0; width: min(980px, 96vw); height: min(780px, 94dvh);
        border: 1px solid var(--line); border-radius: 14px; background: var(--paper); color: var(--ink); }
    #village-map-picker[open] { display: grid; grid-template-rows: auto minmax(150px, 1fr) auto; grid-template-columns: minmax(0, 1fr); }
    #village-map-picker::backdrop { background: #241a13a8; }
    #village-map-picker header, .map-selection { padding: 10px 16px; }
    [data-close-map] { border: 0; font-size: 24px; line-height: 1; }
    #village-map { background: #f7f1e6; }
    #village-map button { padding: 0; min-height: 0; border: 0; }
    #village-map .maplibregl-ctrl-attrib { font: 11px/16px sans-serif; }
    .map-selection { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; overflow-wrap: anywhere; }
    #map-village { font-size: 16px; }

    /* 品目が多くてもモーダルの検索と確定操作は固定しておく。 */
    body:has(dialog[open]) { overflow: hidden; }
    #item-picker { margin: auto; padding: 0; background: var(--paper); color: var(--ink); width: min(780px, 96vw); max-width: none;
        height: min(710px, 94dvh); max-height: none; border-radius: 14px; border: 1px solid var(--line); }
    #item-picker::backdrop { background: #241a13a8; }
    .picker-shell { height: 100%; padding: 15px; display: grid; grid-template-columns: minmax(0, 1fr); grid-template-rows: auto auto auto minmax(128px, 1fr) auto auto; }
    #close-picker { border: 0; font-size: 24px; line-height: 1; }
    #categories { overflow-x: auto; gap: 6px; padding: 3px 2px; }
    #categories button { border-radius: 25px; min-height: 32px; font-size: 13px; }
    /* 一覧内だけをスクロールし、品目が多くてもサムネイルと複数行の名前を行内に収める。 */
    #choices { overflow-y: auto; overscroll-behavior: contain; padding: 12px; background: #f7f1e6; margin: 8px 0;
        display: grid; grid-template-columns: repeat(auto-fill, minmax(104px, 1fr)); grid-auto-rows: max-content; gap: 8px; align-content: start; }
    #choices button { position: relative; min-width: 0; min-height: max-content; flex-direction: column; justify-content: flex-start;
        white-space: normal; padding: 8px 4px; font-size: 13px; line-height: 1.4; overflow-wrap: anywhere; }
    #choices img { width: 56px; height: 56px; }
    #choices [aria-pressed=true] { border-color: var(--accent); background: var(--tint); box-shadow: inset 0 0 0 1px var(--accent); }
    #choices [aria-pressed=true]::after, #choices button:disabled::after {
        content: '✓'; position: absolute; top: 4px; right: 4px; border-radius: 16px; padding: 1px 6px; color: white; background: var(--accent);
    }
    #choices button:disabled::after { content: '配置済'; font-size: 11px; background: #5f5240; }
    #no-items { grid-column: 1 / -1; text-align: center; padding: 18px 0; }
    #preview { min-height: 3.2em; max-height: 12dvh; overflow: auto; font-size: 13px; overflow-wrap: anywhere; }
    .picker-actions { justify-content: flex-end; margin-top: 8px; }

    @media (max-width: 760px) {
        .placement { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; }
        .placement .identity { grid-column: 1 / 4; }
        .placement .remove { grid-row: 1; grid-column: 4; justify-self: end; }
        .summary strong { display: block; margin: 0; }
        .summary { padding: 9px 4px; font-size: 12px; }
        .summary strong { font-size: 16px; }
        .save { width: 100%; }
        .links { width: 100%; }
        .links a, .map-selection button { flex: 1; }
        .village .links { gap: 5px; flex-wrap: wrap; }
        .village .links > * { padding-inline: 7px; }
        #village-map-picker { width: 100vw; height: 100dvh; max-width: none; max-height: none; border-radius: 0; }
    }
    @media (max-width: 520px) {
        input, .placement input { font-size: 16px; }
        .heading { gap: 6px; }
        .rate input { width: 82px; padding-inline: 4px; margin-left: 0; }
        .placement { grid-template-columns: repeat(2, minmax(0, 1fr)) auto; }
        .placement .identity { grid-column: 1 / 3; }
        .placement .remove { grid-column: 3; }
        .placement > span { text-align: left; grid-row: 3; }
        .placement > span strong { display: inline; margin-left: 6px; line-height: 1.5; }
        #item-picker { height: 100dvh; width: 100vw; border: 0; border-radius: 0; }
        .picker-shell { padding: 10px; }
        #choices { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; padding: 7px; }
        #categories button { padding-inline: 8px; }
        .picker-actions button { flex: 1; }
    }
</style>
