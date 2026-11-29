/**
 * Caravan control panel: drives imports and undos in server-side slices.
 * Each slice is one POST (CSRF token included); the next starts when the previous returns,
 * so closing the tab simply stops the work and the job is left paused.
 */
(function () {
    'use strict';

    function post(url, csrf, data) {
        var body = new FormData();
        body.append('csrf_token', csrf);
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
        return fetch(url, {method: 'POST', body: body, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { return r.json(); });
    }

    // ---------------------------------------------------------------- plan: section list
    // Links scroll to their section (native anchors, so they work without this script);
    // the section in view is marked as current.
    var nav = document.querySelector('.caravan .cv-plan__nav');
    if (nav && 'IntersectionObserver' in window) {
        var links = {};
        Array.prototype.forEach.call(nav.querySelectorAll('a[data-section]'), function (a) {
            links['cv-' + a.getAttribute('data-section')] = a;
        });
        var mark = function (id) {
            Object.keys(links).forEach(function (k) {
                links[k].classList.toggle('is-current', k === id);
                if (k === id) { links[k].setAttribute('aria-current', 'true'); } else { links[k].removeAttribute('aria-current'); }
            });
        };
        var visible = {};
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) { visible[en.target.id] = en.isIntersecting; });
            var first = Object.keys(links).filter(function (id) { return visible[id]; })[0];
            if (first) { mark(first); }
        }, {rootMargin: '0px 0px -60% 0px'});
        Object.keys(links).forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { observer.observe(el); }
        });
    }

    // ---------------------------------------------------------------- import run
    var run = document.querySelector('.caravan-run');
    if (run) {
        var s = JSON.parse(run.getAttribute('data-strings'));
        var live = run.querySelector('.caravan-live');
        var counts = run.querySelector('.caravan-counts');
        var bar = run.querySelector('.progress-bar .progress');
        var start = run.querySelector('.caravan-start');
        var report = run.querySelector('.caravan-report');
        var busy = false;

        var paint = function (d) {
            var items = run.querySelectorAll('.caravan-phases li');
            for (var i = 0; i < items.length; i++) {
                items[i].className = i < d.phase_index ? 'done' : (i === d.phase_index ? 'current' : '');
                items[i].textContent = items[i].getAttribute('data-phase') + (i < d.phase_index || d.status === 'finished' ? ' ✓' : '');
            }
            var total = d.phases.length || 1;
            bar.style.width = Math.round(100 * (d.status === 'finished' ? total : d.phase_index) / total) + '%';
            counts.textContent = (d.summary || []).join('\n');
        };

        var step = function () {
            post(run.getAttribute('data-slice-url'), run.getAttribute('data-csrf'), {}).then(function (d) {
                if (!d.status) { d = {status: 'error', message: d.error || s.network}; } // EE's own refusals (expired form)
                if (d.status === 'locked') {
                    live.textContent = s.locked;
                    setTimeout(step, 5000);
                    return;
                }
                if (d.status === 'error') {
                    live.textContent = d.message || s.network;
                    busy = false;
                    start.disabled = false;
                    return;
                }
                paint(d);
                if (d.status === 'finished') {
                    live.textContent = s.finished;
                    start.hidden = true;
                    report.hidden = false;
                    busy = false;
                    return;
                }
                if (d.status === 'failed') {
                    live.textContent = s.failed + ' ' + (d.error || '');
                    busy = false;
                    start.disabled = false;
                    return;
                }
                live.textContent = s.running + ' ' + d.phase + (d.done ? ' (' + d.done + ')' : '');
                step();
            }).catch(function () {
                live.textContent = s.network;
                busy = false;
                start.disabled = false;
            });
        };

        if (start) {
            start.addEventListener('click', function () {
                if (busy) { return; }
                busy = true;
                start.disabled = true;
                live.textContent = s.running;
                step();
            });
        }
    }

    // ---------------------------------------------------------------- undo
    var undo = document.querySelector('.caravan-undo');
    if (undo && undo.querySelector('.caravan-undo-start')) {
        var us = JSON.parse(undo.getAttribute('data-strings'));
        var ulive = undo.querySelector('.caravan-live');
        var ulog = undo.querySelector('.caravan-log');
        var button = undo.querySelector('.caravan-undo-start');
        var input = undo.querySelector('#caravan-confirm');

        var ustep = function () {
            post(undo.getAttribute('data-slice-url'), undo.getAttribute('data-csrf'), {source: undo.getAttribute('data-source'), confirm: input.value}).then(function (d) {
                if (!d.status) { d = {status: 'error', message: d.error || us.network}; }
                (d.log || []).forEach(function (line) { ulog.textContent += line + '\n'; });
                if (d.status === 'locked') { ulive.textContent = us.locked; setTimeout(ustep, 5000); return; }
                if (d.status === 'error') { ulive.textContent = d.message || us.network; button.disabled = false; return; }
                if (d.status === 'done') { ulive.textContent = us.done; return; }
                ulive.textContent = us.running;
                ustep();
            }).catch(function () { ulive.textContent = us.network; button.disabled = false; });
        };

        button.addEventListener('click', function () {
            var host = (new URL(undo.getAttribute('data-source'))).host.toLowerCase();
            if (input.value.trim().toLowerCase() !== host) {
                ulive.textContent = us.mismatch;
                input.focus();
                return;
            }
            button.disabled = true;
            ulive.textContent = us.running;
            ustep();
        });
    }
})();
