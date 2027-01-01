<?php

use zFramework\Core\Facades\Lang;

$layout_path = '/' . trim((string) parse_url(uri(), PHP_URL_PATH), '/');
$layout_menu = array_merge([
    ['route' => '/', 'title' => _l('lang.home-page')],
    ['route' => route('examples'), 'title' => _l('lang.examples')],
], array_values($GLOBALS['menu'] ?? []));
$layout_active = function (string $url) use ($layout_path): bool {
    $url = '/' . trim((string) parse_url($url, PHP_URL_PATH), '/');
    return $url === $layout_path || ($url !== '/' && str_starts_with($layout_path, "$url/"));
};
?>
<!DOCTYPE html>
<html lang="<?= Lang::$locale ?>" data-bs-theme="light">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>zFramework</title>
    <script>
        // Before anything is drawn, or a dark page flashes white first.
        document.documentElement.dataset.bsTheme = localStorage.getItem('zf-theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    </script>

    <link rel="stylesheet" href="https://pro.fontawesome.com/releases/v5.15.4/css/all.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" />
    <link rel="stylesheet" href="<?= asset('/assets/libs/notify/style.css') ?>" />
    <link rel="stylesheet" href="<?= asset('/assets/css/style.css') ?>" />
    @yield('header')
</head>

<body>
    <header class="zf-top">
        <div class="zf-wrap">
            <a href="/" class="zf-logo"><img src="/assets/images/zframework-transparent.png" alt="zFramework"></a>
            <nav class="zf-nav">
                <?php foreach ($layout_menu as $layout_item) : $layout_module = $layout_item['module'] ?? null; $layout_here = $layout_active($layout_item['route']) ?>
                    <a href="<?= $layout_item['route'] ?>" class="<?= ($layout_here ? 'active ' : null) . ($layout_module ? 'module' : null) ?>" <?= $layout_here ? 'aria-current="page"' : null ?> <?php if ($layout_module) : ?>data-toggle="tooltip" data-bs-placement="bottom" title="<?= _l('lang.from-module') . " modules/$layout_module" ?>"<?php endif ?>><?= $layout_item['title'] ?></a>
                <?php endforeach ?>
            </nav>
            <div class="zf-tools">
                <div id="auth-content"></div>
                <div class="dropdown">
                    <button class="btn btn-sm border dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= _l('lang.languages') ?>"><?= strtoupper(Lang::currentLocale()) ?></button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        @foreach($lang_list as $lang)
                        <li>
                            <a class="dropdown-item {{ Lang::currentLocale() == $lang ? 'active' : null }}" href="{{ route('language', ['lang' => $lang]) }}">{{ config("languages.$lang") }}</a>
                        </li>
                        @endforeach
                    </ul>
                </div>
                <button class="btn btn-sm border" type="button" id="theme-toggle" aria-label="<?= _l('lang.theme') ?>" title="<?= _l('lang.theme') ?>"><i class="fas fa-adjust"></i></button>
            </div>
        </div>
    </header>

    <main class="zf-wrap zf-main">
        @yield('body')
    </main>

    <footer class="zf-foot">
        <div class="zf-wrap">
            <div>
                <a href="https://github.com/mustafaomereser/zFramework/blob/main/README.md" target="_blank">Docs</a>
                <a href="https://github.com/mustafaomereser/zFramework" target="_blank">GitHub</a>
                <a href="/api/v1">API</a>
            </div>
            <div>zFramework {{ FRAMEWORK_VERSION }} · PHP {{ PHP_VERSION }} · App {{ config('app.version') }}</div>
        </div>
    </footer>

    <div id="load-modals"></div>

    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?= asset('/assets/js/main.js') ?>"></script>
    <script src="<?= asset('/assets/libs/notify/script.js') ?>"></script>
    <script>
        document.getElementById('theme-toggle').onclick = () => {
            const html = document.documentElement;
            localStorage.setItem('zf-theme', html.dataset.bsTheme = html.dataset.bsTheme === 'dark' ? 'light' : 'dark');
        };
        $.showAlerts(<?= json_encode(\zFramework\Core\Facades\Alerts::get()) ?>);
    </script>
    @yield('footer')
</body>

</html>
