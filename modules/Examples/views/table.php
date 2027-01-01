@extends('app.main')
@section('body')
<div class="zf-head">
    <div>
        <a href="{{ route('examples') }}" class="zf-back">← Examples</a>
        <h1>The table has to change</h1>
        <p>The shop wants to keep count of its stock. One file says what the table looks like; the framework works out the difference.</p>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card zf-card">
            <div class="card-body">
                <div class="demo-step">
                    <b>1</b>
                    <div>
                        <h2>Change the file</h2>
                        <p>Tick a column and the line is written into <code>Products.php</code>, as you would in your editor.</p>
                        <div class="d-flex flex-wrap gap-3" id="columns">
                            <?php foreach ($columns as $name => $line) : ?>
                                <label class="form-check mb-0"><input class="form-check-input" type="checkbox" value="<?= $name ?>" <?= in_array($name, $chosen) ? 'checked' : null ?>> <code><?= $name ?></code></label>
                            <?php endforeach ?>
                        </div>
                    </div>
                </div>
                <div class="demo-step">
                    <b>2</b>
                    <div>
                        <h2>Look, then apply</h2>
                        <p>Seeing the difference changes nothing. Applying adds what is missing, and keeps a column the file no longer has until you say so.</p>
                        <div class="d-flex flex-wrap gap-2">
                            <button class="btn btn-sm border" data-step="diff" type="button">See the difference</button>
                            <button class="btn btn-sm btn-primary" data-step="migrate" type="button">Apply</button>
                            <button class="btn btn-sm border text-danger" data-step="drop" type="button">Apply and drop the rest</button>
                            <button class="btn btn-sm border ms-auto" data-step="reset" type="button">Start over</button>
                        </div>
                        <pre class="demo-out" id="output" hidden></pre>
                    </div>
                </div>
                <div class="demo-step">
                    <b>3</b>
                    <div>
                        <h2>The table now</h2>
                        <div id="rows" class="table-responsive small text-secondary">Not created yet. Apply creates it.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card zf-card">
            <div class="card-body">
                <h2 class="card-title">The file</h2>
                <p><code>modules/Examples/migrations/products/Products.php</code></p>
                <pre class="zf-code"><code id="code"><?= e($code) ?></code></pre>
                <p class="text-secondary mt-3" style="font-size: 14px">There is no second file for the change and none for undoing it. What the buttons run:</p>
<pre class="zf-code"><code>php terminal db diff --path=products
php terminal db migrate --module=Examples \
                        --path=products</code></pre>
                <p class="text-secondary mt-3 mb-0" style="font-size: 14px">In a real terminal <code>db migrate</code> asks before it drops a column. A page has nobody to ask, so it keeps the column; <code>--no-ask</code> is the third button.</p>
            </div>
        </div>
    </div>
</div>
@endsection

@section('footer')
@include('Examples.views.shop')
<script>
(() => {
    const url = '<?= route('examples.table.step', ['step' => 'STEP']) ?>';
    const boxes = [...document.querySelectorAll('#columns input')], output = document.getElementById('output');

    const step = async (name, data, button) => {
        const answer = await shop.post(url.replace('STEP', name), data, button);
        if (!answer.status) return;

        document.getElementById('code').textContent = answer.code;
        boxes.forEach(box => box.checked = answer.chosen.includes(box.value));
        output.hidden = !answer.output;
        output.innerHTML = answer.output;

        const rows = answer.rows, table = document.getElementById('rows');
        table.innerHTML = !rows ? 'Not created yet. Apply creates it.' : !rows.length ? 'Empty.'
            : '<table class="table table-sm mb-0"><thead><tr>' + Object.keys(rows[0]).map(name => `<th>${shop.esc(name)}</th>`).join('')
            + '</tr></thead><tbody>' + rows.map(row => '<tr>' + Object.values(row).map(value => `<td>${value === null ? '<span class="text-secondary">null</span>' : shop.esc(value)}</td>`).join('') + '</tr>').join('') + '</tbody></table>';
    };

    // One after the other: two ticks at once would write the file twice.
    let writing = Promise.resolve();
    boxes.forEach(box => box.onchange = () => {
        const columns = boxes.filter(box => box.checked).map(box => box.value);
        writing = writing.then(() => step('write', { columns }));
    });
    document.querySelectorAll('[data-step]').forEach(button => button.onclick = () => step(button.dataset.step, {}, button));
})();
</script>
@endsection
