@extends('app.main')
@section('body')
<div class="zf-head">
    <div>
        <a href="{{ route('examples') }}" class="zf-back">← <?= $t('Examples') ?></a>
        <h1><?= $t('Thirty invoices, live') ?></h1>
        <p><?= $t('The end of the month. The list fills while the server is still working, out of one ordinary request.') ?></p>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card zf-card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <button class="btn btn-primary btn-sm" id="start" type="button"><?= $t('Make the invoices') ?></button>
                    <button class="btn btn-sm border" id="stop" type="button" disabled><?= $t('Stop') ?></button>
                    <span class="small text-secondary ms-2" id="state"></span>
                </div>
                <div class="progress" style="height: 8px"><div class="progress-bar" id="bar" style="width: 0"></div></div>
                <div class="zf-log" id="list" style="height: 300px"><span class="text-secondary"><?= $t('Nothing yet.') ?></span></div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card zf-card">
            <div class="card-body">
                <h2 class="card-title"><?= $t('The code') ?></h2>
<pre class="zf-code"><code>Response::stream(function () use ($invoices) {
    foreach ($invoices as $invoice) {
        $this->make($invoice);
        yield json_encode($invoice) . "\n";
    }
}, 'application/x-ndjson');</code></pre>
<pre class="zf-code"><code>const answer = await fetch(url, { signal });
const reader = answer.body.getReader();
<?= $t('// each read() is what has arrived so far') ?></code></pre>
                <p class="text-secondary mt-3 mb-0" style="font-size: 14px"><?= $t('Each <code>yield</code> leaves at once. Nothing is collected, so a million rows take the memory of one. When the visitor leaves, the work stops at the next part. Each invoice here is a short pause that stands for the work.') ?></p>
            </div>
        </div>
    </div>
</div>
@endsection

@section('footer')
@include('Examples.views.shop')
<script>
(() => {
    const $ = id => document.getElementById(id);
    let abort;

    const show = invoice => {
        $('list').insertAdjacentHTML('beforeend', `<div class="d-flex justify-content-between"><span>${shop.say(<?= $js('Invoice {number}') ?>, { number: invoice.number })}</span><span>${invoice.total}.00</span></div>`);
        $('list').scrollTop = $('list').scrollHeight;
        $('bar').style.width = (invoice.number / invoice.of * 100) + '%';
        $('state').textContent = shop.say(<?= $js('{number} of {of}, total {sum}.00, server memory {memory} MB') ?>, invoice);
    };

    $('stop').onclick = () => abort.abort();
    $('start').onclick = async () => {
        abort = new AbortController();
        $('start').disabled = true; $('stop').disabled = false; $('list').innerHTML = ''; $('state').textContent = '';

        try {
            const answer = await fetch('<?= route('examples.invoices.run') ?>', { method: 'POST', body: shop.body(), signal: abort.signal });
            if (!answer.ok) throw new Error(`HTTP ${answer.status}`);

            const reader = answer.body.getReader(), decoder = new TextDecoder();
            let rest = '';
            for (let part; !(part = await reader.read()).done;) {
                const lines = (rest + decoder.decode(part.value, { stream: true })).split('\n');
                rest = lines.pop(); // the last one may be half a line
                lines.forEach(line => show(JSON.parse(line)));
            }
            $('state').textContent += '. ' + <?= $js('Done.') ?>;
        } catch (error) {
            if (error.name !== 'AbortError') jQuery.notify('danger').show(shop.esc(error.message));
            else $('state').textContent += '. ' + <?= $js('Stopped, and so did the server.') ?>;
        }
        $('start').disabled = false; $('stop').disabled = true;
    };
})();
</script>
@endsection
