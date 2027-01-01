@extends('app.main')
@section('body')
<div class="zf-head">
    <div>
        <h1>Examples</h1>
        <p>Each one runs here and shows the code that runs it.</p>
    </div>
</div>

<?php
$groups = [
    ['A small shop, and five of its days', [
        ['examples.slow-query', 'fad fa-tachometer-alt-slowest', 'The search got slow', '200,000 orders, one slow search. The framework names the line and the index that is missing; add it and search again.', $debug, 'Needs debug'],
        ['examples.table', 'fad fa-table', 'The table has to change', 'Products need a stock column. Change one file, look at the difference, apply it. What holds data is not dropped unasked.', $debug, 'Needs debug'],
        ['examples.order', 'fad fa-stream', 'What one order did', 'Queries, log lines, the mail after the response and the queued job of one request, on one timeline, under one id.', $debug, 'Needs debug'],
        ['examples.invoices', 'fad fa-file-invoice', 'Thirty invoices, live', 'A long job that shows each result as it is ready. No websocket, no polling; stop it halfway and the server stops too.', $debug, 'Needs debug'],
        ['examples.coupon', 'fad fa-shield-alt', 'Somebody guesses coupons', 'One line on the route: five tries, then a pause. See what the sixth one gets.', $debug, 'Needs debug'],
    ]],
    ['Reaching the visitor', [
        ['pusher.examples', 'fad fa-broadcast-tower', 'Pusher Channels', 'Live chat, a ping everyone hears, a progress bar fed by the server, private and presence channels.', $pusher, 'Needs keys'],
        ['push-notification.examples', 'fad fa-bell', 'Push notifications', 'Reach a visitor whose tab is closed: this browser, one user, a topic or everyone, from the page or the terminal.', $push, 'Needs keys'],
    ]],
];
?>
<?php foreach ($groups as [$heading, $cards]) : ?>
    <h2 class="h6 text-secondary mb-3"><?= $heading ?></h2>
    <div class="row g-4 mb-5">
        <?php foreach ($cards as [$route, $icon, $title, $text, $ready, $needs]) : ?>
            <div class="col-md-6 col-lg-4">
                <a href="<?= route($route) ?>" class="card zf-card h-100">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="zf-icon"><i class="<?= $icon ?>"></i></div>
                            <?php if (!$ready) : ?><span class="zf-state warn"><?= $needs ?></span><?php endif ?>
                        </div>
                        <h3 class="card-title"><?= $title ?></h3>
                        <p class="flex-fill"><?= $text ?></p>
                        <span class="zf-go">Open</span>
                    </div>
                </a>
            </div>
        <?php endforeach ?>
    </div>
<?php endforeach ?>

<div class="zf-note mb-0" style="border-left-color: var(--zf-line)">
    <b>Done with them?</b> Delete the <code>modules/Examples</code> directory; pages, routes and migrations go with it.
    <?php if ($debug) : ?>
        The shop also made two tables, <code>demo_orders</code> and <code>demo_products</code>: remove those first.
        <div class="mt-3"><button class="btn btn-sm border" id="clean" type="button">Remove what they made</button></div>
    <?php endif ?>
</div>
@endsection

@section('footer')
@include('Examples.views.shop')
<script>
    document.getElementById('clean')?.addEventListener('click', async e => {
        const button = e.target;
        if ((await shop.post('<?= route('examples.clean') ?>', {}, button)).status) button.replaceWith('Removed. The directory can go.');
    });
</script>
@endsection
