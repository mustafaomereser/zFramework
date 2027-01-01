@extends('Profiling.views.main')
@section('body')
<?php if ($locked) : ?>
    <div class="panel start">
        <h2>Queries needs debug</h2>
        <p style="margin:0">It shows what is queried and from where, and it has no login.</p>
    </div>
<?php else : ?>
    <?php if ($records) : ?>
        <div class="facts">
            <div><span>Spent in queries</span><b><?= round(array_sum(array_column($summary, 'total_ms')), 1) ?> <small>ms</small></b></div>
            <div><span>Analysed</span><b><?= $records ?> <small><?= $records >= $limit ? 'newest' : 'in ' . count($summary) . ' shape' . (count($summary) === 1 ? '' : 's') ?></small></b></div>
            <div><span>Worth a look</span><b class="<?= count($suggestions) + count($repeated) ? 'warn' : 'good' ?>"><?= count($suggestions) + count($repeated) ?></b></div>
            <div><span>Analyzer</span><b class="url <?= $analyzing ? 'good' : 'warn' ?>"><?= $analyzing ? 'on' : 'off' ?></b></div>
            <form method="POST" action="<?= route('profiling.queries.clear') ?>" class="end"><?= csrf() ?><button type="submit">Clear records</button></form>
        </div>
    <?php endif ?>

    <?php if ($error) : ?>
        <div class="note"><b>Could not read the store:</b> <?= e($error) ?>. With queryStore <b>table</b>, run <code>php terminal db migrate</code> first.</div>
    <?php endif ?>
    <?php if ($full) : ?>
        <div class="note"><b>Full.</b> The store holds <?= $keep ?> requests (<code>profiling.keep</code>), so new ones are not being recorded. Clear it to continue.</div>
    <?php endif ?>

    <?php if (!$analyzing) : ?>
        <div class="panel start">
            <h2><?= $records ? 'The analyzer is off' : 'Nothing recorded yet' ?></h2>
            <p><?= $records ? 'What is below was recorded while it was on.' : 'Turn the analyzer on, open a few pages, come back.' ?> In <code>config/framework.php</code>, under <code>profiling</code>:</p>
            <div class="copy"><code>'queryAnalyze' => true,</code><button type="button" data-copy>Copy</button></div>
        </div>
    <?php else : ?>
        <?php if (!$records) : ?>
            <div class="panel start"><h2>The analyzer is on</h2><p style="margin-bottom:0">Open a few pages of the application, then come back here.</p></div>
        <?php endif ?>
        <div class="note">Every analysed query runs twice while the analyzer is on, so the times on the Requests tab are higher than real ones. Query times here are the query's own.</div>
    <?php endif ?>

    <?php if (count($applied)) : ?>
        <section class="panel">
            <header><h2>Done just now</h2></header>
            <div class="scroll">
                <table>
                    <?php foreach ($applied as $result) : ?>
                        <tr>
                            <td class="<?= $result['ok'] ? 'good' : 'bad' ?>"><?= $result['ok'] ? 'done' : 'failed' ?></td>
                            <td><code><?= e($result['statement']) ?></code></td>
                            <td class="muted"><?= e($result['message']) ?></td>
                        </tr>
                    <?php endforeach ?>
                </table>
            </div>
        </section>
    <?php endif ?>

    <?php if (count($summary)) : ?>
        <section class="panel">
            <header>
                <h2>Missing indexes</h2>
                <details class="tip">
                    <summary aria-label="Before adding one">?</summary>
                    <div>Advice to weigh: an index costs every write to the table, and building one on a big table takes time and can lock it. Clear and measure again afterwards. Covering indexes start unticked.</div>
                </details>
                <span class="end muted">
                    <?php if ($small) : ?>
                        <a href="<?= route('profiling.queries') ?>">hide small tables</a>
                    <?php elseif ($hidden > 0) : ?>
                        <?= $hidden ?> for tables under 5000 rows hidden, <a href="<?= route('profiling.queries') ?>?small=1">show</a>
                    <?php endif ?>
                </span>
            </header>
            <?php if (count($suggestions)) : ?>
                <form method="POST" action="<?= route('profiling.queries.apply') ?>">
                    <?= csrf() ?>
                    <div class="scroll">
                        <table>
                            <thead><tr><th></th><th>Statement</th><th class="n">Queries helped</th><th class="n">Runs</th><th class="n">They cost</th></tr></thead>
                            <?php foreach ($suggestions as $suggestion) : ?>
                                <tr>
                                    <td style="width:1%"><input type="checkbox" aria-label="Pick this index" name="statements[]" value="<?= e($suggestion['statement']) ?>" <?= str_starts_with($suggestion['name'], 'idx_cover_') ? '' : 'checked' ?>></td>
                                    <td><code><?= e($suggestion['statement']) ?></code></td>
                                    <td class="n muted"><?= $suggestion['queries'] ?></td>
                                    <td class="n muted"><?= $suggestion['runs'] ?></td>
                                    <td class="n"><b><?= $suggestion['total_ms'] ?></b> ms</td>
                                </tr>
                            <?php endforeach ?>
                        </table>
                    </div>
                    <div class="pad apply">
                        <div><button type="submit" class="main" name="how" value="migration">Write to migration</button><span class="muted">Permanent. <code>php terminal db migrate</code> creates it.</span></div>
                        <div><button type="submit" name="how" value="now">Run now</button><span class="muted">Created here and now. The table's next db migrate drops it unless it is in the migration too.</span></div>
                    </div>
                </form>
            <?php else : ?>
                <p class="pad muted">None.</p>
            <?php endif ?>
        </section>

        <?php if (count($repeated)) : ?>
            <section class="panel">
                <header>
                    <h2>Repeated in one request</h2>
                    <details class="tip">
                        <summary aria-label="What to do about it">?</summary>
                        <div>
                            The same query from the same line, in the request that ran it most: a query in a loop. <b>Different</b> counts them without the ones that asked the very same thing.
                            When it is 1, ask once before the loop. Otherwise a relation can come with the list, <code>with()</code>, and a hand-written query can become one <code>whereIn()</code>. Both read before the loop: not for a loop that changes what it reads.
                        </div>
                    </details>
                </header>
                <div class="scroll">
                    <table>
                        <thead><tr><th>Line</th><th>Query</th><th class="n">Times</th><th class="n">Different</th><th class="n">Together</th></tr></thead>
                        <?php foreach ($repeated as $loop) : ?>
                            <tr>
                                <td class="url"><?= e($loop['source']) ?><br><span class="faint"><?= e($loop['url']) ?></span></td>
                                <td><code><?= e($loop['query']) ?></code></td>
                                <td class="n warn"><b><?= $loop['times'] ?>×</b></td>
                                <td class="n muted"><?= $loop['distinct'] ?></td>
                                <td class="n"><b><?= $loop['total_ms'] ?></b> ms</td>
                            </tr>
                        <?php endforeach ?>
                    </table>
                </div>
            </section>
        <?php endif ?>

        <section class="panel">
            <header>
                <h2>All queries</h2>
                <details class="tip">
                    <summary aria-label="How they are counted">?</summary>
                    <div>Grouped by shape: values, placeholder names and the length of an IN list do not count. Most total time first. Times in ms; <b>read</b> and <b>returned</b> are rows per run, marked when ten times what came back. The statement is shown without the values it ran with. Open a row for its tables, indexes and callers.</div>
                </details>
                <span class="end muted">store: <?= e($store) ?></span>
            </header>
            <div class="scroll">
                <table>
                    <thead><tr><th>Query</th><th class="n">Total</th><th class="n">Runs</th><th class="n">Average</th><th class="n">Worst</th><th class="n">Read</th><th class="n">Returned</th><th>Found by</th></tr></thead>
                    <?php foreach ($summary as $query) : ?>
                        <tr>
                            <td class="q">
                                <details>
                                    <summary><code><?= e($query['query']) ?></code></summary>
                                    <dl>
                                        <dt>Tables</dt><dd><?= e(implode(', ', $query['tables'])) ?: '-' ?></dd>
                                        <dt>Indexes</dt><dd><?= e(implode(', ', $query['indexes'])) ?: 'none' ?></dd>
                                        <dt>Warnings</dt><dd><?= e(implode(', ', $query['warnings'])) ?: '-' ?></dd>
                                        <dt>Suggestions</dt><dd><?php foreach ($query['suggestions'] as $statement) : ?><code><?= e($statement) ?></code><br><?php endforeach ?><?= count($query['suggestions']) ? '' : '-' ?></dd>
                                        <dt>Called from</dt><dd><?php foreach ($query['urls'] as $url => $count) : ?><code><?= e($url) ?></code> <span class="faint">×<?= $count ?></span><br><?php endforeach ?></dd>
                                    </dl>
                                </details>
                            </td>
                            <td class="n"><b><?= $query['total_ms'] ?></b></td>
                            <td class="n muted"><?= $query['runs'] ?></td>
                            <td class="n muted"><?= $query['avg_ms'] ?></td>
                            <td class="n muted"><?= $query['worst_ms'] ?></td>
                            <td class="n <?= $query['returned'] !== null && $query['scanned'] > max($query['returned'], 1) * 10 ? 'warn' : 'muted' ?>"><?= $query['scanned'] ?></td>
                            <td class="n muted"><?= $query['returned'] ?? '-' ?></td>
                            <td class="<?= $query['full_scan'] && !$query['small'] ? 'warn' : 'muted' ?>" style="white-space:nowrap"><?= $query['full_scan'] ? 'full scan' : 'index' ?></td>
                        </tr>
                    <?php endforeach ?>
                </table>
            </div>
        </section>
    <?php endif ?>
    <style>
        .apply { display: grid; gap: 8px; border-top: 1px solid var(--line) }
        .apply div { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px }
        .apply button { min-width: 160px }
        .q { min-width: 320px } .q summary { cursor: pointer }
        .q summary code { display: -webkit-inline-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; vertical-align: top; max-width: calc(100% - 20px); overflow-wrap: anywhere }
        .q [open] summary code { -webkit-line-clamp: none }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; margin: 10px 0 4px } dt { color: var(--muted) } dd { margin: 0; overflow-wrap: anywhere }
    </style>
<?php endif ?>
@endsection
