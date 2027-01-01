/* ── the page around the tester ── */
$(function () {
    const root = document.documentElement;
    const LAYOUT_KEY = 'hookshotClosedFolders';

    $('#theme').on('click', () => {
        root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
        localStorage.setItem('zf-tool-theme', root.dataset.theme);
    });

    // On a phone one of the three is on screen at a time.
    $('.panes button').on('click', function () {
        showPane(this.dataset.pane);
    });

    // Variables and history share the side; the same button again closes it.
    $('[data-side]').on('click', function () {
        const open = $(this).attr('aria-expanded') === 'true';
        openSide(open ? null : this.dataset.side);
    });
    $('.js-close-side').on('click', () => openSide(null));

    function openSide(name) {
        $('[data-side]').each((_, button) => $(button).attr('aria-expanded', button.dataset.side === name));
        $('#side').prop('hidden', !name).children().each((_, section) => $(section).prop('hidden', section.dataset.of !== name));
    }

    /* ── route list ── */
    const $routes = $('.route'), $folders = $('.folder');
    let method = 'ALL';
    let closed = JSON.parse(localStorage.getItem(LAYOUT_KEY) || '[]');

    function fold($folder, open) {
        $folder.children('.folder-head').attr('aria-expanded', open);
        $folder.children('.folder-body').prop('hidden', !open);
    }
    function foldLabel() {
        $('#raFold').text(closed.length < $folders.length ? 'Close all' : 'Open all');
    }
    function remember() {
        closed = $folders.filter((_, el) => $(el).children('.folder-head').attr('aria-expanded') === 'false').map((_, el) => el.dataset.path).get();
        localStorage.setItem(LAYOUT_KEY, JSON.stringify(closed));
        foldLabel();
    }
    $folders.each((_, el) => fold($(el), !closed.includes(el.dataset.path)));
    $('#raFold').prop('hidden', !$folders.length);
    foldLabel();

    $('.folder-head').on('click', function () {
        fold($(this).parent(), $(this).attr('aria-expanded') === 'false');
        remember();
    });
    $('#raFold').on('click', () => {
        const open = closed.length >= $folders.length;
        $folders.each((_, el) => fold($(el), open));
        remember();
    });

    $('.more').on('click', function () {
        const open = $(this).attr('aria-expanded') === 'true';
        $(this).attr('aria-expanded', !open).siblings('dl').prop('hidden', open);
    });
    $('[data-url-copy]').on('click', function () {
        copyText(this.dataset.urlCopy, this);
    });

    function filter() {
        const q = $('#raSearch').val().toLowerCase().trim(), searching = q !== '' || method !== 'ALL';
        let visible = 0;
        $routes.each(function () {
            const fits = (method === 'ALL' || this.dataset.method === method) && this.dataset.search.includes(q);
            this.hidden = !fits;
            visible += fits;
        });
        // A folder with a match opens for as long as the search lasts.
        $folders.each(function () {
            this.hidden = !$(this).find('.route').filter((_, route) => !route.hidden).length;
            fold($(this), searching || !closed.includes(this.dataset.path));
        });
        $('#raVisibleCount').text(visible);
        $('#raEmpty').prop('hidden', visible > 0);
    }
    $('#raSearch').on('input', filter).on('keydown', function (e) {
        if (e.key === 'Escape') $(this).val('').trigger('input');
        if (e.key === 'Enter') $routes.filter((_, route) => !route.hidden).first().find('.pick').trigger('click');
    });
    $('.ra-filter-btn').on('click', function () {
        method = this.dataset.method;
        $('.ra-filter-btn').each((_, button) => $(button).attr('aria-pressed', button === this));
        filter();
    });
    $(document).on('keydown', e => {
        if (e.key === 'Escape') openSide(null);
        if (e.key !== '/' || e.ctrlKey || e.metaKey || $(e.target).is('input, textarea, select')) return;
        e.preventDefault();
        showPane('routes');
        $('#raSearch').trigger('focus').trigger('select');
    });
});

