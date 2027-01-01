@extends('Profiling.views.main')
@section('body')
<?php if ($locked) : ?>
    <div class="panel start">
        <h2>Replay needs debug</h2>
        <p style="margin:0">It runs a page of the application and shows the queries it makes, and it has no login.</p>
    </div>
<?php else : ?>
    <form id="ask" class="panel pad ask">
        <label for="url">Run a page again: what it answers, and where its time goes</label>
        <div>
            <span class="mono faint">GET</span>
            <input type="text" id="url" value="<?= e($url) ?>" spellcheck="false" autocomplete="off" list="known">
            <datalist id="known"><?php foreach ($medians as $known => $ms) : ?><option value="<?= e($known) ?>"><?= $ms ?> ms</option><?php endforeach ?></datalist>
            <select id="times" aria-label="How many times"><option value="1" selected>once</option><option value="5">5 times</option><option value="20">20 times</option></select>
            <button type="submit" class="main">Run</button>
        </div>
        <p class="muted" id="said">It runs as you, signed in as you are. Only GET, so nothing is submitted twice.</p>
    </form>

    <div id="result" hidden>
        <section class="panel">
            <header>
                <h2 class="mono" id="title"></h2>
                <span id="status"></span>
                <div class="end runs" id="runs"></div>
            </header>
            <div class="pad sum">
                <div><b id="total"></b><span class="muted" id="verdict"></span></div>
                <div class="stack" id="bar"></div>
            </div>
            <div class="scroll"><table id="account">
                <thead><tr><th>Who took it</th><th class="n">Time</th><th class="n">Share</th><th class="n" id="against">Last run</th><th>Most of it</th></tr></thead>
                <tbody></tbody>
            </table></div>
            <footer class="pad muted" id="facts"></footer>
        </section>

        <section class="panel">
            <header class="tabs" role="tablist">
                <button type="button" role="tab" data-tab="steps" aria-selected="true">Steps</button>
                <button type="button" role="tab" data-tab="queries" aria-selected="false">Database <span id="count"></span></button>
                <button type="button" role="tab" data-tab="answer" aria-selected="false">Answer</button>
            </header>

            <div data-panel="steps">
                <div class="player">
                    <button type="button" id="play">Watch it</button>
                    <input type="range" id="seek" min="0" max="1000" value="1000" aria-label="Where in the request">
                    <output id="clock" class="mono"></output>
                </div>
                <div class="rows" id="rows"></div>
            </div>
            <div data-panel="queries" hidden></div>
            <div data-panel="answer" hidden></div>
        </section>
    </div>

    <style>
        .ask { display: grid; gap: 8px } .ask label { font-weight: 600 }
        .ask > div { display: flex; flex-wrap: wrap; align-items: center; gap: 8px } .ask input { flex: 1; min-width: 180px }
        select { font: inherit; color: var(--text); background: var(--raised); border: 1px solid var(--line); border-radius: 7px; padding: 5px 8px; height: 33px }
        #result { display: grid; gap: 20px } #result[hidden], #result [hidden] { display: none } #result > * { min-width: 0 }
        #title { overflow-wrap: anywhere }
        .runs { display: flex; flex-wrap: wrap; gap: 4px } .runs button { font: 12px var(--mono); padding: 2px 8px } .runs button[aria-pressed=true] { border-color: var(--accent); color: var(--accent) }

        .sum { display: grid; gap: 10px } .sum > div:first-child { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 14px }
        #total { font-size: 28px; font-weight: 600; letter-spacing: -.02em; line-height: 1.1; font-variant-numeric: tabular-nums }
        .sum .stack { height: 14px }
        .other { background: var(--faint) } .unmeasured { background: repeating-linear-gradient(135deg, var(--faint) 0 2px, transparent 2px 5px) }
        #account td:first-child { white-space: nowrap } #account td:first-child i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 9px }
        #account td { padding-block: 6px } #account td:last-child { min-width: 220px; overflow-wrap: anywhere }
        #facts { border-top: 1px solid var(--line); display: flex; flex-wrap: wrap; gap: 4px 20px; font-size: 13px } #facts b { color: var(--text); font-weight: 550 }

        .tabs { padding: 0 8px !important; gap: 0 !important } .tabs button { background: none; border: 0; border-bottom: 2px solid transparent; border-radius: 0; padding: 11px 10px; margin-bottom: -1px; color: var(--muted) } .tabs button[aria-selected=true] { color: var(--text); border-color: var(--accent) } .tabs span { color: var(--faint) }
        .player { display: flex; align-items: center; gap: 12px; padding: 12px 16px } .player input { flex: 1; min-width: 60px; accent-color: var(--accent) } #play { min-width: 88px } #clock { min-width: 84px; text-align: right; font-size: 13px }

        .rows { border-top: 1px solid var(--line); padding: 6px 0 }
        .row { display: grid; grid-template-columns: minmax(150px, 38%) 1fr 84px; gap: 14px; align-items: center; width: 100%; padding: 4px 16px; font-size: 13px; font-weight: 400; text-align: left; background: none; border: 0; border-radius: 0 } .row:hover { background: var(--raised) }
        .row > span:first-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap } .row em { font: 12px var(--mono); color: var(--muted) } .row small { font-size: 12px; color: var(--faint) }
        .row .line { position: relative; height: 12px; border-radius: 3px; background: color-mix(in srgb, var(--raised) 60%, transparent) } .row .line i { position: absolute; top: 0; bottom: 0; border-radius: 2px; min-width: 3px; transform-origin: left }
        .more { margin: 2px 16px 8px; padding: 10px 14px; background: var(--bg); border: 1px solid var(--line); border-radius: 8px; font-size: 13px } .more dl { display: grid; grid-template-columns: max-content 1fr; gap: 3px 16px; margin: 0 } .more dt { color: var(--muted) } .more dd { margin: 0; overflow-wrap: anywhere }
        pre { margin: 0; font: 12.5px/1.5 var(--mono); white-space: pre-wrap; overflow-wrap: anywhere } .more pre { margin-bottom: 8px }
        #result td pre { min-width: 260px }
        .empty { padding: 20px 16px; color: var(--muted) }
        .views { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 12px 16px } .views button[aria-pressed=true] { border-color: var(--accent); color: var(--accent) }
        iframe { display: block; width: 100%; height: 520px; border: 0; border-top: 1px solid var(--line); background: #fff } .source { max-height: 520px; overflow: auto; padding: 14px 16px; border-top: 1px solid var(--line) }
        @media (max-width: 640px) { .row { grid-template-columns: 1fr 72px; gap: 2px 8px; padding: 6px 12px } .row .line { grid-column: 1 / -1; grid-row: 2; height: 8px } .more { margin-inline: 10px } }
    </style>
<?php endif ?>
@endsection

@section('script')
<?php if (!$locked) : ?>
<script>
(() => {
    const $ = id => document.getElementById(id);
    const esc = text => String(text).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const medians = <?= json_encode((object) $medians, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
    const recorded = <?= json_encode($record, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    const groups = <?= json_encode(\modules\Profiling\Recorder::GROUPS) ?>;
    const result = <?= json_encode(route('profiling.replay.result', ['id' => '__id__']), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
    const ms = n => n < 10 ? n.toFixed(2) : n.toFixed(1);
    const many = (n, one, more) => `${n} ${n === 1 ? one : more}`;

    const NAMES = {
        boot: 'Starting up', middleware: 'Middlewares', framework: 'Framework', controller: 'Controller', database: 'Database', view: 'Templates', session: 'Session',
        cache: 'Cache', http: 'Calls to other servers', mail: 'Mail', analyzer: 'Query analyzer', deferred: 'Deferred work', unmeasured: 'Not measured',
    };
    const COLORS = { boot: 'boot', framework: 'framework', controller: 'controller', view: 'view', database: 'query', unmeasured: 'unmeasured' };
    const color = group => COLORS[group] || 'other';
    const STEPS = {
        boot: ['Boot'], middleware: ['Middleware'], route: ['Route'], controller: ['Controller'], view: ['Template'], partial: ['Template inside'], compile: ['Template compiled'],
        connect: ['Database connected'], schema: ['Table columns read'], query: ['Query'], session: ['Session'], cache: ['Cache'], http: ['Request sent'], mail: ['Mail'],
        analyzer: ['Query explained'], deferred: ['Deferred'], finish: ['Answer finished'],
    };

    let record = null, steps = [], at = 1, playing = false, last = 0, bars = [], runs = [];

    /* ── who took it ── */

    const own = s => s[3], tell = s => s[5] || (STEPS[s[0]] || [s[0]])[0];
    const queriesOf = r => r.steps.filter(s => s[0] === 'query');

    function most(group, r) {
        const mine = r.steps.filter(s => (groups[s[0]] || 'controller') === group).sort((a, b) => own(b) - own(a));
        if (group === 'unmeasured') return 'Between the steps below.';
        if (group === 'controller') return `<code>${esc(r.handler || 'the route')}</code> itself, without what it asked for`;
        if (group === 'database') {
            const queries = queriesOf(r), sum = stage => r.steps.filter(s => s[0] === stage).reduce((t, s) => t + own(s), 0);
            const same = repeated(r);
            return [sum('connect') && `connecting ${ms(sum('connect'))} ms`, queries.length && `${many(queries.length, 'query', 'queries')} ${ms(sum('query'))} ms`, sum('schema') && `columns ${ms(sum('schema'))} ms`].filter(Boolean).join(' · ') + (same ? ` · <span class="warn">one of them ran ${same} times</span>` : '');
        }
        if (group === 'deferred') return `<code>${esc(tell(mine[0]))}</code> after the answer; only <code>php -S</code> makes the visitor wait for it`;
        return mine.length ? `<code>${esc(tell(mine[0]))}</code> ${mine[0][0] === 'compile' ? 'compiled, ' : ''}${mine.length > 1 ? ms(own(mine[0])) + ' ms' : ''}` : '';
    }
    function repeated(r) {
        const times = {};
        queriesOf(r).forEach(s => times[s[5]] = (times[s[5]] || 0) + 1);
        const top = Math.max(0, ...Object.values(times));
        return top > 1 ? top : 0;
    }
    function change(now, before) {
        const by = now - before;
        return Math.abs(by) < .05 ? '<span class="faint">same</span>' : `<span class="${by > 0 ? 'warn' : 'good'}">${by > 0 ? '+' : '−'}${ms(Math.abs(by))}</span>`;
    }

    function account(r, before) {
        const parts = Object.entries(r.parts).filter(([group, time]) => time >= .005 || before?.parts[group] >= .005).sort((a, b) => (a[0] === 'unmeasured') - (b[0] === 'unmeasured') || b[1] - a[1]);
        $('bar').innerHTML = parts.filter(p => p[1] > 0).map(([group, time]) => `<i class="${color(group)}" style="flex:${time}" title="${NAMES[group]} ${ms(time)} ms"></i>`).join('');
        $('against').hidden = !before;
        $('account').tBodies[0].innerHTML = parts.map(([group, time]) => `<tr><td><i class="${color(group)}"></i>${NAMES[group]}</td><td class="n"><b>${ms(time)}</b> ms</td><td class="n muted">${(time / r.total_ms * 100).toFixed(0)}%</td>${before ? `<td class="n">${change(time, before.parts[group] || 0)}</td>` : ''}<td class="muted">${most(group, r)}</td></tr>`).join('');
    }

    /* ── steps ── */

    const since = s => ms(s[1]) + ' ms', back = s => ms(s[1] + s[2]) + ' ms';
    function rowsSaid(s) {
        if (s[6]?.error) return '<span class="bad">failed</span>';
        const n = s[6]?.rows;
        return n == null || n < 0 ? '' : many(n, 'row', 'rows') + (/^\s*(select|show|with)\b/i.test(s[5]) ? '' : ' changed');
    }
    function side(s) {
        if (s[0] === 'query') return rowsSaid(s);
        if (s[0] === 'cache') return s[6]?.hit ? 'from the cache' : 'made now';
        if (s[0] === 'http') return s[6]?.error ? '<span class="bad">no answer</span>' : 'status ' + esc(s[6]?.status);
        return '';
    }
    function details(s) {
        const facts = [['Began at', since(s)], [s[0] === 'query' ? 'Came back at' : 'Ended at', back(s)], ['Took', ms(s[2]) + ' ms' + (s[2] - s[3] > .005 ? `, ${ms(s[3])} ms without the steps inside` : '')]];
        if (s[0] === 'query') facts.push(['Answered with', rowsSaid(s) || 'the driver does not say'], ['Asked from', `<code>${esc(s[6]?.from || 'the framework')}</code>`], ['Connection', esc(s[6]?.db || '')]);
        if (s[6]?.error) facts.push(['Error', `<span class="bad">${esc(s[6].error)}</span>`]);
        return `<div class="more">${s[0] === 'query' ? `<pre>${esc(s[5])}</pre>` : ''}<dl>${facts.map(f => `<dt>${f[0]}</dt><dd>${f[1]}</dd>`).join('')}</dl></div>`;
    }
    function row(s, i, extra = '') {
        const total = record.total_ms, said = side(s), kind = (STEPS[s[0]] || [s[0]])[0];
        return `<button type="button" class="row" data-i="${i}" aria-expanded="false" ${extra}><span style="padding-left:${s[4] * 14}px" title="${esc(tell(s))}">${esc(kind)}${s[5] ? ` <em>${esc(s[5])}</em>` : s[0] === 'controller' && record.handler ? ` <em>${esc(record.handler)}</em>` : ''}${said ? ` <small>${said}</small>` : ''}</span><span class="line"><i class="${color(groups[s[0]])}" style="left:${Math.min(99.5, s[1] / total * 100).toFixed(2)}%;width:${(s[2] / total * 100).toFixed(2)}%"></i></span><span class="n muted">${ms(s[2])} ms</span></button>`;
    }

    function layout(r) {
        /* boot is twenty small steps: one row, opened when somebody wants to know */
        const boot = r.steps.filter(s => s[0] === 'boot' || s[0] === 'middleware' && s[1] < (r.boot_ms || 0));
        const end = Math.max(...boot.map(s => s[1] + s[2]));
        const whole = ['boot', 0, end, end, 0, null, {}];
        steps = boot.length > 1 ? [whole, ...boot, ...r.steps.filter(s => !boot.includes(s))] : r.steps;
        $('rows').innerHTML = steps.map((s, i) => s === whole
            ? `<button type="button" class="row" id="fold" aria-expanded="false"><span>▸ Starting up <small>${boot.length} steps</small></span><span class="line"><i class="boot" style="left:0;width:${(end / r.total_ms * 100).toFixed(2)}%"></i></span><span class="n muted">${ms(end)} ms</span></button>`
            : row(boot.length > 1 && boot.includes(s) ? [s[0], s[1], s[2], s[3], s[4] + 1, s[5], s[6]] : s, i, boot.length > 1 && boot.includes(s) ? 'data-boot hidden' : '')).join('');
        bars = [...$('rows').querySelectorAll('.line i')].map((bar, i) => [bar, steps[i][1], steps[i][2]]);

        if ($('fold')) $('fold').onclick = () => {
            const open = $('fold').getAttribute('aria-expanded') !== 'true';
            $('fold').setAttribute('aria-expanded', open);
            $('fold').firstElementChild.firstChild.data = `${open ? '▾' : '▸'} Starting up `;
            $('rows').querySelectorAll('[data-boot]').forEach(el => {
                el.hidden = !open;
                if (!open && el.nextElementSibling?.matches('.more')) el.nextElementSibling.remove();
                if (!open) el.setAttribute('aria-expanded', false);
            });
        };
        $('rows').querySelectorAll('[data-i]').forEach(el => el.onclick = () => {
            const open = el.getAttribute('aria-expanded') !== 'true';
            el.setAttribute('aria-expanded', open);
            open ? el.insertAdjacentHTML('afterend', details(steps[el.dataset.i])) : el.nextElementSibling.remove();
        });
    }

    /* ── slow motion ── */

    function draw() {
        const now = at * record.total_ms;
        $('clock').textContent = ms(now) + ' ms';
        $('seek').value = at * 1000;
        bars.forEach(([bar, start, length]) => bar.style.transform = `scaleX(${length ? Math.min(1, Math.max(0, (now - start) / length)) : +(now >= start)})`);
    }
    function pause() { playing = false; $('play').textContent = 'Watch it'; }
    function tick(time) {
        if (!playing) return;
        at = Math.min(1, at + (time - last) / 7000);
        last = time;
        draw();
        at < 1 ? requestAnimationFrame(tick) : pause();
    }
    $('play').onclick = () => {
        if (playing) return pause();
        if (at >= 1) at = 0;
        playing = true;
        last = performance.now();
        $('play').textContent = 'Pause';
        requestAnimationFrame(tick);
    };
    $('seek').oninput = () => { pause(); at = $('seek').value / 1000; draw(); };

    /* ── database ── */

    function database(r) {
        const list = queriesOf(r), times = {};
        list.forEach(s => times[s[5]] = (times[s[5]] || 0) + 1);
        $('count').textContent = list.length;
        const connect = r.steps.filter(s => s[0] === 'connect');
        document.querySelector('[data-panel=queries]').innerHTML = (connect.length ? `<p class="pad muted">${connect.map(s => `Connected to <code>${esc(s[5])}</code> in ${ms(s[2])} ms, at ${since(s)}.`).join(' ')}</p>` : '') + (list.length
            ? `<div class="scroll"><table><thead><tr><th>Query</th><th class="n">Sent at</th><th class="n">Came back</th><th class="n">Took</th><th class="n">Rows</th><th>Asked from</th></tr></thead><tbody>${list.map(s => `<tr><td><pre>${esc(s[5])}</pre>${times[s[5]] > 1 ? `<small class="warn">the same text ran ${times[s[5]]} times</small>` : ''}${s[6]?.error ? `<small class="bad">${esc(s[6].error)}</small>` : ''}</td><td class="n muted">${ms(s[1])}</td><td class="n muted">${ms(s[1] + s[2])}</td><td class="n"><b>${ms(s[2])}</b> ms</td><td class="n muted">${s[6]?.rows >= 0 && s[6]?.rows != null ? s[6].rows : '?'}</td><td class="mono muted">${esc(s[6]?.from || '')}</td></tr>`).join('')}</tbody></table></div>${list.length >= 500 ? '<p class="empty">Only the first 500 are listed. The time of the rest is counted under the controller.</p>' : ''}`
            : `<p class="empty">${r.events ? 'It asked the database nothing.' : 'Recorded without debug, so the queries are not known.'}</p>`);
    }

    /* ── answer ── */

    function answer(r) {
        const box = document.querySelector('[data-panel=answer]');
        if (r.body === undefined && !r.headers) return box.innerHTML = '<p class="empty">A recorded request keeps what it cost, not what it answered. <button type="button" id="again">Run it again</button></p>', $('again').onclick = () => $('ask').requestSubmit();
        const head = name => (r.headers || []).find(h => h.toLowerCase().startsWith(name + ':'))?.slice(name.length + 1).trim();
        const json = /json/.test(r.type || ''), page = /html/.test(r.type || ''), to = head('location');
        let text = r.body || '';
        if (json) try { text = JSON.stringify(JSON.parse(text), null, 2); } catch {}
        const long = text.length > 200000;
        box.innerHTML = `<div class="views">${text && page ? '<button type="button" data-view="page" aria-pressed="true">Page</button>' : ''}${text ? `<button type="button" data-view="source" aria-pressed="${!page}">${json ? 'JSON' : 'Source'}</button>` : ''}<button type="button" data-view="headers" aria-pressed="${!text}">Headers</button><span class="muted">${to ? `Goes on to <code>${esc(to)}</code>` : text ? `${esc(r.type || 'no type')}, ${(r.size / 1024).toFixed(1)} KB` : 'Nothing in the body.'}</span></div><div></div>`;
        const views = {
            /* without scripts, so looking at it does nothing */
            page: () => { const frame = document.createElement('iframe'); frame.setAttribute('sandbox', ''); frame.title = 'What the page answered'; frame.srcdoc = `<base href="${esc(location.origin + r.asked)}">` + r.body; return frame; },
            source: () => { const pre = document.createElement('pre'); pre.className = 'source'; pre.textContent = long ? text.slice(0, 200000) + '\n…' : text; return pre; },
            headers: () => { const pre = document.createElement('pre'); pre.className = 'source'; pre.textContent = [r.status, ...(r.headers || [])].join('\n'); return pre; },
        };
        const look = name => {
            box.querySelectorAll('[data-view]').forEach(b => b.setAttribute('aria-pressed', b.dataset.view === name));
            box.lastElementChild.replaceChildren(views[name]());
        };
        box.querySelectorAll('[data-view]').forEach(b => b.onclick = () => look(b.dataset.view));
        r.look = () => { look(text ? page ? 'page' : 'source' : 'headers'); r.look = null; };
        if (!box.hidden) r.look();
    }

    document.querySelectorAll('[data-tab]').forEach(tab => tab.onclick = () => {
        document.querySelectorAll('[data-tab]').forEach(other => other.setAttribute('aria-selected', other === tab));
        document.querySelectorAll('[data-panel]').forEach(panel => panel.hidden = panel.dataset.panel !== tab.dataset.tab);
        if (tab.dataset.tab === 'answer') record?.look?.();
    });

    /* ── all of it ── */

    function show(r, before) {
        pause();
        record = r;
        $('result').hidden = false;
        $('title').textContent = `${r.method} ${r.asked || r.url}`;
        $('status').innerHTML = `<b class="${r.status >= 500 ? 'bad' : r.status >= 400 ? 'warn' : 'good'}">${r.status}</b>`;
        $('total').textContent = ms(r.total_ms) + ' ms';
        const median = medians[r.url];
        $('verdict').innerHTML = [before && `last run ${ms(before.total_ms)} ms`, r === recorded ? `recorded ${esc(r.at)}` : median && `median of the recorded ones ${ms(median)} ms`].filter(Boolean).join(' · ');
        account(r, before);
        $('facts').innerHTML = [`Peak memory <b>${r.memory_mb} MB</b>`, `Files loaded <b>${r.files}</b>${r.boot_files ? `, ${r.boot_files} of them to start up` : ''}`, `Opcache <b>${r.opcache ? 'on' : 'off'}</b>${r.opcache ? '' : ', so every file is compiled again'}`, r.waited && `The browser waited <b>${ms(r.waited)} ms</b>`, r.analyzer && 'The query analyzer is on, its time is counted on its own', !r.events && 'Recorded without debug, so only the totals are known'].filter(Boolean).map(f => `<span>${f}</span>`).join('');
        layout(r);
        database(r);
        answer(r);
        at = 1;
        draw();
    }

    const key = url => 'zf-replay:' + url;
    const remembered = url => { try { return JSON.parse(sessionStorage.getItem(key(url))); } catch { return null; } };
    const remember = (url, r) => { try { sessionStorage.setItem(key(url), JSON.stringify({ total_ms: r.total_ms, parts: r.parts })); } catch {} };

    async function once(url) {
        const id = [...crypto.getRandomValues(new Uint8Array(8))].map(b => b.toString(16).padStart(2, '0')).join('');
        const began = performance.now();
        const answer = await fetch(url, { headers: { 'X-Profile-Run': id }, redirect: 'manual', cache: 'no-store', credentials: 'same-origin' });
        const got = { asked: url };
        if (answer.type !== 'opaqueredirect') {
            const blob = await answer.blob();
            got.type = answer.headers.get('content-type') || '';
            got.size = blob.size;
            got.body = /text|json|xml|javascript|^$/.test(got.type) ? await blob.text() : '';
        }
        got.waited = performance.now() - began;
        /* the record is written after the answer has left */
        for (let i = 0; i < 20; i++) {
            const r = await (await fetch(result.replace('__id__', id), { cache: 'no-store' })).json();
            if (!r.waiting) return Object.assign(r, got);
            await new Promise(go => setTimeout(go, 50 + i * 15));
        }
        throw new Error('The page answered, but no record of it was written. A file the web server hands out itself is never seen here, and neither is a request served by a long-running worker.');
    }

    $('ask').onsubmit = async e => {
        e.preventDefault();
        const url = $('url').value.trim(), times = +$('times').value, button = $('ask').querySelector('button');
        if (!/^\/(?![\/\\])/.test(url)) return $('said').innerHTML = '<span class="bad">A path of this application, starting with /.</span>';
        button.disabled = true;
        runs = [];
        try {
            for (let i = 1; i <= times; i++) {
                $('said').textContent = times > 1 ? `Running ${i} of ${times}…` : 'Running…';
                runs.push(await once(url));
            }
            const before = remembered(url);
            const middle = [...runs].sort((a, b) => a.total_ms - b.total_ms)[Math.floor(times / 2)];
            $('said').textContent = times > 1 ? `${times} runs, ${ms(Math.min(...runs.map(r => r.total_ms)))} to ${ms(Math.max(...runs.map(r => r.total_ms)))} ms. This is the one in the middle.` : 'Ran once. Change something and run it again to see the difference.';
            $('runs').innerHTML = times > 1 ? runs.map((r, i) => `<button type="button" aria-pressed="${r === middle}" aria-label="Run ${i + 1}">${ms(r.total_ms)}</button>`).join('') : '';
            $('runs').querySelectorAll('button').forEach((chip, i) => chip.onclick = () => {
                $('runs').querySelectorAll('button').forEach(other => other.setAttribute('aria-pressed', other === chip));
                show(runs[i], before);
            });
            show(middle, before);
            remember(url, middle);
        } catch (error) {
            $('said').innerHTML = `<span class="bad">${esc(error.message)}</span>`;
        }
        button.disabled = false;
    };

    if (recorded) show(recorded);
})();
</script>
<?php endif ?>
@endsection
