<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $code ?></title>
    <script>document.documentElement.dataset.bsTheme = localStorage.getItem('zf-theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');</script>
    <link rel="stylesheet" href="<?= asset('/assets/css/style.css') ?>">
</head>

<body>
    @yield('body')
</body>

</html>
