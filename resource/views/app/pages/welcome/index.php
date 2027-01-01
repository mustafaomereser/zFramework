@extends('app.main')
@section('body')
<div class="zf-head">
    <div>
        <h1><?= _l('lang.start.title') ?></h1>
        <p><?= _l('lang.start.lead') ?></p>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card zf-card h-100">
            <div class="card-body">
                <h2 class="card-title mb-3"><?= _l('lang.start.setup') ?></h2>
                <div class="zf-rows">
                    <div>
                        <div class="top">PHP <?= PHP_VERSION ?> <span class="zf-state <?= $missing ? 'bad' : 'ok' ?>"><?= _l($missing ? 'lang.start.missing' : 'lang.start.ready') ?></span></div>
                        <?php if ($missing) : ?><div class="hint"><?= _l('lang.start.extensions') ?> <code><?= implode('</code> <code>', $missing) ?></code></div><?php endif ?>
                    </div>
                    <div>
                        <div class="top"><?= _l('lang.start.key') ?> <span class="zf-state <?= $has_key ? 'ok' : 'bad' ?>"><?= _l($has_key ? 'lang.start.ready' : 'lang.start.missing') ?></span></div>
                        <?php if (!$has_key) : ?><div class="hint"><code>php terminal security key</code></div><?php endif ?>
                    </div>
                    <div id="database">
                        <div class="top"><?= _l('lang.start.database') ?> <span class="zf-state">…</span></div>
                        <div class="hint" hidden></div>
                    </div>
                    <div>
                        <div class="top"><?= _l('lang.start.debug') ?> <span class="zf-state <?= $debug ? 'warn' : 'ok' ?>"><?= _l($debug ? 'lang.start.on' : 'lang.start.off') ?></span></div>
                        <?php if ($debug) : ?><div class="hint"><?= _l('lang.start.debug-hint') ?></div><?php endif ?>
                    </div>
                    <div>
                        <div class="top"><?= _l('lang.start.edit') ?></div>
                        <div class="hint"><code>route/web.php</code><br><code>resource/views/app/pages/welcome/index.php</code></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="zf-terminal">
            <div class="bar">
                <span><?= _l('lang.start.try') ?></span>
                <?php foreach (['help', 'inspect ready', 'route list', 'db migrate', 'state check'] as $command) : ?>
                    <button type="button" data-command="<?= $command ?>"><?= $command ?></button>
                <?php endforeach ?>
            </div>
            <pre id="terminal-body" aria-live="polite"><?= _l('lang.start.terminal') ?></pre>
            <form id="terminal-form">
                <?= csrf() ?>
                <label for="terminal-input">php terminal</label>
                <input type="text" name="command" id="terminal-input" autocomplete="off" autocapitalize="off" spellcheck="false">
            </form>
        </div>
    </div>
</div>

<div class="row g-4 mt-0">
    <?php foreach ([
        [route('examples'), 'fad fa-flask', 'examples', false],
        ['https://github.com/mustafaomereser/zFramework/blob/main/README.md', 'fad fa-book', 'docs', true],
        ['https://github.com/mustafaomereser/zFramework', 'fab fa-github', 'github', true],
    ] as [$link, $icon, $key, $outside]) : ?>
        <div class="col-md-4">
            <a href="<?= $link ?>" <?= $outside ? 'target="_blank"' : null ?> class="card zf-card h-100">
                <div class="card-body">
                    <h2 class="card-title"><i class="<?= $icon ?> text-secondary me-2"></i><?= _l("lang.start.$key") ?></h2>
                    <p class="mb-0"><?= _l("lang.start.$key-text") ?></p>
                </div>
            </a>
        </div>
    <?php endforeach ?>
</div>
@endsection

@section('footer')
<script>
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
