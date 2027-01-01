<?php

use zFramework\Core\Facades\Auth;

$signedIn = Auth::check();
$ready    = $configured && $migrated;
?>
@extends('app.main')
@section('body')
<div>
    <div class="zf-head">
        <div>
            <a href="{{ route('examples') }}" class="zf-back">← <?= $t('Examples') ?></a>
            <h1><?= $t('Push notifications') ?></h1>
            <p><?= $t('Reach this browser after the tab is closed. Subscribe here, then send from here, from another tab, or from the terminal.') ?></p>
        </div>
    </div>

    <?php if (!$configured) : ?>
    <div class="zf-note">
        <?= $t('<b>Not configured.</b> Generate a key pair once - <code>php terminal push-notification keys {app}</code> - and paste <code>public_key</code> and <code>private_key</code> into <code>config/push-notification.php</code> under <code>apps.{app}</code>, with a <code>mailto:</code> subject. Then <code>php terminal db migrate</code> for the subscriptions table. No account with anyone is needed; the browser vendor delivers.', ['app' => htmlspecialchars($app)]) ?>
    </div>
    <?php elseif (!$migrated) : ?>
    <div class="zf-note"><?= $t('<b>One step left.</b> The subscriptions have no table yet: <code>php terminal db migrate</code>, then reload this page.') ?></div>
    <?php endif ?>

    <div class="zf-facts">
        <span><?= $t('browser') ?> <b id="st-support">…</b></span>
        <span><?= $t('permission') ?> <b id="st-permission">…</b></span>
        <span><?= $t('this browser') ?> <b id="st-status">…</b></span>
        <span><?= $t('stored subscriptions') ?> <b><?= (int) $stored ?></b></span>
        <?php if ($signedIn) : ?><span><?= $t('yours') ?> <b><?= (int) $mine ?></b></span><?php endif ?>
    </div>

    <div class="row g-4">

        {{-- 1. Subscribe --}}
        <div class="col-lg-6">
            <div class="card zf-card h-100">
                <div class="card-body">
                    <h2 class="card-title"><i class="fad fa-bell-plus me-2 text-secondary"></i><?= $t('1. Subscribe this browser') ?></h2>
                    <p><?= $t('Registers <code>/service-worker.js</code>, asks for permission (once - a "no" is not asked again until the user changes it in site settings), and stores the subscription with the topic <code>demo</code>. Chrome, Firefox, Edge, Safari 16.4+; https or localhost only.') ?></p>
                    <div class="d-flex flex-wrap gap-2 mb-2">
                        <button class="btn btn-primary btn-sm" id="sub-btn" <?= $ready ? '' : 'disabled' ?>><?= $t('Subscribe') ?></button>
                        <button class="btn btn-sm border" id="unsub-btn" <?= $ready ? '' : 'disabled' ?>><?= $t('Unsubscribe') ?></button>
                    </div>
                    <div class="zf-log" id="sub-log"><div class="text-secondary small"><?= $t('nothing yet') ?></div></div>
                </div>
                <details class="card-footer">
                    <summary><?= $t('Show the code') ?></summary>
<pre class="zf-code"><code>&lt;script src="/assets/js/push-notification.js"&gt;&lt;/script&gt;

const result = await PushNotification.subscribe({ topics: ['demo'] });
if (!result.status) console.log('not subscribed:', result.reason);   // unsupported | denied | no-key | rejected

await PushNotification.status();   // unsupported | denied | prompt | subscribed | unsubscribed
await PushNotification.unsubscribe();</code></pre>
                </details>
            </div>
        </div>

        {{-- <?= $t('2. Send') ?> --}}
        <div class="col-lg-6">
            <div class="card zf-card h-100">
                <div class="card-body">
                    <h2 class="card-title"><i class="fad fa-paper-plane me-2 text-secondary"></i><?= $t('2. Send') ?></h2>
                    <p><?= $t('The server picks who: this browser\'s subscription, everything you own, whoever asked for the topic, or everyone. Close the tab first if you want to see the point.') ?></p>
                    <form id="send-form" class="mb-2">
                        <?= csrf() ?>
                        <div class="row g-2 mb-2">
                            <div class="col-5"><input type="text" name="title" class="form-control form-control-sm" value="<?= $t('Hello from zFramework') ?>" maxlength="80"></div>
                            <div class="col-7"><input type="text" name="body" class="form-control form-control-sm" value="<?= $t('Sent at {time} - click me', ['time' => date('H:i:s')]) ?>" maxlength="160"></div>
                        </div>
                        <input type="hidden" name="endpoint" id="endpoint">
                        <div class="d-flex flex-wrap gap-2">
                            <button class="btn btn-primary btn-sm" data-to="browser" <?= $ready ? '' : 'disabled' ?>><?= $t('This browser') ?></button>
                            <button class="btn btn-sm border" data-to="user" <?= $ready && $signedIn ? '' : 'disabled' ?> title="<?= $signedIn ? $t('every device you subscribed with') : $t('sign in first') ?>"><?= $t('Me, every device') ?></button>
                            <button class="btn btn-sm border" data-to="topic" <?= $ready ? '' : 'disabled' ?>><?= $t('Topic demo') ?></button>
                            <button class="btn btn-sm border" data-to="all" <?= $ready ? '' : 'disabled' ?>><?= $t('Everyone') ?></button>
                        </div>
                    </form>
                    <div class="zf-log" id="send-log"><div class="text-secondary small"><?= $t('nothing yet') ?></div></div>
                </div>
                <details class="card-footer">
                    <summary><?= $t('Show the code') ?></summary>
