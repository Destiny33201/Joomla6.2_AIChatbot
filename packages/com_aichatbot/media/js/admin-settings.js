/**
 * Settings page helper - "Check what the chatbot would find".
 * Posts a question to settings.testsearch and shows the top knowledge-base matches
 * with their scores. The Used/Ignored labels follow the Minimum Match Score field
 * live, so the admin can see where the cut-off should sit.
 */
(function () {
    'use strict';

    var box = document.getElementById('aichatbot-searchcheck');
    if (!box) {
        return;
    }

    var cfg;
    try {
        cfg = JSON.parse(box.getAttribute('data-config'));
    } catch (e) {
        return;
    }

    var S     = cfg.strings || {};
    var form  = document.getElementById('settings-form');
    var input = box.querySelector('.aichatbot-sc-input');
    var btn   = box.querySelector('.aichatbot-sc-btn');
    var out   = box.querySelector('.aichatbot-sc-out');
    var minEl = document.getElementById(cfg.minField);
    var last  = null; // matches from the most recent check

    function fill(template, values) {
        return String(template).replace(/\{(\w+)\}/g, function (m, key) {
            return Object.prototype.hasOwnProperty.call(values, key) ? values[key] : m;
        });
    }

    function minValue() {
        var v = minEl ? parseFloat(minEl.value) : 0;
        return isNaN(v) ? 0 : Math.max(0, Math.min(1, v));
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function message(text, kind) {
        out.textContent = '';
        out.appendChild(el('div', 'alert alert-' + (kind || 'info') + ' py-2 mb-0', text));
    }

    // Same rule the chatbot applies: a match is used if it is positive AND >= the minimum.
    function isUsed(score, min) {
        return score > 0 && score >= min;
    }

    function render() {
        if (!last) { return; }

        if (!last.length) {
            message(S.none, 'warning');
            return;
        }

        var min   = minValue();
        var used  = last.filter(function (m) { return isUsed(m.score, min); }).length;
        var best  = last[0].score;
        var vals  = { used: used, total: last.length, min: min, best: best };

        out.textContent = '';
        out.appendChild(el('div', 'alert alert-' + (used ? 'success' : 'warning') + ' py-2',
            fill(used ? S.summaryUsed : S.summaryNone, vals)));

        var table = el('table', 'table table-sm align-middle mb-0');
        var head  = el('tr');
        [S.colScore, S.colResult, S.colSource, S.colExcerpt].forEach(function (h) { head.appendChild(el('th', '', h)); });
        var thead = el('thead'); thead.appendChild(head); table.appendChild(thead);

        var tbody = el('tbody');
        last.forEach(function (m) {
            var ok = isUsed(m.score, min);
            var tr = el('tr');
            tr.appendChild(el('td', 'fw-bold', Number(m.score).toFixed(3)));
            var res = el('td'); res.appendChild(el('span', 'badge bg-' + (ok ? 'success' : 'secondary'), ok ? S.used : S.ignored));
            tr.appendChild(res);
            tr.appendChild(el('td', '', m.title));
            tr.appendChild(el('td', 'small text-muted', m.snippet));
            tbody.appendChild(tr);
        });
        table.appendChild(tbody);

        var wrap = el('div', 'table-responsive');
        wrap.appendChild(table);
        out.appendChild(wrap);
    }

    function run() {
        var q = input.value.trim();
        if (!q) {
            message(S.errEmpty, 'warning');
            return;
        }

        btn.disabled = true;
        message(S.checking, 'info');

        var fd = new FormData(form);
        // The form's hidden "task" field is empty and would override the task in the URL
        // (POST wins over GET) - force the right one, exactly as Test Connection does.
        fd.set('task', 'settings.testsearch');
        fd.set('question', q);

        fetch(cfg.url, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (text) {
                var data;
                try {
                    data = JSON.parse(text.replace(/^\)\]\}',?\n/, ''));
                } catch (e) {
                    last = null;
                    message(S.errUnexpected, 'danger');
                    return;
                }

                if (!data.success) {
                    last = null;
                    message(data.message || S.errRequest, 'danger');
                    return;
                }

                last = data.matches || [];
                render();
            })
            .catch(function () {
                last = null;
                message(S.errRequest, 'danger');
            })
            .then(function () { btn.disabled = false; });
    }

    btn.addEventListener('click', run);

    // Enter must run the check, not submit the whole settings form.
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            run();
        }
    });

    if (minEl) {
        minEl.addEventListener('input', render);
        minEl.addEventListener('change', render);
    }
})();
