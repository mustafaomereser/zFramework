<style>
    :root {
        --bg: #141312; --panel: #1b1a18; --raised: #262421; --line: #322f2b;
        --text: #ece8e3; --muted: #aaa39b; --faint: #8b847b;
        --accent: #6cc7d6; --on-accent: #10262a;
        --good: #5fd08a; --warn: #f0b64a; --bad: #ff8379;
        --boot: #338ced; --framework: #00a888; --controller: #e76624; --view: #9887ef; --query: #d28e05;
        --mono: ui-monospace, "Cascadia Code", "SF Mono", Consolas, monospace;
        color-scheme: dark;
    }
    :root[data-theme=light] {
        --bg: #f6f4f1; --panel: #fff; --raised: #f0ede8; --line: #e1dcd5;
        --text: #22201d; --muted: #5f5952; --faint: #776f67;
        --accent: #0b6f82; --on-accent: #fff;
        --good: #14783a; --warn: #8f5f00; --bad: #c0332b;
        --boot: #257de0; --framework: #00b894; --controller: #f47230; --view: #6a4ce2; --query: #b57c00;
        color-scheme: light;
    }
    * { box-sizing: border-box }
    body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.5 system-ui, "Segoe UI", sans-serif }
    a { color: var(--accent) }
    :focus-visible { outline: 2px solid var(--accent); outline-offset: 2px }
    h1, h2, p { margin: 0 }
    h2 { font-size: 15px; font-weight: 600 }
    code, .mono { font-family: var(--mono); font-size: 12.5px }

    .top { position: sticky; top: 0; z-index: 5; display: flex; align-items: center; gap: 20px; height: 48px; padding: 0 20px; background: var(--panel); border-bottom: 1px solid var(--line) }
    .brand { display: flex; align-items: center; gap: 8px; font-weight: 650 }
    .brand svg { width: 20px; fill: none; stroke: var(--accent); stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round }
    .top nav { display: flex; align-self: stretch; gap: 4px; flex: 1 }
    .top nav a { display: flex; align-items: center; padding: 0 12px; color: var(--muted); text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px }
    .top nav a:hover { color: var(--text) }
    .top nav a[aria-current] { color: var(--text); border-color: var(--accent) }
    main { max-width: 1240px; margin: 0 auto; padding: 24px 20px 64px; display: grid; gap: 20px }
    main > * { min-width: 0 }

    button { font: inherit; font-weight: 550; color: var(--text); background: var(--raised); border: 1px solid var(--line); border-radius: 7px; padding: 5px 12px; cursor: pointer }
    button:hover:not(:disabled) { border-color: var(--faint) }
    button:disabled { opacity: .5; cursor: default }
    button.main { background: var(--accent); border-color: var(--accent); color: var(--on-accent) }
    button.ghost { background: none; border-color: transparent; color: var(--muted) }
    input[type=text] { font: 13px var(--mono); color: var(--text); background: var(--bg); border: 1px solid var(--line); border-radius: 7px; padding: 7px 10px }

    .facts { display: flex; flex-wrap: wrap; gap: 8px 36px; align-items: end }
    .facts > div > span { display: block; color: var(--muted); font-size: 12.5px }
    .facts b { font-size: 24px; font-weight: 600; letter-spacing: -.02em; line-height: 1.25 }
    .facts b small { font-size: 13px; font-weight: 500; color: var(--muted); letter-spacing: 0 }
    .facts b.url { font: 500 15px/2 var(--mono) }
    .facts .end { margin-left: auto }

    .panel { background: var(--panel); border: 1px solid var(--line); border-radius: 10px }
    .panel > header { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; padding: 12px 16px; border-bottom: 1px solid var(--line) }
    .panel > header .end { margin-left: auto }
    .pad { padding: 14px 16px }
    .note { padding: 10px 14px; border-radius: 8px; background: var(--raised); color: var(--muted); border-left: 3px solid var(--warn) }
    .note b { color: var(--text) }
    .muted { color: var(--muted) } .faint { color: var(--faint) }
    .good { color: var(--good) } .warn { color: var(--warn) } .bad { color: var(--bad) }

    .start { max-width: 620px; padding: 28px }
    .start p { color: var(--muted); margin: 4px 0 16px }
    .copy { display: flex; align-items: center; gap: 8px }
    .copy code { flex: 1; min-width: 0; overflow-x: auto; white-space: pre; padding: 8px 12px; background: var(--bg); border: 1px solid var(--line); border-radius: 7px }

    .scroll { overflow-x: auto }
    table { width: 100%; border-collapse: collapse }
    th { text-align: left; font-weight: 500; font-size: 12.5px; color: var(--muted); padding: 8px 12px; white-space: nowrap }
    td { padding: 8px 12px; border-top: 1px solid var(--line); vertical-align: middle }
    th:first-child, td:first-child { padding-left: 16px }
    th:last-child, td:last-child { padding-right: 16px }
    .n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap }
    tbody tr:hover { background: color-mix(in srgb, var(--raised) 55%, transparent) }
    td.url { font: 13px var(--mono); min-width: 190px; max-width: 380px; overflow-wrap: anywhere }
    td .go { opacity: .75; white-space: nowrap; text-decoration: none } tr:hover .go, .go:focus-visible { opacity: 1 }

    /* where the time went; a 2px gap keeps neighbours apart */
    .stack { display: flex; gap: 2px; height: 10px; min-width: 120px }
    .stack i { border-radius: 2px; min-width: 2px }
    .boot { background: var(--boot) } .framework { background: var(--framework) } .controller { background: var(--controller) } .view { background: var(--view) } .query { background: var(--query) }
    .legend { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 12.5px; color: var(--muted) }
    .legend span { display: flex; align-items: center; gap: 6px }
    .legend i { width: 10px; height: 10px; border-radius: 3px }

    .tip { position: relative; display: inline-block }
    .tip summary { list-style: none; width: 18px; height: 18px; border-radius: 50%; border: 1px solid var(--line); color: var(--muted); font-size: 11px; line-height: 16px; text-align: center; cursor: pointer }
    .tip summary::-webkit-details-marker { display: none }
    .tip[open] summary, .tip summary:hover { color: var(--text); border-color: var(--faint) }
    .tip div { position: absolute; z-index: 4; top: 26px; left: -12px; width: min(380px, calc(100vw - 60px)); padding: 12px 14px; background: var(--raised); border: 1px solid var(--line); border-radius: 8px; box-shadow: 0 8px 28px #0005; font-size: 13px; font-weight: 400; color: var(--muted) }
    .tip div b { color: var(--text) }

    @media (max-width: 640px) {
        .top { gap: 8px; padding: 0 10px } .top nav a { padding: 0 8px } .top nav { gap: 0 }
        main { padding: 16px 10px 48px }
        .tip { position: static } .tip div { left: 10px; right: 10px; top: auto; width: auto }
        .panel { position: relative }
    }
</style>