<pre class="zf-code"><code>PushNotification::toUser(Auth::id())->send(['title' => $title, 'body' => $body, 'url' => '/demo/push-notification']);
PushNotification::toTopic('demo')->send([...]);
PushNotification::toAll()->send([...]);
PushNotification::toSubscription($row)->send([...]);   <?= $t('// one known device') . "\n" ?>

// returns ['queued' => n, 'sent' => n, 'failed' => n, 'removed' => n, 'errors' => [...]]
<?= $t('// queued when config queue=true and redis is up: php terminal queue work push-notification') ?></code></pre>
                </details>
            </div>
        </div>

        {{-- 3. From outside --}}
        <div class="col-12">
            <div class="card zf-card">
                <div class="card-body">
                    <h2 class="card-title"><i class="fad fa-terminal me-2 text-secondary"></i><?= $t('3. From anywhere else') ?></h2>
                    <p><?= $t('A subscription is a row in <code>push_notification_subscriptions</code>; anything on the server can address it. Subscribe above, close this tab, then from a terminal:') ?></p>
<pre class="zf-code"><code>php terminal push-notification send <?= htmlspecialchars($app) ?> --title="Still here" --body="The tab is closed and this arrived" --all
php terminal push-notification test      <?= $t('# the encryption against the RFC 8291 vectors - run this first on a new server') ?></code></pre>
                </div>
            </div>
        </div>

    </div>
</div>
@endsection

@section('footer')
<script src="{{ asset('/assets/js/push-notification.js') }}"></script>
<script>
(async () => {
    const say = (text, put = {}) => text.replace(/\{(\w+)\}/g, (all, key) => put[key] ?? all);
    const words = { 'unsupported': <?= $js('unsupported') ?>, 'granted': <?= $js('granted') ?>, 'denied': <?= $js('denied') ?>, 'default': <?= $js('default') ?>, 'prompt': <?= $js('prompt') ?>, 'subscribed': <?= $js('subscribed') ?>, 'unsubscribed': <?= $js('unsubscribed') ?>, 'no-key': <?= $js('no-key') ?>, 'rejected': <?= $js('rejected') ?> }, word = key => words[key] ?? key;
    const $log = (id, html) => {
        const box = document.getElementById(id);
        if (box.dataset.empty !== '0') { box.innerHTML = ''; box.dataset.empty = '0'; }
        box.insertAdjacentHTML('beforeend', `<div><small class="text-secondary">${new Date().toTimeString().slice(0, 8)}</small> ${html}</div>`);
        box.scrollTop = box.scrollHeight;
    };
    const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

    const refresh = async () => {
        document.getElementById('st-support').textContent    = PushNotification.support() ? <?= $js('supported') ?> : <?= $js('unsupported') ?>;
        document.getElementById('st-permission').textContent = ('Notification' in window) ? word(Notification.permission) : '-';
        document.getElementById('st-status').textContent     = word(await PushNotification.status());

        // This browser's own endpoint, so "this browser" can address exactly it.
        const reg = 'serviceWorker' in navigator ? await navigator.serviceWorker.getRegistration('/') : null;
        const sub = reg ? await reg.pushManager.getSubscription() : null;
        document.getElementById('endpoint').value = sub ? sub.endpoint : '';
    };
    await refresh();

    document.getElementById('sub-btn').onclick = async () => {
        const r = await PushNotification.subscribe({ topics: ['demo'] });
        $log('sub-log', r.status ? <?= $js('<span class="text-success">subscribed</span> - the endpoint is stored server-side') ?> : say(<?= $js('<span class="text-danger">not subscribed:</span> {reason}') ?>, { reason: esc(word(r.reason)) }));
        await refresh();
    };
    document.getElementById('unsub-btn').onclick = async () => {
        const r = await PushNotification.unsubscribe();
        $log('sub-log', r.status ? <?= $js('unsubscribed on both sides') ?> : say(<?= $js('<span class="text-danger">failed:</span> {reason}') ?>, { reason: esc(word(r.reason)) }));
        await refresh();
    };

    document.querySelectorAll('#send-form [data-to]').forEach(btn => btn.onclick = async e => {
        e.preventDefault();
        const form = document.getElementById('send-form');
        const body = new URLSearchParams(new FormData(form));
        body.set('to', btn.dataset.to);
        if (btn.dataset.to === 'browser' && !body.get('endpoint')) return $log('send-log', <?= $js('<span class="text-danger">this browser is not subscribed</span> - step 1 first') ?>);

        const r = await (await fetch('{{ route("push-notification.examples.send") }}', { method: 'POST', body, credentials: 'same-origin' })).json();
        if (!r.status) return $log('send-log', `<span class="text-danger">${esc(r.reason)}</span>`);
        const s = r.result;
        $log('send-log', say(<?= $js('to <b>{to}</b>: sent {sent}, queued {queued}, failed {failed}, removed {removed}') ?>, { ...s, to: esc(btn.textContent.trim()) }) + (s.errors && s.errors.length ? ` - <span class="text-danger">${esc(JSON.stringify(s.errors).slice(0, 200))}</span>` : '') + (s.sent + s.queued === 0 ? ' <span class="text-secondary">' + <?= $js('(nobody matched)') ?> + '</span>' : ''));
    });
})();
</script>
@endsection
