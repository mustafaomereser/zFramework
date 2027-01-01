{{-- What the shop's pages share: a few styles and one way of asking the server. --}}
<style>
    .demo-step { display: flex; gap: 14px; }
    .demo-step > b { flex: none; width: 26px; height: 26px; border-radius: 50%; display: grid; place-items: center; background: var(--zf-soft); font-size: 13px; }
    .demo-step > div { flex: 1; min-width: 0; }
    .demo-step + .demo-step { margin-top: 22px; padding-top: 22px; border-top: 1px solid var(--zf-line); }
    .demo-step h2 { font-size: 16px; margin: 2px 0 4px; }
    .demo-step p { color: var(--zf-muted); font-size: 14px; margin-bottom: 12px; }
    .demo-out { background: #141517; color: #d7d9dd; border-radius: 10px; padding: 14px 16px; margin: 12px 0 0; font-size: 12.5px; line-height: 1.55; max-height: 300px; overflow: auto; white-space: pre-wrap; }
    .demo-bar { display: grid; grid-template-columns: 110px 1fr 84px; align-items: center; gap: 12px; font-size: 14px; margin-top: 10px; }
    .demo-bar i { display: block; height: 14px; border-radius: 7px; background: var(--zf-warn); min-width: 3px; transition: width .5s ease-out; }
    .demo-bar.good i { background: var(--zf-ok); }
    .demo-bar b { text-align: right; font-variant-numeric: tabular-nums; }
    .demo-code { white-space: pre-wrap; overflow-wrap: anywhere; }
    @media (max-width: 575px) { .demo-bar { grid-template-columns: 76px 1fr 72px; } }
</style>
<?= csrf() ?>
<script>
    const shop = {
        esc: text => String(text ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c])),

        say: (text, put = {}) => text.replace(/\{(\w+)\}/g, (all, key) => put[key] ?? all),
        number: value => Number(value).toLocaleString(document.documentElement.lang),

        body(data = {}) {
            const body = new URLSearchParams({ _token: document.querySelector('input[name="_token"]').value });
            for (const [key, value] of Object.entries(data)) [].concat(value).forEach(item => body.append(Array.isArray(value) ? `${key}[]` : key, item));
            return body;
        },

        // The button waits with the request; what went wrong is said on the page.
        async post(url, data, button) {
            if (button) button.disabled = true;
            try {
                const answer = await fetch(url, { method: 'POST', body: shop.body(data), headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                const json = await answer.json().catch(() => ({ status: 0, reason: answer.status === 503 ? <?= $js('The database does not answer: see database/connections.php.') ?> : `HTTP ${answer.status}` }));
                if (!json.status) $.notify('danger').show(shop.esc(json.reason || json.message || `HTTP ${answer.status}`));
                return json;
            } catch (error) {
                $.notify('danger').show(shop.esc(error.message));
                return { status: 0 };
            } finally {
                if (button) button.disabled = false;
            }
        }
    };
</script>
