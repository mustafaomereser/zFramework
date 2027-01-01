@extends('Profiling.views.main')
@section('body')
<?php if ($locked) : ?>
    <div class="panel start">
        <h2>Replay needs debug</h2>
        <p style="margin:0">It runs a page of the application and shows the queries it makes, and it has no login.</p>
    </div>
<?php else : ?>
    <form id="ask" class="panel pad ask">
        <label for="url">Run a page again and watch it in slow motion</label>
        <div>
            <span class="mono faint">GET</span>
            <input type="text" id="url" value="<?= e($url) ?>" spellcheck="false" autocomplete="off" list="known">
            <datalist id="known"><?php foreach ($medians as $known => $ms) : ?><option value="<?= e($known) ?>"><?= $ms ?> ms</option><?php endforeach ?></datalist>
            <select id="times" aria-label="How many times"><option value="1" selected>once</option><option value="5">5 times</option><option value="20">20 times</option></select>
            <button type="submit" class="main">Run</button>
        </div>
        <p class="muted" id="said">It runs as you, signed in as you are. Only GET, so nothing is submitted twice.</p>
    </form>

    <section class="panel stage" id="stage" hidden>
        <header>
            <h2 class="mono" id="title"></h2>
            <span class="muted" id="verdict"></span>
            <div class="end runs" id="runs"></div>
        </header>

        <div class="map" id="map" aria-hidden="true">
            <div data-at="out"><i></i>Browser</div>
            <div data-at="boot"><i></i>Boot</div>
            <div data-at="framework"><i></i>Route</div>
            <div data-at="controller"><i></i>Controller<div data-at="query"><i></i>Database</div></div>
            <div data-at="view"><i></i>View</div>
            <div data-at="answer"><i></i>Answer</div>
            <b id="ball"></b>
        </div>

        <div class="now">
            <output id="clock">0.00 ms</output>
            <p id="says"></p>
        </div>

        <div class="player">
            <button type="button" id="play" class="main">Pause</button>
            <input type="range" id="seek" min="0" max="1000" value="0" aria-label="Where in the request">
            <select id="speed" aria-label="Speed"><option value="14">half speed</option><option value="7" selected>normal</option><option value="3">fast</option></select>
            <span class="faint mono" id="slowed"></span>
        </div>

        <div class="rows" id="rows"></div>
        <footer class="pad muted" id="facts"></footer>
    </section>
    <style>
        .ask { display: grid; gap: 8px } .ask label { font-weight: 600 }
        .ask > div { display: flex; flex-wrap: wrap; align-items: center; gap: 8px } .ask input { flex: 1; min-width: 180px }
        select { font: inherit; color: var(--text); background: var(--raised); border: 1px solid var(--line); border-radius: 7px; padding: 5px 8px; height: 33px }
        .runs { display: flex; flex-wrap: wrap; gap: 4px } .runs button { font: 12px var(--mono); padding: 2px 8px } .runs button[aria-pressed=true] { border-color: var(--accent); color: var(--accent) }

        .map { position: relative; display: grid; grid-template-columns: repeat(6, 1fr); padding: 26px 8px 8px; text-align: center; font-size: 13px; color: var(--muted) }
        .map > div { position: relative } .map div.on { color: var(--text) }
        .map i { display: block; position: relative; z-index: 1; width: 14px; height: 14px; margin: 0 auto 8px; border-radius: 50%; background: var(--panel); border: 2px solid var(--faint) }
        .map > div:not(:first-child)::before { content: ""; position: absolute; top: 6px; right: 50%; width: 100%; height: 2px; background: var(--line) }
        .map div.done > i, .map div.on > i { border-color: var(--c); background: var(--c) }
        .map div div { position: relative; margin-top: 30px } .map div div::before { content: ""; position: absolute; left: calc(50% - 1px); top: -28px; height: 28px; width: 2px; background: var(--line) }
        .map.dry div div { visibility: hidden }
        [data-at=out], [data-at=answer] { --c: var(--accent) } [data-at=boot] { --c: var(--boot) } [data-at=framework] { --c: var(--framework) } [data-at=controller] { --c: var(--controller) } [data-at=query] { --c: var(--query) } [data-at=view] { --c: var(--view) }
        #ball { position: absolute; z-index: 2; left: 0; top: 0; width: 26px; height: 26px; margin: -13px 0 0 -13px; border-radius: 50%; border: 2px solid var(--text); transition: transform .22s cubic-bezier(.3, .8, .4, 1) }

        .now { display: flex; align-items: baseline; gap: 20px; padding: 14px 16px 6px; min-height: 72px }
        #clock { font: 600 28px/1 var(--mono); font-variant-numeric: tabular-nums; min-width: 170px; letter-spacing: -.03em } #says { color: var(--muted); overflow-wrap: anywhere; min-width: 0; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden } #says b { color: var(--text) }
        .player { display: flex; align-items: center; gap: 12px; padding: 8px 16px 14px } .player input { flex: 1; min-width: 60px; accent-color: var(--accent) } #play { min-width: 76px }

        .rows { border-top: 1px solid var(--line); padding: 8px 0 }
        .rows > div { display: grid; grid-template-columns: minmax(120px, 30%) 1fr 84px; gap: 14px; align-items: center; padding: 3px 16px; font-size: 13px; cursor: pointer } .rows > div:hover { background: var(--raised) }
        .rows span:first-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap } .rows .in span:first-child { padding-left: 16px; font: 12px var(--mono); color: var(--muted) }
        .rows .line { position: relative; height: 12px; border-radius: 3px; background: color-mix(in srgb, var(--raised) 60%, transparent) } .rows .line i { position: absolute; top: 0; bottom: 0; border-radius: 2px; min-width: 3px; transform-origin: left }
        .stage footer { border-top: 1px solid var(--line); display: flex; flex-wrap: wrap; gap: 4px 20px; font-size: 13px } .stage footer b { color: var(--text); font-weight: 550 }
        @media (max-width: 640px) { .map { font-size: 11px; padding-inline: 0 } .now { display: block } #clock { display: block; margin-bottom: 8px } #says { min-height: 42px } .rows > div { grid-template-columns: 104px 1fr 62px; gap: 8px; padding-inline: 10px } .rows .in span:first-child { padding-left: 8px } #slowed { display: none } }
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
    const recorded = <?= json_encode($record, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
    const result = <?= json_encode(route('profiling.replay.result', ['id' => '__id__']), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
    const ms = n => n < 10 ? n.toFixed(2) : n.toFixed(1);

    /* What happened when, as steps of [stage, start, length, name, what to say]. A record
       without events (recorded with debug off) is laid out from its totals. */
    function steps(r) {
        const events = r.events || [];
        const find = stage => events.find(e => e[0] === stage);
        const controller = find('controller') || (r.controller_ms > 0 ? ['controller', r.total_ms - r.controller_ms, r.controller_ms] : null);
        const view = find('view') || (r.view_ms > 0 ? ['view', r.total_ms - r.view_ms, r.view_ms] : null);
        const list = [['boot', 0, r.boot_ms, 'Boot', '<b>The framework gets ready.</b> Config, route table, providers, modules, global middlewares.' + (r.boot_files ? ` ${r.boot_files} files.` : '')]];
        const reached = controller ? controller[1] : r.total_ms;
        list.push(['framework', r.boot_ms, Math.max(0, reached - r.boot_ms), 'Route', controller
            ? '<b>The route is matched</b> and its middlewares have their say.' : `<b>It never reached a controller.</b> The answer was ${r.status}.`]);
        if (controller) list.push(['controller', controller[1], controller[2], 'Controller', `<b>${esc(r.handler || 'The controller')}</b> is at work.`]);
        events.filter(e => e[0] === 'query').forEach(e => list.push(['query', e[1], e[2], e[3] || 'query', `<b>The database is asked</b> and answers in ${ms(e[2])} ms. <code>${esc(e[3] || '')}</code>`]));
        if (view) list.push(['view', view[1], view[2], 'View', '<b>The template is rendered.</b>']);
        const done = controller ? controller[1] + controller[2] : r.total_ms;
        list.push(['answer', done, Math.max(0, r.total_ms - done), 'Answer', '<b>The answer is ready</b> and leaves; the session is written.']);
        return list;
    }

    const stage = $('stage'), map = $('map'), still = matchMedia('(prefers-reduced-motion: reduce)').matches;
    let record = null, list = [], at = 0, playing = false, last = 0, bars = [], runs = [];

    function spot(name) {
        const box = map.getBoundingClientRect(), dot = map.querySelector(`[data-at=${name}] > i`).getBoundingClientRect();
        $('ball').style.transform = `translate(${dot.left + dot.width / 2 - box.left}px, ${dot.top + dot.height / 2 - box.top}px)`;
    }

    function draw() {
        const now = at * record.total_ms;
        $('clock').textContent = ms(now) + ' ms';
        $('seek').value = at * 1000;
        bars.forEach(([bar, start, length]) => bar.style.transform = `scaleX(${length ? Math.min(1, Math.max(0, (now - start) / length)) : +(now >= start)})`);

        /* the innermost step under the hand: a query or the view over the controller that called it */
        const inside = list.filter(s => now >= s[1] && now < s[1] + s[2]);
        const step = at >= 1 ? null : inside.find(s => s[0] === 'query') || inside.find(s => s[0] === 'view') || inside[inside.length - 1] || list[0];
        map.querySelectorAll('[data-at]').forEach(el => {
            const own = list.filter(s => s[0] === el.dataset.at);
            el.classList.toggle('on', step ? el.dataset.at === step[0] : el.dataset.at === 'answer');
            el.classList.toggle('done', el.dataset.at === 'out' || (own.length > 0 && now >= own[0][1]));
        });
        spot(step ? step[0] : 'answer');
        const queries = list.filter(s => s[0] === 'query');
        const say = step ? step[4] : `<b>Done in ${ms(record.total_ms)} ms.</b> ${queries.length ? `${queries.length} quer${queries.length > 1 ? 'ies' : 'y'} took ${ms(queries.reduce((sum, s) => sum + s[2], 0))} ms of it.` : 'No query was recorded.'}`;
        if ($('says').innerHTML !== say) $('says').innerHTML = say;
    }

    function tick(time) {
        if (!playing) return;
        at = Math.min(1, at + (time - last) / 1000 / $('speed').value);
        last = time;
        draw();
        at < 1 ? requestAnimationFrame(tick) : pause();
    }
    function play() {
        if (at >= 1) at = 0;
        playing = true;
        last = performance.now();
        $('play').textContent = 'Pause';
        requestAnimationFrame(tick);
    }
    function pause() {
        playing = false;
        $('play').textContent = at >= 1 ? 'Again' : 'Play';
    }

    function show(r, then) {
        record = r;
        list = steps(r);
        stage.hidden = false;
        map.classList.toggle('dry', !list.some(s => s[0] === 'query'));
        $('title').textContent = `${r.method} ${r.url}`;

        const before = medians[r.url], change = before ? (r.total_ms - before) / before * 100 : 0;
        $('verdict').innerHTML = then || (before && r !== recorded ? `${ms(r.total_ms)} ms, recorded median ${ms(before)} ms: <span class="${change > 10 ? 'warn' : 'good'}">${Math.abs(change) < 10 ? 'about the same' : Math.abs(change).toFixed(0) + '% ' + (change > 0 ? 'slower' : 'faster')}</span>` : `${ms(r.total_ms)} ms`);

        const shown = list.filter(s => s[0] !== 'query').concat(list.filter(s => s[0] === 'query').slice(0, 40)).sort((a, b) => a[1] - b[1] || b[2] - a[2]);
        const more = list.length - shown.length;
        $('rows').innerHTML = shown.map((s, i) => `<div data-i="${i}" class="${s[0] === 'query' ? 'in' : ''}" title="${esc(s[3])}"><span>${esc(s[3])}</span><span class="line"><i class="${s[0]}" style="left:${(s[1] / r.total_ms * 100).toFixed(2)}%;width:${(s[2] / r.total_ms * 100).toFixed(2)}%${s[0] === 'answer' ? ';background:var(--accent)' : ''}"></i></span><span class="n muted">${ms(s[2])} ms</span></div>`).join('') + (more > 0 ? `<div><span class="muted">and ${more} more queries</span></div>` : '');
        bars = [...$('rows').querySelectorAll('.line i')].map((bar, i) => [bar, shown[i][1], shown[i][2]]);
        $('rows').querySelectorAll('[data-i]').forEach(row => row.onclick = () => {
            pause();
            at = Math.min(.9999, (shown[row.dataset.i][1] + shown[row.dataset.i][2] / 2) / r.total_ms);
            draw();
            pause();
        });
        $('facts').innerHTML = [`Status <b>${r.status}</b>`, `Peak memory <b>${r.memory_mb} MB</b>`, `Files <b>${r.files}</b>`, `Opcache <b>${r.opcache ? 'on' : 'off'}</b>`, r.waited ? `The browser waited <b>${ms(r.waited)} ms</b>` : `Recorded <b>${esc(r.at)}</b>`, r.events ? '' : 'Recorded without debug, so the steps are laid out from the totals'].filter(Boolean).map(f => `<span>${f}</span>`).join('');
        slowed();
        pause();
        at = still ? 1 : 0;
        draw();
        still ? pause() : play();
    }
    const slowed = () => record && ($('slowed').textContent = Math.round($('speed').value * 1000 / record.total_ms) + '× slower');

    $('play').onclick = () => playing ? pause() : play();
    $('seek').oninput = () => { const to = $('seek').value / 1000; pause(); at = to; draw(); pause(); };
    $('speed').onchange = slowed;
    addEventListener('resize', () => record && draw());

    async function once(url) {
        const id = [...crypto.getRandomValues(new Uint8Array(8))].map(b => b.toString(16).padStart(2, '0')).join('');
        const began = performance.now();
        const answer = await fetch(url, { headers: { 'X-Profile-Run': id }, redirect: 'manual', cache: 'no-store', credentials: 'same-origin' });
        if (answer.type !== 'opaqueredirect') await answer.text();
        const waited = performance.now() - began;
        /* the record is written after the answer has left */
        for (let i = 0; i < 20; i++) {
            const r = await (await fetch(result.replace('__id__', id), { cache: 'no-store' })).json();
            if (!r.waiting) return Object.assign(r, { waited });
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
                $('said').textContent = `Running ${i} of ${times}…`;
                runs.push(await once(url));
            }
            const middle = [...runs].sort((a, b) => a.total_ms - b.total_ms)[Math.floor(times / 2)];
            $('said').textContent = times > 1 ? `${times} runs, ${ms(Math.min(...runs.map(r => r.total_ms)))} to ${ms(Math.max(...runs.map(r => r.total_ms)))} ms. Playing the one in the middle.` : 'Ran once.';
            $('runs').innerHTML = times > 1 ? runs.map((r, i) => `<button type="button" aria-pressed="${r === middle}" aria-label="Run ${i + 1}">${ms(r.total_ms)}</button>`).join('') : '';
            $('runs').querySelectorAll('button').forEach((chip, i) => chip.onclick = () => {
                $('runs').querySelectorAll('button').forEach(other => other.setAttribute('aria-pressed', other === chip));
                show(runs[i]);
            });
            show(middle);
        } catch (error) {
            $('said').innerHTML = `<span class="bad">${esc(error.message)}</span>`;
        }
        button.disabled = false;
    };

    if (recorded) show(recorded, `${ms(recorded.total_ms)} ms, as it was recorded`);
})();
</script>
<?php endif ?>
@endsection
