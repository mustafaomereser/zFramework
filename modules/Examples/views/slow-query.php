@extends('app.main')
@section('body')
<div class="zf-head">
    <div>
        <a href="{{ route('examples') }}" class="zf-back">← Examples</a>
        <h1>The search got slow</h1>
        <p>The shop grew, and finding a customer's orders takes longer every month. Nobody has to guess why.</p>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card zf-card">
            <div class="card-body">
                <div class="demo-step">
                    <b>1</b>
                    <div>
                        <h2>A year of orders</h2>
                        <p>Creates <code>demo_orders</code> and puts 200,000 rows in it. A few seconds.</p>
                        <button class="btn btn-primary btn-sm" id="fill" type="button">Fill the shop</button>
                        <span id="filled" class="ms-2 small text-secondary"></span>
                    </div>
                </div>
                <div class="demo-step">
                    <b>2</b>
                    <div>
                        <h2>Find a customer</h2>
                        <form id="search" class="input-group input-group-sm mt-2">
                            <input name="email" class="form-control" value="customer42@example.com" autocomplete="off" aria-label="E-mail">
                            <button class="btn btn-primary" type="submit">Search</button>
                        </form>
                        <div class="demo-bar" id="without" hidden><span>No index</span><div><i></i></div><b></b></div>
                        <div class="demo-bar good" id="with" hidden><span>With index</span><div><i></i></div><b></b></div>
                        <div id="result" class="small text-secondary mt-3"></div>
                    </div>
                </div>
                <div class="demo-step">
                    <b>3</b>
                    <div>
                        <h2>What the framework says</h2>
                        <p id="advice">Search first.</p>
                        <pre class="zf-code demo-code" id="suggestion" hidden></pre>
                        <button class="btn btn-primary btn-sm" id="create" type="button" hidden>Create it and search again</button>
                        <button class="btn btn-sm border" id="drop" type="button" hidden>Drop it again</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card zf-card">
            <div class="card-body">
                <h2 class="card-title">The code</h2>
                <p>The search is an ordinary query. Nothing is added to it.</p>
<pre class="zf-code"><code>(new Orders)
    ->where('email', $email)
    ->orderBy(['created_at' => 'DESC'])
    ->limit(20)
    ->get();</code></pre>
                <p class="text-secondary mt-3" style="font-size: 14px">In your own application switch the analyzer on. It looks at every query while debug is on:</p>
<pre class="zf-code"><code>// config/framework.php
'profiling' => ['queryAnalyze' => true]</code></pre>
                <p class="text-secondary mt-3 mb-0" style="font-size: 14px">
                    <?php if (is_file(BASE_PATH . '/modules/Profiling/info.php')) : ?><a href="/profiling/queries">/profiling/queries</a><?php else : ?><code>/profiling/queries</code><?php endif ?>
                    then lists every index worth adding and the queries that repeat in a loop, and writes the index into your migration with one click.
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
    const $ = id => document.getElementById(id);
    const times = { without: null, with: null };

    const bars = () => {
        const longest = Math.max(times.without ?? 0, times.with ?? 0);
        for (const key of ['without', 'with']) {
            $(key).hidden = times[key] === null;
            $(key).querySelector('i').style.width = (times[key] / longest * 100) + '%';
            $(key).querySelector('b').textContent = (times[key] ?? 0).toFixed(1) + ' ms';
        }
    };

    const search = async button => {
        const answer = await shop.post('<?= route('examples.slow-query.search') ?>', { email: $('search').email.value }, button);
        if (!answer.status) return;

        const indexed = answer.indexes.length > 0;
        times[indexed ? 'with' : 'without'] = answer.ms;
        bars();

        const read = Number(answer.scanned ?? 0).toLocaleString('en');
        $('result').textContent = `${answer.returned} order(s) found, ${read} row(s) read to find them.`;
        $('suggestion').hidden = $('create').hidden = !answer.suggestion;
        $('drop').hidden = !indexed;
        $('suggestion').textContent = answer.suggestion ?? '';
        $('advice').innerHTML = answer.suggestion
            ? `The query at <code>${shop.esc(answer.source)}</code> reads the whole table. This index would let it go straight to the rows:`
            : (indexed ? `Nothing to add. The query uses <code>${shop.esc(answer.indexes.join(', '))}</code>.` : 'Nothing to suggest.');
        if (times.with && times.without && indexed) $('result').textContent += ` ${Math.round(times.without / times.with)} times faster than before.`;
    };

    $('fill').onclick = async e => {
        $('filled').textContent = 'filling…';
        const answer = await shop.post('<?= route('examples.slow-query.fill') ?>', {}, e.target);
        $('filled').textContent = answer.status ? `${answer.rows.toLocaleString('en')} orders` : '';
        if (answer.status) { times.without = times.with = null; search(); }
    };

    $('search').onsubmit = e => { e.preventDefault(); search(e.submitter); };

    for (const action of ['create', 'drop']) $(action).onclick = async e => {
        if ((await shop.post('<?= route('examples.slow-query.index') ?>', { do: action }, e.target)).status) search();
    };
})();
</script>
@endsection
