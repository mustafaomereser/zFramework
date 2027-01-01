@extends('Profiling.views.main')
@section('body')
<?php
$names = ['boot' => 'Boot', 'framework' => 'Framework', 'controller' => 'Controller', 'view' => 'View'];
$ms    = fn($value) => number_format((float) $value, $value < 10 ? 2 : ($value < 1000 ? 1 : 0));
$stack = function (array $record) use ($names) {
    $html = '';
    foreach (\modules\Profiling\Recorder::parts($record) as $part => $time) if ($time > 0) $html .= '<i class="' . $part . '" style="flex:' . $time . '" title="' . "$names[$part] $time ms" . '"></i>';

    return '<div class="stack">' . $html . '</div>';
};
?>
<?php if ($total) : ?>
    <div class="facts">
        <div><span>Median request</span><b><?= $ms($median) ?> <small>ms</small></b></div>
        <div><span>Recorded</span><b><?= $total ?> <small>of <?= $keep ?></small></b></div>
        <div><span>Slowest page</span><b class="url"><?= e($summary[0]['url']) ?></b></div>
        <div><span>Recording</span><b class="url <?= $enabled ? 'good' : 'warn' ?>"><?= !$enabled ? 'off' : ($rate >= 1 ? 'every request' : 'one in ' . round(1 / max((float) $rate, 0.0001))) ?></b></div>
        <form method="POST" action="<?= route('profiling.clear') ?>" class="end"><?= csrf() ?><button type="submit">Clear records</button></form>
    </div>
<?php endif ?>

<?php if (!$enabled) : ?>
    <div class="panel start">
        <h2><?= $total ? 'Recording is off' : 'Nothing recorded yet' ?></h2>
        <p><?= $total ? 'What is below was recorded while it was on.' : 'Turn recording on, open a few pages, come back.' ?> In <code>config/framework.php</code>, under <code>profiling</code>:</p>
        <div class="copy"><code>'enabled' => true,</code><button type="button" data-copy>Copy</button></div>
        <?php if ($debug) : ?><p style="margin:12px 0 0">One request at a time needs no switch: <a href="<?= route('profiling.replay') ?>">Replay</a> runs it and shows where the time goes.</p><?php endif ?>
    </div>
<?php elseif (!$total) : ?>
    <div class="panel start">
        <h2>Recording</h2>
        <p style="margin-bottom:0">Open a few pages of the application, then come back here.</p>
    </div>
<?php endif ?>

<?php if ($enabled && $total >= $keep && $keep > 0) : ?>
    <div class="note"><b>Full.</b> <?= $keep ?> records are kept (<code>profiling.keep</code>) and new ones are not written. Clear them to go on.</div>
<?php endif ?>
<?php if ($analyzing) : ?>
    <div class="note"><b>The query analyzer is on.</b> Every analysed query runs twice, so these times are higher than real ones. Records made that way say <b>analyzer</b>.</div>
<?php endif ?>

<?php if ($total) : ?>
    <section class="panel">
        <header>
            <h2>Pages</h2>
            <details class="tip">
                <summary aria-label="What the numbers mean">?</summary>
                <div><b>Median</b>, not average: one request that waited on a busy disk drags a mean somewhere no request actually went. <b>Best</b> is closest to what the work costs; the gap to <b>worst</b> is how much the machine is interfering. The bar is how the request in the middle divided its time; every bar is a whole request, whatever it took.</div>
            </details>
            <div class="legend end">
                <?php foreach ($names as $part => $name) : ?><span><i class="<?= $part ?>"></i><?= $name ?></span><?php endforeach ?>
                <details class="tip">
                    <summary aria-label="What the parts are">?</summary>
                    <div style="left:auto;right:0">
                        <b>Boot</b> is everything before the route was matched: bootstrap, route table, providers, modules, global middlewares.<br>
                        <b>Framework</b> is its own share after that: matching, the route's middlewares, sending the response.<br>
                        <b>Controller</b> is your code and its queries, without the view.<br>
                        <b>View</b> is rendering the template.
                    </div>
                </details>
            </div>
        </header>
        <div class="scroll">
            <table>
                <thead><tr><th>Page</th><th style="width:30%">Where the time goes</th><th class="n">Median</th><th class="n">Best</th><th class="n">Worst</th><th class="n">Runs</th><th class="n">Memory</th><th class="n">Files</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($summary as $row) : ?>
                        <tr>
                            <td class="url"><?= e($row['url']) ?></td>
                            <td><?= $stack($row['median']) ?></td>
                            <td class="n"><b><?= $ms($row['median_ms']) ?></b> ms</td>
                            <td class="n muted"><?= $ms($row['best_ms']) ?></td>
                            <td class="n <?= $row['worst_ms'] > $row['best_ms'] * 3 ? 'warn' : 'muted' ?>"><?= $ms($row['worst_ms']) ?></td>
                            <td class="n muted"><?= $row['runs'] ?></td>
                            <td class="n muted"><?= $row['memory_mb'] ?> MB</td>
                            <td class="n muted"><?= $row['files'] ?></td>
                            <td class="n"><?php if ($debug) : ?><a class="go" href="<?= route('profiling.replay') ?>?record=<?= urlencode($row['median']['file']) ?>">▶ Replay</a><?php endif ?></td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <header><h2>Latest requests</h2></header>
        <div class="scroll">
            <table>
                <thead><tr><th>When</th><th>Request</th><th style="width:22%">Where the time goes</th><th class="n">Total</th><th class="n">Boot</th><th class="n">Controller</th><th class="n">View</th><th class="n">Status</th><th>Ran with</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($recent as $row) : ?>
                        <tr>
                            <td class="muted n" style="text-align:left"><?= $row['at'] ?></td>
                            <td class="url"><span class="faint"><?= e($row['method'] ?? '') ?></span> <?= e($row['url']) ?></td>
                            <td><?= $stack($row) ?></td>
                            <td class="n"><b><?= $ms($row['total_ms']) ?></b> ms</td>
                            <td class="n muted"><?= $ms($row['boot_ms']) ?></td>
                            <td class="n muted"><?= ($row['controller_ms'] ?? 0) > 0 ? $ms($row['controller_ms']) : '-' ?></td>
                            <td class="n muted"><?= ($row['view_ms'] ?? 0) > 0 ? $ms($row['view_ms']) : '-' ?></td>
                            <td class="n <?= ($row['status'] ?? 200) >= 400 ? 'bad' : 'muted' ?>"><?= $row['status'] ?? '-' ?></td>
                            <td class="muted" style="white-space:nowrap"><?= ($row['opcache'] ?? false) ? 'opcache' : '<span class="warn">no opcache</span>' ?><?= ($row['apcu'] ?? false) ? ', apcu' : '' ?><?= ($row['analyzer'] ?? false) ? ', <span class="warn">analyzer</span>' : '' ?></td>
                            <td class="n"><?php if ($debug) : ?><a class="go" href="<?= route('profiling.replay') ?>?record=<?= urlencode($row['file']) ?>">▶ Replay</a><?php endif ?></td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif ?>
@endsection
