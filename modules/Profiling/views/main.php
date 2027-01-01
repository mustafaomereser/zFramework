<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Profiler</title>
    <script>document.documentElement.dataset.theme = localStorage.getItem('zf-tool-theme') || 'dark';</script>
    @include('Profiling.views.style')
</head>

<body>
    <header class="top">
        <b class="brand"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M2 11h3l2-6 4 11 3-8 1.5 3H18" /></svg>Profiler</b>
        <nav aria-label="Profiler">
            <a href="<?= route('profiling.index') ?>" <?= $tab === 'requests' ? 'aria-current="page"' : '' ?>>Requests</a>
            <a href="<?= route('profiling.queries') ?>" <?= $tab === 'queries' ? 'aria-current="page"' : '' ?>>Queries</a>
            <a href="<?= route('profiling.replay') ?>" <?= $tab === 'replay' ? 'aria-current="page"' : '' ?>>Replay</a>
        </nav>
        <button type="button" class="ghost" id="theme" aria-label="Light or dark">◐</button>
    </header>

    <main>
        @yield('body')
    </main>

    <script>
        document.getElementById('theme').onclick = () => {
            const root = document.documentElement;
            root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
            localStorage.setItem('zf-tool-theme', root.dataset.theme);
        };
        /* one explanation open at a time; a click elsewhere or Esc closes it */
        const closeTips = but => document.querySelectorAll('.tip[open]').forEach(tip => tip === but || tip.removeAttribute('open'));
        document.addEventListener('click', e => closeTips(e.target.closest('.tip')));
        document.addEventListener('keydown', e => e.key === 'Escape' && closeTips());
        document.querySelectorAll('[data-copy]').forEach(button => button.onclick = async () => {
            const code = button.previousElementSibling;
            try {
                await navigator.clipboard.writeText(code.textContent);
                button.textContent = 'Copied';
            } catch {
                getSelection().selectAllChildren(code);
                button.textContent = 'Press Ctrl+C';
            }
            setTimeout(() => button.textContent = 'Copy', 1600);
        });
    </script>
    @yield('script')
</body>

</html>
