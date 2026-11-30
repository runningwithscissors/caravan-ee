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

    // ---------------------------------------------------------------- new import
    // Upload or server path: only the chosen one's input is enabled (and sent).
    var startForm = document.querySelector('.caravan .cv-start-form');
    if (startForm) {
        var sync = function () {
            Array.prototype.forEach.call(startForm.querySelectorAll('.cv-option-group'), function (g) {
                var radio = g.querySelector('input[type=radio]');
                var input = g.querySelector('.cv-option-input');
                if (radio && input) { input.disabled = !radio.checked; }
            });
        };
        Array.prototype.forEach.call(startForm.querySelectorAll('input[name=source]'), function (r) { r.addEventListener('change', sync); });
    }

    // ---------------------------------------------------------------- shared
    var ICONS = {done: 'fa-check-circle', current: 'fa-arrow-circle-right', failed: 'fa-times-circle', pending: 'fa-circle'};
    var fmt = function (n) { return Number(n).toLocaleString(); };

    // ---------------------------------------------------------------- import run
    var run = document.querySelector('.caravan-run');
    if (run) {
        var s = JSON.parse(run.getAttribute('data-strings'));
        var weights = JSON.parse(run.getAttribute('data-weights') || '[]');
        var live = run.querySelector('.cv-run-live');
        var bar = run.querySelector('.progress-bar .progress');
        var start = run.querySelector('.caravan-start');
        var report = run.querySelector('.caravan-report');
        var failedBox = run.querySelector('.cv-run-failed');
        var failedText = run.querySelector('.cv-run-failed__text');
        var lockedBox = run.querySelector('.cv-run-locked');
        var summaryBox = run.querySelector('.cv-run-summary');
        var summaryList = summaryBox.querySelector('ul');
        var busy = false;
        var badge = run.querySelector('.cv-steps .cv-badge, .cv-badge');
        var hint = run.querySelector('.cv-header__context');

        // The job's status badge follows the run (icon + text, as the server renders it).
        var setBadge = function (status) {
            var b = s.badges && s.badges[status];
            if (!badge || !b) { return; }
            badge.className = 'cv-badge cv-badge--' + b[0];
            badge.innerHTML = '';
            var icon = document.createElement('i');
            icon.className = 'fal ' + b[1] + ' fa-fw';
            icon.setAttribute('aria-hidden', 'true');
            badge.appendChild(icon);
            badge.appendChild(document.createTextNode(b[2]));
        };

        var setStep = function (li, state, count) {
            li.className = 'cv-run-steps__step is-' + state;
            li.querySelector('i').className = 'fal ' + ICONS[state];
            li.querySelector('.cv-run-steps__state').textContent = s['st_' + state];
            li.querySelector('.cv-run-steps__count').textContent = count || '';
        };

        var paint = function (d) {
            var items = run.querySelectorAll('.cv-run-steps__step');
            var finished = d.status === 'finished';
            var count = d.done ? (d.total ? fmt(d.done) + ' ' + s.of + ' ' + fmt(d.total) : fmt(d.done)) : '';
            for (var i = 0; i < items.length; i++) {
                var state = finished || i < d.phase_index ? 'done' : (i === d.phase_index ? (d.status === 'failed' ? 'failed' : 'current') : 'pending');
                setStep(items[i], state, state === 'current' ? count : '');
            }
            // Each step's share of the work (records, not steps: see ImportJob::weights).
            var within = !finished && d.total ? Math.min(1, d.done / d.total) : 0;
            var share = 0;
            for (var w = 0; w < items.length; w++) {
                var weight = weights[w] !== undefined ? weights[w] : 1 / items.length;
                share += w < d.phase_index ? weight : (w === d.phase_index ? weight * within : 0);
            }
            bar.style.width = Math.round(100 * (finished ? 1 : Math.min(1, share))) + '%';
            summaryList.textContent = '';
            (d.summary || []).forEach(function (line) {
                var li = document.createElement('li');
                li.textContent = line;
                summaryList.appendChild(li);
            });
            summaryBox.hidden = !(d.summary || []).length;
            var current = items[d.phase_index];
            return current ? current.querySelector('.cv-run-steps__label').textContent : '';
        };

        var stop = function (message) {
            live.textContent = message;
            busy = false;
            start.disabled = false;
        };

        var step = function () {
            post(run.getAttribute('data-slice-url'), run.getAttribute('data-csrf'), {}).then(function (d) {
                if (!d.status) { d = {status: 'error', message: d.error || s.network}; } // EE's own refusals (expired form)
                lockedBox.hidden = d.status !== 'locked';
                if (d.status === 'locked') {
                    setTimeout(step, 5000);
                    return;
                }
                if (d.status === 'error') { stop(d.message || s.network); return; }
                var label = paint(d);
                setBadge(d.status);
                if (d.status === 'finished' && hint) { hint.hidden = true; }
                if (d.status === 'finished') {
                    live.textContent = s.finished;
                    start.hidden = true;
                    report.hidden = false;
                    busy = false;
                    report.focus();
                    return;
                }
                if (d.status === 'failed') {
                    failedText.textContent = s.failed_in.replace('%s', label) + ' ' + (d.error || '');
                    failedBox.hidden = false;
                    start.textContent = s.resume;
                    stop(s.failed);
                    return;
                }
                live.textContent = s.running + ' ' + label + (d.done ? ' (' + (d.total ? fmt(d.done) + ' ' + s.of + ' ' + fmt(d.total) : fmt(d.done)) + ')' : '');
                step();
            }).catch(function () { stop(s.network); });
        };

        if (start) {
            start.addEventListener('click', function () {
                if (busy) { return; }
                busy = true;
                start.disabled = true;
                failedBox.hidden = true;
                setBadge('running');
                live.textContent = s.running;
                step();
            });
        }
    }

    // ---------------------------------------------------------------- undo
    var undo = document.querySelector('.caravan-undo');
    if (undo && undo.querySelector('.caravan-undo-start')) {
        var us = JSON.parse(undo.getAttribute('data-strings'));
        var ulive = undo.querySelector('.cv-run-live');
        var ulog = undo.querySelector('.caravan-log');
        var udetails = undo.querySelector('.cv-undo-details');
        var ukept = undo.querySelector('.cv-undo-kept');
        var ulocked = undo.querySelector('.cv-run-locked');
        var button = undo.querySelector('.caravan-undo-start');
        var input = undo.querySelector('#caravan-confirm');
        var host = (new URL(undo.getAttribute('data-source'))).host.toLowerCase();
        var matches = function () { return input.value.trim().toLowerCase() === host; };

        // The button unlocks only when the host is typed exactly (the server checks it again on every slice).
        input.addEventListener('input', function () { button.disabled = !matches(); });

        var ustep = function () {
            post(undo.getAttribute('data-slice-url'), undo.getAttribute('data-csrf'), {source: undo.getAttribute('data-source'), confirm: input.value}).then(function (d) {
                if (!d.status) { d = {status: 'error', message: d.error || us.network}; }
                (d.log || []).forEach(function (line) {
                    ulog.textContent += line + '\n';
                    udetails.hidden = false;
                    if (line.indexOf('Kept ') === 0) { // edited templates and snippets: kept on purpose, not errors
                        var li = document.createElement('li');
                        li.textContent = line.slice(5);
                        ukept.querySelector('ul').appendChild(li);
                        ukept.hidden = false;
                    }
                });
                ulocked.hidden = d.status !== 'locked';
                if (d.status === 'locked') { setTimeout(ustep, 5000); return; }
                if (d.status === 'error') { ulive.textContent = d.message || us.network; button.disabled = !matches(); input.disabled = false; return; }
                if (d.status === 'done') {
                    // Done: the "this deletes" summary and the confirmation no longer apply.
                    Array.prototype.forEach.call(undo.querySelectorAll('.cv-undo-summary, .cv-undo-confirm, .cv-undo-counts'), function (el) { el.hidden = true; });
                    ulive.textContent = us.done;
                    return;
                }
                ustep();
            }).catch(function () { ulive.textContent = us.network; button.disabled = !matches(); input.disabled = false; });
        };

        button.addEventListener('click', function () {
            if (!matches()) {
                ulive.textContent = us.mismatch;
                input.focus();
                return;
            }
            button.disabled = true;
            input.disabled = true;
            ulive.textContent = us.running;
            ustep();
        });
    }
})();
