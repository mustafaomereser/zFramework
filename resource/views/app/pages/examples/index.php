@extends('app.main')
@section('body')
<div class="zf-head">
    <div>
        <h1>Examples</h1>
        <p>Each one runs here and shows the code that runs it.</p>
    </div>
</div>

<div class="row g-4">
    <?php foreach ([
        ['pusher.examples', 'fad fa-broadcast-tower', 'Pusher Channels', 'Live chat, a ping everyone hears, a progress bar fed by the server, private and presence channels.', $pusher],
        ['push-notification.examples', 'fad fa-bell', 'Push notifications', 'Reach a visitor whose tab is closed: this browser, one user, a topic or everyone, from the page or the terminal.', $push],
    ] as [$route, $icon, $title, $text, $ready]) : ?>
        <div class="col-md-6">
            <a href="<?= route($route) ?>" class="card zf-card h-100">
                <div class="card-body d-flex flex-column">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="zf-icon"><i class="<?= $icon ?>"></i></div>
                        <span class="zf-state <?= $ready ? 'ok' : 'warn' ?>"><?= $ready ? 'Ready' : 'Needs keys' ?></span>
                    </div>
                    <h2 class="card-title"><?= $title ?></h2>
                    <p class="flex-fill"><?= $text ?></p>
                    <span class="zf-go">Open</span>
                </div>
            </a>
        </div>
    <?php endforeach ?>
</div>

<p class="text-secondary mt-4 mb-0" style="font-size: 14px">Don't want them? Delete <code>App/Controllers/ExamplesController.php</code>, <code>resource/views/app/pages/examples/</code> and the <code>/demo</code> routes.</p>
@endsection
