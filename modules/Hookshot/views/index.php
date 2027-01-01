<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Hookshot</title>
    <script>document.documentElement.dataset.theme = localStorage.getItem('zf-tool-theme') || 'dark';</script>
    <link rel="stylesheet" href="<?= route('hookshot.asset', ['asset' => 'hookshot-css']) ?>">
</head>

<body data-pane="routes">
<?php
$list = function (array $folder) use (&$list) {
    foreach ($folder['folders'] as $inner) : ?>
        <div class="folder" data-path="<?= e($inner['path']) ?>">
            <button type="button" class="folder-head" aria-expanded="true"><i class="chev"></i><span><?= e($inner['path']) ?></span><small><?= $inner['count'] ?></small></button>
            <div class="folder-body"><?php $list($inner) ?></div>
        </div>
    <?php endforeach;
    foreach ($folder['routes'] as $route) :
        $shared = $folder['path'] !== '' && str_starts_with($route['url'], $folder['path']) ? $folder['path'] : ''; ?>
        <div class="route" data-method="<?= e($route['method']) ?>" data-search="<?= e(strtolower($route['url'] . ' ' . $route['name'])) ?>">
            <button type="button" class="pick testRouteBtn" title="<?= e($route['url']) ?>" data-method="<?= $route['spoofed'] ? 'POST' : e($route['method']) ?>" data-real-method="<?= e($route['method']) ?>" data-needs-method-field="<?= (int) $route['spoofed'] ?>" data-csrf="<?= (int) $route['csrf'] ?>" data-url="<?= e($route['url']) ?>">
                <b class="m <?= e(strtolower($route['method'])) ?>"><?= e($route['method'] === 'DELETE' ? 'DEL' : $route['method']) ?></b>
                <span class="path"><?php if ($shared !== '') : ?><i><?= e($shared) ?></i><?php endif ?><?= e(substr($route['url'], strlen($shared))) ?></span>
            </button>
            <button type="button" class="more" aria-expanded="false" aria-label="About this route">⋯</button>
            <dl hidden>
                <dt>Name</dt><dd><?= e($route['name']) ?></dd>
                <dt>CSRF token</dt><dd><?= $route['csrf'] ? 'needed, added for you' : 'not needed' ?></dd>
                <?php if ($route['spoofed']) : ?><dt>Sent as</dt><dd>POST with _method=<?= e($route['method']) ?></dd><?php endif ?>
                <dt>Middlewares</dt><dd><?= $route['middlewares'] ? implode('<br>', array_map('e', $route['middlewares'])) : 'none' ?></dd>
                <dt></dt><dd><button type="button" class="link" data-url-copy="<?= e($route['url']) ?>">Copy address</button></dd>
            </dl>
        </div>
    <?php endforeach;
};
?>
    <header class="top">
        <b class="brand"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M13 2v10a4.5 4.5 0 0 1-9 0l3.5 2.5M10.5 2h5" /></svg>Hookshot</b>
        <nav class="panes" aria-label="Show">
            <button type="button" data-pane="routes">Routes</button>
            <button type="button" data-pane="request">Request</button>
            <button type="button" data-pane="response">Response</button>
        </nav>
        <div class="end">
            <button type="button" data-side="env" aria-expanded="false"><i class="dot"></i><span id="envName"></span></button>
            <button type="button" data-side="history" aria-expanded="false">History</button>
            <button type="button" class="ghost" id="theme" aria-label="Light or dark">◐</button>
        </div>
    </header>

    <div class="work">
        <aside class="routes" aria-label="Routes">
            <div class="find">
                <input type="search" id="raSearch" placeholder="Find a route" aria-label="Find a route" spellcheck="false" autocomplete="off">
                <kbd>/</kbd>
                <div class="methods" role="group" aria-label="Method">
                    <?php foreach (['ALL', 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'ANY'] as $method) : ?><button type="button" class="ra-filter-btn m <?= strtolower($method) ?>" data-method="<?= $method ?>" aria-pressed="<?= $method === 'ALL' ? 'true' : 'false' ?>"><?= $method === 'DELETE' ? 'DEL' : $method ?></button><?php endforeach ?>
                </div>
                <p><span id="raVisibleCount"><?= $tree['count'] ?></span> of <?= $tree['count'] ?> routes <button type="button" class="link" id="raFold">Close all</button></p>
            </div>
            <div class="tree"><?php $list($tree) ?><p id="raEmpty" class="empty" hidden>No route matches.</p></div>
        </aside>

        <div class="tester" id="hookshot">
            <section class="request" aria-label="Request">
                <div class="address">
                    <select id="method" aria-label="Method" disabled>
                        <?php foreach (['ANY', 'GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) : ?><option><?= $method ?></option><?php endforeach ?>
                    </select>
                    <div id="urlWrapper"></div>
                    <input type="hidden" id="url">
                    <button type="button" id="sendBtn" class="main" title="Ctrl + Enter"><span>Send</span></button>
                </div>

                <div class="tabs" role="tablist">
                    <button type="button" role="tab" aria-selected="true" data-tab="paramsTab">Params <small id="paramsCount" hidden></small></button>
                    <button type="button" role="tab" aria-selected="false" data-tab="headersTab">Headers <small id="headersCount" hidden></small></button>
                    <button type="button" role="tab" aria-selected="false" data-tab="authTab">Auth <small id="authBadge" hidden></small></button>
                    <button type="button" role="tab" aria-selected="false" data-tab="bodyTab">Body <small id="bodyBadge" hidden></small></button>
                    <div class="via" role="radiogroup" aria-label="Send with">
                        <label title="A plain request"><input type="radio" name="request_type" value="fetch">fetch</label>
                        <label title="Says X-Requested-With: XMLHttpRequest, so the application answers as to ajax"><input type="radio" name="request_type" value="xmlhttprequest">ajax</label>
                    </div>
                </div>

                <div id="paramsTab" class="tab">
                    <div id="queryContainer"></div>
                    <button type="button" class="link js-add-kv" data-target="queryContainer" data-count="paramsCount">+ Parameter</button>
                </div>
                <div id="headersTab" class="tab" hidden>
                    <div id="headersContainer"></div>
                    <button type="button" class="link js-add-kv" data-target="headersContainer" data-count="headersCount">+ Header</button>
                </div>
                <div id="authTab" class="tab" hidden>
                    <label class="field"><span>Kind</span><select id="authType"><option value="">None</option><option value="basic">Basic</option><option value="bearer">Bearer token</option></select></label>
                    <div id="basicAuthFields" hidden>
                        <label class="field"><span>Username</span><input type="text" id="authUser" autocomplete="off"></label>
                        <label class="field"><span>Password</span><input type="password" id="authPass" autocomplete="new-password"></label>
                    </div>
                    <div id="bearerAuthField" hidden>
                        <label class="field"><span>Token</span><input type="text" id="authToken" autocomplete="off" placeholder="or {a_variable}"></label>
                    </div>
                </div>
                <div id="bodyTab" class="tab" hidden>
                    <p class="muted" id="noBody" hidden>A GET request carries no body.</p>
                    <div id="hasBody">
                        <label class="field"><span>Kind</span>
                            <select id="bodyType">
                                <option value="">None</option>
                                <option value="json">JSON</option>
                                <option value="form-data">Form, with files</option>
                                <option value="form-urlencoded">Form, url encoded</option>
                                <option value="raw">Plain text</option>
                                <option value="xml">XML</option>
                            </select>
                        </label>
                        <div id="bodyJson" class="body-section" hidden><textarea id="bodyJsonInput" rows="7" aria-label="JSON" spellcheck="false" placeholder='{"key": "value"}'></textarea></div>
                        <div id="bodyFormUrlencoded" class="body-section" hidden>
                            <div id="bodyUrlencodedContainer"></div>
                            <button type="button" class="link js-add-kv" data-target="bodyUrlencodedContainer">+ Field</button>
                        </div>
                        <div id="bodyFormData" class="body-section" hidden>
                            <div id="bodyFormDataContainer"></div>
                            <button type="button" class="link js-add-kv" data-target="bodyFormDataContainer">+ Field</button>
                            <button type="button" class="link js-add-file" data-target="bodyFormDataContainer">+ File</button>
                        </div>
                        <div id="bodyRaw" class="body-section" hidden><textarea id="bodyRawInput" rows="7" aria-label="Body" spellcheck="false"></textarea></div>
                    </div>
                </div>
            </section>

            <section class="response" aria-label="Response">
                <div class="bar" id="responseInfoBar" hidden>
                    <b id="statusBadge"></b><span id="responseTime"></span><span id="responseSize"></span>
                    <div class="tabs end" role="tablist">
                        <button type="button" role="tab" data-view="pretty" aria-selected="true">Preview</button>
                        <button type="button" role="tab" data-view="raw" aria-selected="false">Raw</button>
                        <button type="button" role="tab" data-view="headers" aria-selected="false">Headers</button>
                    </div>
                    <button type="button" id="copyBtn">Copy</button>
                    <button type="button" id="fullBtn" aria-pressed="false">Full</button>
                </div>
                <div class="answer" id="answer">
                    <div class="idle" id="idle">
                        <p><b>Pick a route, then send it.</b></p>
                        <p><kbd>Ctrl</kbd> <kbd>Enter</kbd> sends, <kbd>/</kbd> finds a route.</p>
                    </div>
                    <iframe id="htmlFrame" title="The page that came back" hidden></iframe>
                    <pre id="jsonOutput" tabindex="0" hidden></pre>
                </div>
            </section>

            <aside class="side" id="side" hidden>
                <section data-of="env" aria-label="Variables">
                    <header><h2>Variables</h2><button type="button" class="ghost js-close-side" aria-label="Close">✕</button></header>
                    <p class="muted">Write <code>{name}</code> in any field: address, parameters, headers, auth, body. Or drag the braces there.</p>
                    <div class="envs"><div id="envTabs"></div><button type="button" class="link js-add-env">+ Set</button></div>
                    <p class="muted small">Double click a set to rename it, right click to delete it.</p>
                    <div id="envVarsContainer"></div>
                    <button type="button" class="link js-add-env-var">+ Variable</button>
                    <h3>Always there</h3>
                    <div id="envConstants"></div>
                </section>
                <section data-of="history" aria-label="History">
                    <header><h2>History</h2><button type="button" class="link js-clear-history">Clear</button><button type="button" class="ghost js-close-side" aria-label="Close">✕</button></header>
                    <ul id="historyList"></ul>
                </section>
            </aside>
        </div>
    </div>

    <script>
        window._hsConstants = <?= json_encode(['csrf' => zFramework\Core\Csrf::get(), 'server' => host()], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
    </script>
    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="<?= route('hookshot.asset', ['asset' => 'hookshot-js']) ?>"></script>
</body>

</html>
