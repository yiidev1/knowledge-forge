/*
 * The Agent and Trainee Panels' helpers for the AI Order Training list. Presentation only: no request is made and no training state is kept here.
 *
 * The floating AI Customer panel (call-panel.js) runs the training and is not touched. This file reads what that panel
 * already shows — the status label it puts on the order's row, and the phase written on its own window — to
 *   1. keep the Status column in one place,
 *   2. mark the current step in "How a training works", and
 *   3. say the next step in one line inside the floating window.
 * If any of it is missing, the training works exactly the same.
 */
(function () {
    'use strict';

    var listing = document.querySelector('[data-tr-listing]');
    if (!listing) { return; }

    // On a narrow screen the status tabs scroll sideways: the chosen one is brought into view.
    var tabs = listing.querySelector('.tr-tabs');
    var chosen = tabs ? tabs.querySelector('[aria-current]') : null;
    if (chosen && chosen.offsetLeft - tabs.offsetLeft + chosen.offsetWidth > tabs.clientWidth) { tabs.scrollLeft = chosen.offsetLeft - tabs.offsetLeft - 16; }

    /* ---- 1. the Status column ----------------------------------------------------------------------- */

    // The panel writes a row's label beside its button, or removes it (a training opened, no call yet).
    var tbody = listing.querySelector('.tr-table tbody');
    function settle(row) {
        var cell = row.querySelector('[data-tr-status]');
        if (!cell) { return; }
        var label = row.querySelector('[data-aot-stage]');
        if (label) {
            if (label.parentNode !== cell || cell.childElementCount > 1) { cell.textContent = ''; cell.appendChild(label); }
        } else if (!cell.firstElementChild) {
            label = document.createElement('span');
            label.className = 'aot-stage aot-stage--none';
            label.textContent = 'Not Started';
            cell.appendChild(label);
        }
    }
    if (tbody && typeof MutationObserver === 'function') {
        new MutationObserver(function (changes) {
            changes.forEach(function (change) {
                var row = change.target.nodeType === 1 ? change.target.closest('tr') : null;
                if (row) { settle(row); }
            });
        }).observe(tbody, { childList: true, subtree: true });
    }

    /* ---- 2 and 3. what to do now ---------------------------------------------------------------------- */

    var pictureInPicture = window.documentPictureInPicture;
    var guide = listing.querySelector('[data-tr-guide]');
    if (!pictureInPicture || typeof pictureInPicture.addEventListener !== 'function' || typeof MutationObserver !== 'function') { return; }
    var title = guide ? guide.querySelector('[data-tr-guide-title]') : null;
    var restingTitle = title ? title.textContent : '';
    var wasOpen = false;

    // From the panel's own words: its call phase, and whether the training is over.
    function now(root) {
        var phase = root ? root.getAttribute('data-phase') : 'idle';
        var training = (root && root.getAttribute('data-training')) || '';
        if (/^Cancelled/.test(training)) { return { steps: [], line: '' }; }
        if (/^(Completing|Training Completed)/.test(training)) { return { steps: ['score'], line: '' }; }
        if (phase === 'live') { return { steps: ['talk', 'enter'], line: 'Greet the customer, then type the order into the Order58 window and submit it.' }; }
        if (phase === 'ended') { return { steps: ['enter'], line: 'Submit your order in the Order58 window. Your result opens by itself.' }; }
        return { steps: ['talk'], line: '' };
    }

    function mark(steps) {
        if (!guide) { return; }
        Array.prototype.forEach.call(guide.querySelectorAll('[data-tr-step]'), function (step) {
            var current = steps.indexOf(step.getAttribute('data-tr-step')) >= 0;
            step.classList.toggle('is-now', current);
            if (current) { step.setAttribute('aria-current', 'step'); } else { step.removeAttribute('aria-current'); }
        });
    }

    pictureInPicture.addEventListener('enter', function (event) {
        var pip = event.window;
        var doc = pip.document;
        if (guide) {
            wasOpen = guide.open;
            guide.open = true;
            guide.classList.add('is-live');
            title.textContent = 'Your training is running';
        }

        function follow() {
            var root = doc.querySelector('.aot-pip__panel');
            var state = now(root);
            mark(state.steps);
            if (!root) { return; }
            var line = root.querySelector('.tr-next');
            if (!line && state.line) {
                line = doc.createElement('p');
                line.className = 'tr-next';
                root.insertBefore(line, root.querySelector('.aot-pip__controls'));
            }
            if (line && line.textContent !== state.line) { line.textContent = state.line; }
            if (line && line.hidden !== !state.line) { line.hidden = !state.line; }
        }

        var watcher = new MutationObserver(follow);
        watcher.observe(doc.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-phase', 'data-training'] });
        follow();
        pip.addEventListener('pagehide', function () {
            watcher.disconnect();
            mark([]);
            if (guide) {
                guide.classList.remove('is-live');
                guide.open = wasOpen;
                title.textContent = restingTitle;
            }
        });
    });
}());
