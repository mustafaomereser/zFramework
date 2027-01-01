@extends('app.main')
@section('body')
<div class="zf-head">
    <div>
        <a href="{{ route('examples') }}" class="zf-back">← <?= $t('Examples') ?></a>
        <h1><?= $t('What one order did') ?></h1>
        <p><?= $t('A customer orders. The page answers at once; the receipt and the packing come after. All of it carries the number of the request that started it.') ?></p>
    </div>
</div>

<style>
    .demo-time { display: grid; grid-template-columns: 74px minmax(0, 1fr) 74px; gap: 2px 14px; align-items: center; font-size: 14px; padding: 9px 0; border-top: 1px solid var(--zf-line); }
    .demo-time:first-child { border-top: 0; }
    .demo-time .kind, .demo-time .at { color: var(--zf-muted); font-size: 13px; }
    .demo-time .at { text-align: right; font-variant-numeric: tabular-nums; }
    .demo-time .track { grid-column: 2 / -1; height: 6px; position: relative; }
    .demo-time .track i { position: absolute; height: 6px; min-width: 3px; border-radius: 3px; background: var(--zf-muted); }
    .demo-time.answer .track i { background: var(--zf-accent); }
    .demo-time.defer .track i, .demo-time.job .track i { background: var(--zf-warn); }
    .demo-time.answer { font-weight: 600; }
</style>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card zf-card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
                    <button class="btn btn-primary btn-sm" id="place" type="button"><?= $t('Place an order') ?></button>
                    <span class="small text-secondary" id="state"><?= $t('Saved into <code>demo_orders</code>.') ?></span>
                </div>
                <div id="timeline"></div>
                <div id="logs" hidden>
                    <h2 class="card-title mt-4"><?= $t('The log, asked for that number') ?></h2>
                    <pre class="demo-out"></pre>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card zf-card">
            <div class="card-body">
                <h2 class="card-title"><?= $t('The code') ?></h2>
<pre class="zf-code"><code>$order = (new Orders)->insert([...]);
Log::info('Order placed',
          ['order' => $order['id']]);

<?= $t('// this process, once the visitor has the page') . "\n" ?>
Defer::after(fn() => $this->sendReceipt($order));

<?= $t('// kept, retried, run by a worker of its own') . "\n" ?>
Queue::push([PackOrder::class, 'handle'],
            ['order' => $order['id']]);

return Response::json([...]);</code></pre>
                <p class="text-secondary mt-3" style="font-size: 14px"><?= $t('<b>Which one?</b> What may be lost goes to <code>Defer</code>: a counter, a warm cache. What may not goes to <code>Queue</code>.') ?></p>
                <p class="text-secondary mb-0" style="font-size: 14px">
                    <?php if ($queue) : ?>
                        <?= $t('A queue is configured here, so the packing waits for <code>php terminal queue work</code>.') ?>
                    <?php else : ?>
                        <?= $t('No queue is configured here, so the packing also runs in this process after the response. <code>framework.queue.driver</code> changes that, the code stays.') ?>
                    <?php endif ?>
                    <?= $t('The receipt and the packing are pauses that stand for the work.') ?>
                </p>
            </div>
        </div>
    </div>
</div>
@endsection

@section('footer')
@include('Examples.views.shop')
<script>
(() => {
    const names = { route: <?= $js('request') ?>, query: <?= $js('query') ?>, log: <?= $js('log') ?>, queue: <?= $js('queue') ?>, answer: <?= $js('answer') ?>, defer: <?= $js('after') ?>, job: <?= $js('job') ?> };
    const button = document.getElementById('place'), state = document.getElementById('state'), logs = document.getElementById('logs');

    const draw = answer => {
        const end = Math.max(1, ...answer.events.map(event => event.at + event.ms));
        document.getElementById('timeline').innerHTML = answer.events.map(event => `
            <div class="demo-time ${event.kind}">
                <span class="kind">${names[event.kind]}</span><span>${shop.esc(event.text)}</span><span class="at">${event.at.toFixed(1)} ms</span>
                <span class="track"><i style="left: ${Math.min(99, event.at / end * 100)}%; width: ${event.ms / end * 100}%"></i></span>
            </div>`).join('');
        logs.hidden = !answer.logs.length;
        logs.querySelector('pre').textContent = answer.logs.join('\n');
    };

    button.onclick = async () => {
        button.disabled = true;
        const started = performance.now();
        const order = await shop.post('<?= route('examples.order.place') ?>', {});
        const waited = Math.round(performance.now() - started);
        if (!order.status) return button.disabled = false;

        // Ten seconds at most: without a queue worker the job never comes.
        for (let i = 0, answer; i < 40; i++) {
            answer = await (await fetch(`<?= route('examples.order.trace', ['trace' => 'TRACE']) ?>?request=${order.request}`.replace('TRACE', order.trace))).json();
            draw(answer);
            const last = Math.round(Math.max(...answer.events.map(event => event.at + event.ms)));
            state.innerHTML = shop.say(<?= $js('The browser waited <b>{waited} ms</b>, the work took <b>{took} ms</b>. Request <code>{id}</code>') ?>, { waited, took: last, id: shop.esc(order.request) })
                + (waited >= last && answer.done ? '<br>' + <?= $js('This server cannot answer first and go on working (<code>php -S</code> cannot). PHP-FPM, LiteSpeed and php-application-server do.') ?> : '')
                + (!answer.done && i > 8 ? '<br>' + <?= $js('The packing waits for <code>php terminal queue work</code>.') ?> : '');
            if (answer.done) break;
            await new Promise(resolve => setTimeout(resolve, 250));
        }
        button.disabled = false;
    };
})();
</script>
@endsection
