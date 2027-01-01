@extends('app.main')
@section('body')
<div class="zf-head">
    <div>
        <a href="{{ route('examples') }}" class="zf-back">← <?= $t('Examples') ?></a>
        <h1><?= $t('Somebody guesses coupons') ?></h1>
        <p><?= $t('A customer mistypes a code twice. A script tries thousands. The same line on the route serves the first and stops the second.') ?></p>
    </div>
</div>

<style>
    #tries { display: flex; flex-wrap: wrap; gap: 8px; min-height: 34px; }
    #tries span { padding: 5px 11px; border-radius: 8px; background: var(--zf-soft); font-size: 13px; }
    #tries .no { color: var(--zf-bad); }
    #tries .yes { color: var(--zf-ok); }
</style>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card zf-card">
            <div class="card-body">
                <form id="form" class="input-group input-group-sm mb-2">
                    <input name="code" class="form-control" placeholder="<?= $t('Coupon code') ?>" autocomplete="off" maxlength="40" aria-label="<?= $t('Coupon code') ?>">
                    <button class="btn btn-primary" type="submit"><?= $t('Use it') ?></button>
                </form>
                <button class="btn btn-sm border mb-3" type="button" id="script"><?= $t('Guess ten, like a script') ?></button>
                <div id="tries"></div>
                <p class="mt-3 mb-0" id="state"><?= $t('Five tries in twenty seconds. <code>WELCOME10</code> is the one that works.') ?></p>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card zf-card">
            <div class="card-body">
                <h2 class="card-title"><?= $t('The code') ?></h2>
<pre class="zf-code"><code>Route::throttle(5, 20, block: 15)
    ->group(function () {
        Route::post('/coupon',
            [Shop::class, 'couponTry']);
    });</code></pre>
                <p class="text-secondary mt-3" style="font-size: 14px"><?= $t('The controller knows nothing about it. Past the limit it is not reached at all: the answer is a <code>429</code> with <code>Retry-After</code>, and it costs one small read.') ?></p>
                <p class="text-secondary mb-0" style="font-size: 14px"><?= $t('Counted per address, or per signed-in user with <code>by: \'token\'</code>. The sign-in form of this application has the same line.') ?></p>
            </div>
        </div>
    </div>
</div>
@endsection

@section('footer')
@include('Examples.views.shop')
<script>
(() => {
    const form = document.getElementById('form'), tries = document.getElementById('tries'), state = document.getElementById('state');
    let clock;

    const wait = seconds => {
        clearInterval(clock);
        const tick = () => {
            state.innerHTML = seconds > 0 ? shop.say(<?= $js('Refused before the controller. Again in <b>{seconds}</b> second(s).') ?>, { seconds }) : <?= $js('You may try again.') ?>;
            if (seconds-- <= 0) clearInterval(clock);
        };
        tick();
        clock = setInterval(tick, 1000);
    };

    const attempt = async code => {
        const answer = await fetch('<?= route('examples.coupon.try') ?>', { method: 'POST', body: shop.body({ code }), headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        const json = await answer.json().catch(() => ({}));
        const left = answer.headers.get('X-RateLimit-Remaining');
        const refused = answer.status === 429;

        tries.insertAdjacentHTML('beforeend', `<span class="${refused ? 'no' : json.right ? 'yes' : ''}">${shop.esc(code)}: ${refused ? '429' : json.right ? <?= $js('valid') ?> : answer.ok ? <?= $js('not valid') ?> : answer.status}</span>`);
        if (refused) wait(json.try_again_in);
        else if (answer.ok) { clearInterval(clock); state.textContent = shop.say(<?= $js('{count} tries left.') ?>, { count: left }); }
    };

    form.onsubmit = e => { e.preventDefault(); if (form.code.value.trim()) attempt(form.code.value.trim()); };
    document.getElementById('script').onclick = async e => {
        e.target.disabled = true;
        for (let i = 0; i < 10; i++) await attempt('SAVE' + Math.floor(10 + Math.random() * 90));
        e.target.disabled = false;
    };
})();
</script>
@endsection
