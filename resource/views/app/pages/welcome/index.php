@extends('app.main')
@section('body')
<section class="zf-hero">
    <div>
        <h1><?= _l('lang.start.title') ?></h1>
        <p><?= _l('lang.start.lead') ?></p>
        <div class="links">
            <a href="https://github.com/mustafaomereser/zFramework/blob/main/README.md" target="_blank" class="btn btn-brand"><?= _l('lang.start.docs') ?></a>
            <?php if (isset($GLOBALS['menu']['examples'])) : ?><a href="<?= $GLOBALS['menu']['examples']['route'] ?>" class="btn border"><?= _l('lang.examples') ?></a><?php endif ?>
            <a href="https://github.com/mustafaomereser/zFramework" target="_blank" class="btn border"><i class="fab fa-github me-1"></i> GitHub</a>
        </div>
    </div>

    <div class="zf-orbit" aria-hidden="true">
        <div class="scene">
            <div class="up"><div class="z"><?php for ($layer = 0; $layer < 11; $layer++) : ?><svg viewBox="0 0 90 100" style="--i: <?= $layer ?>"><path d="M4 0H90V21L36 79H88V100H0V79L54 21H4Z" /></svg><?php endfor ?></div></div>
            <div class="ring"><?php foreach (mb_str_split(str_repeat('FRAMEWORK•', 3)) as $i => $letter) : ?><span style="--i: <?= $i ?>"><?= $letter ?></span><?php endforeach ?></div>
        </div>
    </div>
</section>

<section class="zf-checks">
    <div>
        <div class="name">PHP <?= PHP_VERSION ?></div>
        <span class="zf-state <?= $missing ? 'bad' : 'ok' ?>"><?= _l($missing ? 'lang.start.missing' : 'lang.start.ready') ?></span>
        <?php if ($missing) : ?><div class="hint"><?= _l('lang.start.extensions') ?> <code><?= implode('</code> <code>', $missing) ?></code></div><?php endif ?>
    </div>
    <div>
        <div class="name"><?= _l('lang.start.key') ?></div>
        <span class="zf-state <?= $has_key ? 'ok' : 'bad' ?>"><?= _l($has_key ? 'lang.start.ready' : 'lang.start.missing') ?></span>
        <?php if (!$has_key) : ?><div class="hint"><code>php terminal security key</code></div><?php endif ?>
    </div>
    <div id="database">
        <div class="name"><?= _l('lang.start.database') ?></div>
        <span class="zf-state">…</span>
        <div class="hint" hidden></div>
    </div>
    <div>
        <div class="name"><?= _l('lang.start.debug') ?></div>
        <span class="zf-state <?= $debug ? 'warn' : 'ok' ?>"><?= _l($debug ? 'lang.start.on' : 'lang.start.off') ?></span>
        <?php if ($debug) : ?><div class="hint"><?= _l('lang.start.debug-hint') ?></div><?php endif ?>
    </div>
</section>

<section class="zf-terminal">
    <div class="bar">
        <span><?= _l('lang.start.try') ?></span>
        <?php foreach (['help', 'inspect ready', 'route list', 'db migrate', 'state check', 'make controller PostController'] as $command) : ?>
            <button type="button" data-command="<?= $command ?>"><?= $command ?></button>
        <?php endforeach ?>
    </div>
    <pre id="terminal-body" aria-live="polite"><?= _l('lang.start.terminal') ?></pre>
    <form id="terminal-form">
        <?= csrf() ?>
        <label for="terminal-input">php terminal</label>
        <input type="text" name="command" id="terminal-input" autocomplete="off" autocapitalize="off" spellcheck="false">
    </form>
</section>

<p class="text-secondary mt-4 mb-0" style="font-size: 14px"><?= _l('lang.start.edit') ?> <code>route/web.php</code> <code>resource/views/app/pages/welcome/index.php</code></p>
@endsection

@section('footer')
<script>
    // The scene leans a little towards the pointer.
    (() => {
        const scene = document.querySelector('.zf-orbit .scene');
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.querySelector('.zf-hero').addEventListener('pointermove', e => {
            scene.style.setProperty('--x', ((e.clientX / innerWidth - .5) * 24).toFixed(1));
            scene.style.setProperty('--y', ((.5 - e.clientY / innerHeight) * 14).toFixed(1));
        });
    })();

    // Asked for after the page is drawn: a database that is down takes two seconds to say so.
    $.get('<?= route("welcome.database") ?>', database => {
        const row = $('#database');
        row.find('.zf-state').addClass(database.ok ? 'ok' : 'bad').text(database.state);
        if (database.hint) row.find('.hint').html(database.hint).removeAttr('hidden');
    });

    (() => {
        const input = document.getElementById('terminal-input'), body = document.getElementById('terminal-body');

        // Up and down walk the last 50 commands, a half-typed one is kept meanwhile.
        const key = 'zf-terminal-history';
        let history = [], draft = '';
        try { history = JSON.parse(localStorage.getItem(key) || '[]'); } catch (e) { }
        let cursor = history.length;

        const remember = command => {
            if (history[history.length - 1] !== command) history.push(command);
            history = history.slice(-50);
            cursor = history.length;
            draft = '';
            try { localStorage.setItem(key, JSON.stringify(history)); } catch (e) { }
        };

        input.addEventListener('keydown', e => {
            if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
            e.preventDefault();
            if (cursor === history.length) draft = input.value;
            cursor = e.key === 'ArrowUp' ? Math.max(0, cursor - 1) : Math.min(history.length, cursor + 1);
            input.value = cursor === history.length ? draft : history[cursor];
            input.setSelectionRange(input.value.length, input.value.length);
        });

        // A command from the row is written, not run: Enter is the visitor's.
        document.querySelectorAll('[data-command]').forEach(button => button.onclick = () => {
            input.value = button.dataset.command;
            input.focus({ preventScroll: true });
        });

        const done = () => {
            input.disabled = false;
            input.focus({ preventScroll: true });
            body.scrollTop = body.scrollHeight;
        };

        $('#terminal-form').sbmt(form => {
            const command = input.value.trim();
            if (!command) return;
            remember(command);
            const data = $.core.SToA(form);
            input.disabled = true;
            body.parentElement.classList.add('used'); // it takes its room when there is something to show
            body.textContent = '<?= _l('lang.loading') ?>…';
            $.post('<?= route("store") ?>', data, output => {
                body.innerHTML = String(output).replace(/^(\s|<br\s*\/?>)+/i, '');
                input.value = '';
                done();
                if (command === 'help') body.scrollTop = 0; // a manual is read from its first line
            }).fail(e => {
                let message = e.statusText;
                try { message = JSON.parse(e.responseText).message; } catch (_) { }
                body.textContent = message;
                done();
            });
        });
    })();
</script>
@endsection