function showPane(name) {
    document.body.dataset.pane = name;
}

function copyText(text, button) {
    const label = button.textContent;
    const done = () => {
        button.textContent = 'Copied';
        setTimeout(() => button.textContent = label, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text).then(done);

    const $area = $('<textarea>').css({ position: 'fixed', top: 0, left: 0, opacity: 0 }).val(text).appendTo('body');
    $area[0].select();
    if (document.execCommand('copy')) done();
    $area.remove();
}

/* ── the tester ── */
function createEndPointTester(parent) {
    $(function () {
        const $in = $(parent), $$ = selector => $in.find(selector);

        const HISTORY_KEY = 'hookshotHistory', HISTORY_LIMIT = 50;
        const REQUEST_TYPE_KEY = 'hookshotRequestType';
        const ENV_KEY = 'hookshotEnvironments';
        const ENV_ACTIVE = 'hookshotActiveEnv';

        let rawUrlTemplate = '';
        let paramValues = {};
        let mustMethod = 'GET'; // what really goes out; a form has no PUT, PATCH or DELETE
        let lastRawResponse = '', lastHeaders = '', lastParsedJSON = null, isHtmlResponse = false;
        let currentView = 'pretty';

        let environments = JSON.parse(localStorage.getItem(ENV_KEY) || 'null') || { 'Default': {} };
        let activeEnv = localStorage.getItem(ENV_ACTIVE) || 'Default';
        if (!environments[activeEnv]) activeEnv = Object.keys(environments)[0];

        const escHtml = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

        /* ── variables ── */
        function getActiveVars() {
            const flat = { ...(window._hsConstants || {}) };
            $.each(environments[activeEnv] || {}, (k, v) => { flat[k] = v.value || ''; });
            return flat;
        }
        function resolveValue(val) {
            const vars = getActiveVars();
            return String(val ?? '').replace(/\{([^}]+)\}/g, (all, name) => vars[name] !== undefined ? vars[name] : all);
        }

        /* ── tabs ── */
        $$('[data-tab]').on('click', function () {
            $$('[data-tab]').each((_, tab) => {
                $(tab).attr('aria-selected', tab === this);
                $$('#' + tab.dataset.tab).prop('hidden', tab !== this);
            });
        });
        const openTab = id => $$(`[data-tab="${id}"]`).trigger('click');

        /* ── method ── */
        function setMethod(method) {
            $$('#method').val(method).attr('class', 'm ' + method.toLowerCase());
            const bodyless = ['GET', 'HEAD', 'ANY'].includes(method);
            mustMethod = bodyless ? 'GET' : 'POST';
            $$('#noBody').prop('hidden', !bodyless);
            $$('#hasBody').prop('hidden', bodyless);
        }

        $$(`[name="request_type"][value="${localStorage.getItem(REQUEST_TYPE_KEY) || 'fetch'}"]`).prop('checked', true);
        $$('[name="request_type"]').on('change', function () {
            localStorage.setItem(REQUEST_TYPE_KEY, this.value);
        });

        function resetAll() {
            ['queryContainer', 'headersContainer', 'bodyFormDataContainer', 'bodyUrlencodedContainer'].forEach(id => $$('#' + id).empty());
            $$('#paramsCount, #headersCount').prop('hidden', true);
            $$('#bodyType').val('').trigger('change');
        }

        /* ── picking a route ── */
        $(document).on('click', '.testRouteBtn', function () {
            const real = this.dataset.realMethod;
            resetAll();
            setMethod(real);
            $('.route.on').removeClass('on');
            $(this).closest('.route').addClass('on');

            rawUrlTemplate = this.dataset.url;
            paramValues = {};
            renderUrl();

            if (this.dataset.csrf === '1') fill(addKeyValue('queryContainer', 'paramsCount'), '_token', '{csrf}');
            if (this.dataset.needsMethodField === '1') {
                $$('#bodyType').val('form-data').trigger('change');
                fill(addKeyValue('bodyFormDataContainer'), '_method', real);
            }
            openTab(mustMethod === 'GET' ? 'paramsTab' : 'bodyTab');
            showPane('request');

            const empty = $$('#urlWrapper .param')[0];
            (empty || $$('#sendBtn')[0]).focus({ preventScroll: true });
        });

        /* ── address ── */
        const PLACE = /\{(\??)([^}]+)\}/g;

        // An optional part left empty goes, with the slash before it.
        function buildUrl(template, params, resolve = v => v) {
            return String(template || '').replace(/(\/?)\{(\??)([^}]+)\}/g, (all, slash, optional, name) =>
                params?.[name] ? slash + resolve(params[name]) : optional ? '' : all) || '/';
        }

        function renderUrl() {
            const $w = $$('#urlWrapper').removeClass('wrong').empty();
            let from = 0;
            for (const m of rawUrlTemplate.matchAll(PLACE)) {
                $w.append(document.createTextNode(rawUrlTemplate.slice(from, m.index)));
                const name = m[2], label = name.split(':')[0];
                $('<input type="text" class="param" spellcheck="false" autocomplete="off">')
                    .attr({ placeholder: label + (m[1] ? '?' : ''), 'aria-label': label, size: Math.max(4, (paramValues[name] || label).length + 1) })
                    .toggleClass('optional', !!m[1])
                    .val(paramValues[name] ?? '')
                    .on('input', function () {
                        paramValues[name] = this.value.trim();
                        this.size = Math.max(4, this.value.length + 1, this.value ? 0 : label.length + 1);
                        $w.removeClass('wrong');
                        updateHiddenUrl();
                    }).appendTo($w);
                from = m.index + m[0].length;
            }
            $w.append(document.createTextNode(rawUrlTemplate.slice(from)));
            updateHiddenUrl();
        }
        function updateHiddenUrl() {
            $$('#url').val(rawUrlTemplate ? buildUrl(rawUrlTemplate, paramValues, resolveValue) : '');
        }

        /* ── rows of key and value ── */
        // A value with {variables} shows what they stand for, until it is typed in.
        function highlight($input) {
            const $shown = $('<div class="shown" aria-hidden="true">');
            $input.wrap('<div class="val">').after($shown);
            const update = () => {
                const vars = getActiveVars(), raw = $input.val();
                $shown.html(!/\{[^}]+\}/.test(raw) ? '' : raw.split(/(\{[^}]+\})/g).map(part => {
                    const name = /^\{[^}]+\}$/.test(part) ? part.slice(1, -1) : null;
                    if (name === null) return escHtml(part);
                    return vars[name] !== undefined ? `<i>${escHtml(vars[name])}</i>` : `<i class="bad">${escHtml(name)} is not set</i>`;
                }).join(''));
            };
            $input.on('input change', update).data('hl-update', update);
            update();
        }
        const refreshHighlights = () => $$('.kv-val').each((_, el) => $(el).data('hl-update')?.());

        function fill($row, key, val, active = true) {
            $row.find('.kv-key').val(key);
            $row.find('.kv-val').val(val).trigger('input');
            $row.find('.kv-active').prop('checked', active).trigger('change');
            return $row;
        }
        function row(cls, middle) {
            const $row = $(`<div class="${cls} pair"><input type="checkbox" class="kv-active" aria-label="Send this one" checked>${middle}<button type="button" class="ghost js-remove-kv" aria-label="Remove">✕</button></div>`);
            $row.find('.kv-active').on('change', function () {
                $row.toggleClass('off', !this.checked);
            });
            return $row;
        }
        function addKeyValue(cid, countId) {
            const $row = row('kv-row', '<input type="text" class="kv-key" placeholder="Name" aria-label="Name" spellcheck="false"><input type="text" class="kv-val" placeholder="Value" aria-label="Value" spellcheck="false">').appendTo($$('#' + cid));
            const $value = $row.find('.kv-val');
            dropTarget($value);
            highlight($value);
            if (countId) updateTabCount(cid, countId);
            return $row;
        }
        function addFileRow(cid) {
            const $row = row('file-row', '<input type="text" class="file-key" placeholder="Name" aria-label="Name"><input type="file" class="file-input" aria-label="Files" multiple>').appendTo($$('#' + cid));
            return $row;
        }
        function dropTarget($input) {
            $input.on('dragover', function (e) {
                e.preventDefault();
                e.originalEvent.dataTransfer.dropEffect = 'copy';
                $(this).addClass('drop');
            }).on('dragleave drop', function () {
                $(this).removeClass('drop');
            }).on('drop', function (e) {
                e.preventDefault();
                const text = e.originalEvent.dataTransfer.getData('text/plain');
                if (!text) return;
                this.setRangeText(text, this.selectionStart ?? this.value.length, this.selectionEnd ?? this.value.length, 'end');
                $(this).trigger('input');
            });
        }
        $$('#authUser, #authToken, #bodyJsonInput, #bodyRawInput').each((_, el) => dropTarget($(el)));

        $(document).on('click', '.js-add-kv', function () {
            addKeyValue(this.dataset.target, this.dataset.count).find('.kv-key').trigger('focus');
        });
        $(document).on('click', '.js-add-file', function () {
            addFileRow(this.dataset.target).find('.file-key').trigger('focus');
        });
        $in.on('click', '.js-remove-kv', function () {
            const $row = $(this).closest('.pair'), cid = $row.parent().attr('id');
            $row.remove();
            const count = { queryContainer: 'paramsCount', headersContainer: 'headersCount' }[cid];
            if (count) updateTabCount(cid, count);
        });
        function updateTabCount(cid, countId) {
            const c = $$('#' + cid + ' .kv-row').length;
            $$('#' + countId).prop('hidden', !c).text(c);
        }

        /* ── body and auth ── */
        const BODY = {
            json: ['JSON', '#bodyJson'],
            'form-urlencoded': ['Form', '#bodyFormUrlencoded'],
            'form-data': ['Form', '#bodyFormData'],
            raw: ['Text', '#bodyRaw'],
            xml: ['XML', '#bodyRaw']
        };
        $$('#bodyType').on('change', function () {
            const [label, section] = BODY[this.value] || [];
            $$('.body-section').prop('hidden', true);
            if (section) $$(section).prop('hidden', false);
            $$('#bodyRawInput').attr('placeholder', this.value === 'xml' ? '<?xml version="1.0"?>' : 'Text');
            $$('#bodyBadge').prop('hidden', !label).text(label || '');
        });
        $$('#authType').on('change', function () {
            $$('#basicAuthFields').prop('hidden', this.value !== 'basic');
            $$('#bearerAuthField').prop('hidden', this.value !== 'bearer');
            $$('#authBadge').prop('hidden', !this.value).text({ basic: 'Basic', bearer: 'Bearer' }[this.value] || '');
        });

        // The ticked rows that have a name, their values resolved.
        function pairs(cid) {
            return $$('#' + cid + ' .kv-row').get().map(el => $(el))
                .filter($row => $row.find('.kv-active').is(':checked') && $row.find('.kv-key').val().trim())
                .map($row => [$row.find('.kv-key').val().trim(), resolveValue($row.find('.kv-val').val().trim())]);
        }
        function collectHeaders() {
            const h = Object.fromEntries(pairs('headersContainer')), kind = $$('#authType').val();
            const token = resolveValue($$('#authToken').val().trim()), user = resolveValue($$('#authUser').val().trim());
            if (kind === 'bearer' && token) h['Authorization'] = 'Bearer ' + token;
            if (kind === 'basic' && user) h['Authorization'] = 'Basic ' + btoa(user + ':' + resolveValue($$('#authPass').val().trim()));
            return h;
        }
        function collectBody() {
            const kind = $$('#bodyType').val(), none = { body: null, contentType: null };
            const text = (selector, contentType) => {
                const body = resolveValue($$(selector).val().trim());
                return body ? { body, contentType } : none;
            };
            switch (kind) {
                case 'json': return text('#bodyJsonInput', 'application/json');
                case 'raw': return text('#bodyRawInput', 'text/plain');
                case 'xml': return text('#bodyRawInput', 'application/xml');
                case 'form-urlencoded': {
                    const body = pairs('bodyUrlencodedContainer').map(pair => pair.map(encodeURIComponent).join('=')).join('&');
                    return body ? { body, contentType: 'application/x-www-form-urlencoded' } : none;
                }
                case 'form-data': {
                    const data = new FormData();
                    pairs('bodyFormDataContainer').forEach(([k, v]) => data.append(k, v));
                    $$('#bodyFormDataContainer .file-row').each(function () {
                        const k = $(this).find('.file-key').val().trim();
                        if (!k || !$(this).find('.kv-active').is(':checked')) return;
                        for (const file of $(this).find('.file-input')[0].files) data.append(k, file, file.name);
                    });
                    return [...data.keys()].length ? { body: data, contentType: null } : none;
                }
            }
            return none;
        }

        /* ── sending ── */
        // Both give back the same thing, whatever the status was.
        const senders = {
            async fetch(url, { method, headers, body }) {
                const r = await fetch(url, { method, headers, body });
                return { status: r.status, url: r.redirected ? r.url : null, headers: [...r.headers].map(h => h.join(': ')).join('\n'), type: r.headers.get('content-type') || '', text: await r.text() };
            },
            xmlhttprequest: (url, { method, headers, body }) => new Promise((resolve, reject) => {
                const x = new XMLHttpRequest();
                x.open(method, url);
                x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                $.each(headers, (k, v) => x.setRequestHeader(k, v));
                x.onload = () => resolve({ status: x.status, url: null, headers: x.getAllResponseHeaders().trim(), type: x.getResponseHeader('content-type') || '', text: x.responseText });
                x.onerror = () => reject(new Error('No answer came back.'));
                x.send(body ?? null);
            })
        };

        $$('#sendBtn').on('click', async function () {
            const missing = $$('#urlWrapper .param:not(.optional)').filter((_, el) => !el.value.trim())[0];
            if (!rawUrlTemplate || missing) {
                $$('#urlWrapper').addClass('wrong');
                if (missing) missing.focus();
                else showPane('routes');
                return;
            }

            let url = $$('#url').val();
            const query = $.param(pairs('queryContainer').map(([name, value]) => ({ name, value })));
            if (query) url += (url.includes('?') ? '&' : '?') + query;

            const method = mustMethod, headers = collectHeaders(), { body, contentType } = method === 'GET' ? {} : collectBody();
            if (contentType && !Object.keys(headers).some(k => k.toLowerCase() === 'content-type')) headers['Content-Type'] = contentType;

            const $btn = $(this).prop('disabled', true).addClass('loading');
            const snapshot = takeSnapshot(), start = performance.now();
            try {
                const answer = await senders[$$('[name="request_type"]:checked').val() || 'fetch'](url, { method, headers, body: body ?? undefined });
                const elapsed = Math.round(performance.now() - start);
                saveHistory(method, rawUrlTemplate, paramValues, answer.status, elapsed, snapshot);

                lastRawResponse = answer.text;
                lastHeaders = answer.headers + (answer.url ? `\n\nAfter a redirect to ${answer.url}` : '');
                lastParsedJSON = null;
                try {
                    if (/\bjson\b/.test(answer.type)) lastParsedJSON = JSON.parse(answer.text);
                } catch { } // says json and is not: shown as it came
                isHtmlResponse = answer.type.includes('text/html');

                const size = new Blob([answer.text]).size;
                $$('#statusBadge').text(answer.status).attr('class', tone(answer.status));
                $$('#responseTime').text(elapsed + ' ms');
                $$('#responseSize').text(size < 1024 ? size + ' B' : (size / 1024).toFixed(1) + ' KB');
            } catch (error) {
                lastRawResponse = error?.message || 'No answer came back.';
                lastHeaders = '';
                lastParsedJSON = null;
                isHtmlResponse = false;
                $$('#statusBadge').text('failed').attr('class', 'bad');
                $$('#responseTime, #responseSize').text('');
            } finally {
                $btn.prop('disabled', false).removeClass('loading');
            }
            $$('#idle').prop('hidden', true);
            $$('#responseInfoBar').prop('hidden', false);
            renderResponse();
            showPane('response');
        });
        $(document).on('keydown', e => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && !$$('#sendBtn').prop('disabled')) $$('#sendBtn').trigger('click');
        });

        const tone = code => code >= 200 && code < 300 ? 'good' : code >= 400 ? 'bad' : 'warn';

        /* ── response ── */
        function renderResponse() {
            const page = isHtmlResponse && currentView === 'pretty';
            $$('#htmlFrame').prop('hidden', !page).prop('srcdoc', page ? lastRawResponse : '');
            const $p = $$('#jsonOutput').prop('hidden', page);
            if (page) return;
            if (currentView === 'headers') $p.text(lastHeaders || 'None.');
            else if (currentView === 'pretty' && lastParsedJSON !== null) $p.html(syntaxHighlight(JSON.stringify(lastParsedJSON, null, 2)));
            else $p.text(lastRawResponse || 'The answer has no body.');
        }
        $$('[data-view]').on('click', function () {
            currentView = this.dataset.view;
            $$('[data-view]').each((_, button) => $(button).attr('aria-selected', button === this));
            renderResponse();
        });
        $$('#copyBtn').on('click', function () {
            copyText(currentView === 'headers' ? lastHeaders : lastParsedJSON !== null && currentView === 'pretty' ? JSON.stringify(lastParsedJSON, null, 2) : lastRawResponse, this);
        });
        $$('#fullBtn').on('click', function () {
            const full = $in.toggleClass('full').hasClass('full');
            $(this).attr('aria-pressed', full).text(full ? 'Smaller' : 'Full');
        });

        function syntaxHighlight(json) {
            return escHtml(json).replace(/(&quot;(?:\\.|(?!&quot;)[^\\])*&quot;(\s*:)?|\b(true|false|null)\b|-?\d+(?:\.\d*)?(?:[eE][+\-]?\d+)?)/g, (m, all, colon, word) =>
                `<span class="${colon ? 'json-key' : m.startsWith('&quot;') ? 'json-string' : word ? 'json-word' : 'json-number'}">${m}</span>`);
        }

        /* ── history ── */
        const rows = cid => $$('#' + cid + ' .kv-row').get().map(el => ({
            key: $(el).find('.kv-key').val().trim(),
            val: $(el).find('.kv-val').val().trim(),
            active: $(el).find('.kv-active').is(':checked')
        }));
        const named = cid => Object.fromEntries(rows(cid).filter(r => r.key).map(r => [r.key, { v: r.val, a: r.active }]));

        function takeSnapshot() {
            return {
                queryParams: named('queryContainer'),
                headers: named('headersContainer'),
                bodyUrlenc: rows('bodyUrlencodedContainer'),
                bodyForm: rows('bodyFormDataContainer'),
                authType: $$('#authType').val(),
                authUser: $$('#authUser').val(),
                authPass: $$('#authPass').val(),
                authToken: $$('#authToken').val(),
                bodyType: $$('#bodyType').val(),
                bodyJson: $$('#bodyJsonInput').val(),
                bodyRaw: $$('#bodyRawInput').val()
            };
        }
        function restoreSnapshot(item) {
            const s = item.snapshot || {};
            resetAll();
            setMethod(item.method);
            rawUrlTemplate = item.template;
            paramValues = { ...item.params };
            renderUrl();
            $('.route.on').removeClass('on');
            $('.testRouteBtn').filter((_, el) => el.dataset.url === item.template && el.dataset.method === item.method).first().closest('.route').addClass('on');

            $.each(s.queryParams || {}, (k, v) => { fill(addKeyValue('queryContainer', 'paramsCount'), k, v.v, v.a); });
            $.each(s.headers || {}, (k, v) => { fill(addKeyValue('headersContainer', 'headersCount'), k, v.v, v.a); });
            $$('#authType').val(s.authType || '').trigger('change');
            $$('#authUser').val(s.authUser || '');
            $$('#authPass').val(s.authPass || '');
            $$('#authToken').val(s.authToken || '');
            $$('#bodyType').val(s.bodyType || '').trigger('change');
            $$('#bodyJsonInput').val(s.bodyJson || '');
            $$('#bodyRawInput').val(s.bodyRaw || '');
            if (s.bodyType === 'form-urlencoded') (s.bodyUrlenc || []).forEach(r => fill(addKeyValue('bodyUrlencodedContainer'), r.key, r.val, r.active));
            if (s.bodyType === 'form-data') (s.bodyForm || []).forEach(r => fill(addKeyValue('bodyFormDataContainer'), r.key, r.val, r.active));
            showPane('request');
        }

        const history = () => JSON.parse(localStorage.getItem(HISTORY_KEY) || '[]');
        function keepHistory(list) {
            localStorage.setItem(HISTORY_KEY, JSON.stringify(list));
            loadHistory();
        }
        function saveHistory(method, template, params, status, time, snapshot) {
            const url = buildUrl(template, params);
            keepHistory([{ method, template, params, status, time, snapshot, date: new Date().toISOString() },
                ...history().filter(i => !(i.method === method && buildUrl(i.template, i.params) === url))].slice(0, HISTORY_LIMIT));
        }
        function loadHistory() {
            const $list = $$('#historyList').empty(), h = history();
            $$('.js-clear-history').prop('hidden', !h.length);
            if (!h.length) $list.append('<li class="empty">What you send is listed here.</li>');
            h.forEach((item, idx) => {
                const method = item.method || 'ANY', url = escHtml(buildUrl(item.template, item.params));
                const $li = $(`<li><button type="button" class="again" title="${url}"><b class="m ${escHtml(method.toLowerCase())}">${escHtml(method)}</b><span class="path">${url}</span><small><span class="${tone(item.status)}">${escHtml(item.status ?? '-')}</span> ${escHtml(item.time ?? 0)} ms</small></button><button type="button" class="ghost" aria-label="Remove">✕</button></li>`).appendTo($list);
                $li.find('.again').on('click', () => restoreSnapshot(item));
                $li.find('.ghost').on('click', () => keepHistory(h.filter((_, i) => i !== idx)));
            });
        }
        $(document).on('click', '.js-clear-history', () => keepHistory([]));
        loadHistory();

        /* ── sets of variables ── */
        function persistEnvs() {
            localStorage.setItem(ENV_KEY, JSON.stringify(environments));
            localStorage.setItem(ENV_ACTIVE, activeEnv);
        }
        function envChanged() {
            const count = Object.keys(environments[activeEnv] || {}).length;
            $('#envName').text(activeEnv + (count ? ` (${count})` : ''));
            updateHiddenUrl();
            refreshHighlights();
        }
        function renderEnvTabs() {
            const $tabs = $$('#envTabs').empty();
            $.each(environments, name => {
                $('<button type="button">').attr('aria-pressed', name === activeEnv).text(name).on('click', () => {
                    if (activeEnv !== name) useEnv(name);
                }).on('dblclick', function () {
                    renameEnv(name, $(this));
                }).on('contextmenu', e => {
                    e.preventDefault();
                    if (Object.keys(environments).length <= 1 || !confirm('Delete the set "' + name + '"?')) return;
                    delete environments[name];
                    useEnv(activeEnv === name ? Object.keys(environments)[0] : activeEnv);
                }).appendTo($tabs);
            });
            envChanged();
        }
        // The pressed state moves without a redraw, or the second click of a double click
        // would land on a button that is no longer there.
        function useEnv(name) {
            const known = $$('#envTabs button').get().some(el => el.textContent === name) && $$('#envTabs button').length === Object.keys(environments).length;
            activeEnv = name;
            persistEnvs();
            if (known) $$('#envTabs button').each((_, el) => $(el).attr('aria-pressed', el.textContent === name));
            else renderEnvTabs();
            envChanged();
            renderEnvVars();
        }
        function renameEnv(oldName, $tab) {
            const $i = $('<input type="text" aria-label="Name of the set">').val(oldName);
            let over = false;
            const commit = keep => {
                if (over) return;
                over = true;
                const name = $i.val().trim();
                if (keep && name && !environments[name]) {
                    environments = Object.fromEntries(Object.entries(environments).map(([k, v]) => [k === oldName ? name : k, v]));
                    if (activeEnv === oldName) activeEnv = name;
                    persistEnvs();
                }
                renderEnvTabs();
            };
            $i.on('blur', () => commit(true)).on('keydown', e => {
                if (e.key === 'Enter') commit(true);
                if (e.key === 'Escape') {
                    e.stopPropagation();
                    commit(false);
                }
            });
            $tab.replaceWith($i);
            $i.trigger('focus').trigger('select');
        }
        $(document).on('click', '.js-add-env', () => {
            let n = Object.keys(environments).length + 1;
            while (environments['Set ' + n]) n++;
            environments['Set ' + n] = {};
            useEnv('Set ' + n);
        });

        function renderEnvVars() {
            const $c = $$('#envVarsContainer').empty();
            $.each(environments[activeEnv] || {}, (k, m) => { addVariable($c, k, m.value || '', m.sensitive); });
        }
        function addVariable($container, key, value, sensitive, constant) {
            const $row = $('<div class="env-var-row">').appendTo($container);
            const $name = $('<input type="text" class="env-var-key" placeholder="name" aria-label="Name" spellcheck="false">').val(key).prop('readonly', !!constant);
            const $value = $('<input class="env-var-val" placeholder="value" aria-label="Value" spellcheck="false" autocomplete="off">').attr('type', sensitive ? 'password' : 'text').val(value).prop('readonly', !!constant);
            $('<span class="brace" draggable="true" title="Drag into a field">{}</span>').on('dragstart', e => {
                const name = $name.val().trim();
                if (!name) return e.preventDefault();
                e.originalEvent.dataTransfer.setData('text/plain', '{' + name + '}');
                e.originalEvent.dataTransfer.effectAllowed = 'copy';
            }).appendTo($row);
            $row.append($name, $value);
            if (constant) return $row;

            $('<button type="button" class="ghost">').text(sensitive ? 'show' : 'hide').on('click', function () {
                const hide = $value.attr('type') === 'text';
                $value.attr('type', hide ? 'password' : 'text');
                $(this).text(hide ? 'show' : 'hide');
                saveEnvVars();
            }).appendTo($row);
            $('<button type="button" class="ghost" aria-label="Remove">✕</button>').on('click', () => {
                $row.remove();
                saveEnvVars();
            }).appendTo($row);
            $name.add($value).on('input', saveEnvVars);
            return $row;
        }
        $(document).on('click', '.js-add-env-var', () => addVariable($$('#envVarsContainer'), '', '').find('.env-var-key').trigger('focus'));

        function saveEnvVars() {
            const env = {};
            $$('#envVarsContainer .env-var-row').each(function () {
                const k = $(this).find('.env-var-key').val().trim(), $v = $(this).find('.env-var-val');
                if (k) env[k] = { value: $v.val(), sensitive: $v.attr('type') === 'password' };
            });
            environments[activeEnv] = env;
            persistEnvs();
            envChanged();
        }

        setMethod('ANY');
        $$('#urlWrapper').html('<span class="faint">Pick a route on the left</span>');
        $.each(window._hsConstants || {}, (k, v) => { addVariable($$('#envConstants'), k, v || '', false, true); });
        renderEnvTabs();
        renderEnvVars();
    });
}

createEndPointTester('#hookshot');
