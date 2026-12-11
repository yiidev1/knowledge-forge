/**
 * AI Order Training.
 *
 *  - Sync Order58 Original Orders: checks the form the way the server will (the server decides), records
 *    the sync, asks the server to run it, and polls its progress into the dialog until it ends. On
 *    success the dialog closes, the list reloads and a notice says what arrived. Nothing about the sync
 *    is drawn on the page itself.
 *  - Open Practice Order: opens the tab on the click, so it is not blocked, cuts its link back to this
 *    page, asks the server for the link and only then sends the tab there.
 *
 * Every value is written with textContent; every address comes from the page.
 */
(function () {
    'use strict';

    var POLL_MS = 700;
    var DAY_MS = 86400000;
    var TOAST_KEY = 'aot-toast';

    function token() {
        var field = document.querySelector('input[name="_csrf"]');
        return field ? field.value : '';
    }

    function send(method, url, body) {
        return window.fetch(url, {
            method: method,
            credentials: 'same-origin',
            body: body || null,
            headers: { Accept: 'application/json', 'X-Requested-With': 'fetch', 'X-CSRF-Token': token() }
        }).then(function (response) {
            return response.json().catch(function () {
                return {};
            }).then(function (data) {
                return { ok: response.ok, status: response.status, data: data || {} };
            });
        });
    }

    /* ---- the notice shown after a reload ------------------------------------------------------- */

    var toast = document.querySelector('[data-aot-toast]');

    function showToast(message, kind) {
        if (!toast || !message) {
            return;
        }
        toast.textContent = message;
        toast.className = 'aot-toast aot-toast--' + (kind || 'success');
        toast.hidden = false;
        window.setTimeout(function () {
            toast.hidden = true;
        }, 8000);
    }

    try {
        var pending = window.sessionStorage.getItem(TOAST_KEY);
        if (pending) {
            window.sessionStorage.removeItem(TOAST_KEY);
            var note = JSON.parse(pending);
            showToast(note.message, note.kind);
        }
    } catch (e) {
        // Storage unavailable: the list still reloaded; only the notice is lost.
    }

    /* ---- the sync dialog -------------------------------------------------------------------------- */

    var dialog = document.querySelector('[data-aot-sync]');

    if (dialog) {
        var form = dialog.querySelector('[data-aot-sync-form]');
        var from = form.querySelector('[name="date_from"]');
        var to = form.querySelector('[name="date_to"]');
        var store = form.querySelector('[name="store"]');
        var submit = form.querySelector('[data-aot-submit]');
        var maxDates = Number(dialog.getAttribute('data-aot-max-dates')) || 6;
        var today = dialog.getAttribute('data-aot-today');
        var jobBase = dialog.getAttribute('data-aot-job-url');
        var idle = dialog.querySelector('[data-aot-idle]');
        var live = dialog.querySelector('[data-aot-live]');
        var current = null;      // the job this dialog is following
        var timer = null;
        var ended = false;

        var $ = function (selector) {
            return dialog.querySelector(selector);
        };

        var jobUrl = function (id, suffix) {
            // The page gives the address of job 0; the id replaces it. No other part is composed here.
            return jobBase.replace(/\/0$/, '/' + encodeURIComponent(String(id))) + (suffix || '');
        };

        var storeLabel = function (id) {
            for (var i = 0; i < store.options.length; i++) {
                if (store.options[i].value === String(id)) {
                    return store.options[i].textContent.trim();
                }
            }
            return 'Store #' + id;
        };

        var range = function (job) {
            return job.dateFrom === job.dateTo ? job.dateFrom : job.dateFrom + ' to ' + job.dateTo;
        };

        var busy = function (on) {
            submit.disabled = on;
            submit.setAttribute('aria-busy', on ? 'true' : 'false');
            submit.textContent = on ? 'Synchronising…' : 'Sync Orders';
            store.disabled = on;
            from.disabled = on;
            to.disabled = on;
        };

        var showErrors = function (errors) {
            ['form', 'store', 'dates'].forEach(function (name) {
                var slot = $('[data-aot-error="' + name + '"]');
                if (slot) {
                    slot.textContent = errors[name] || '';
                    slot.hidden = !errors[name];
                }
            });
        };

        var stageText = function (job) {
            var total = job.ordersProcessed - job.itemsSkipped;
            var done = job.itemsSynced + job.itemsFailed;
            if (job.status === 'COMPLETED') {
                return job.ordersReceived === 0
                    ? 'Order58 has no orders for these dates.'
                    : 'Completed' + (job.elapsedSeconds !== null ? ' in ' + job.elapsedSeconds + ' s' : '') + '.';
            }
            if (job.status === 'PARTIAL') {
                return 'Finished, but some orders could not be fetched with their details.';
            }
            if (job.status === 'FAILED') {
                return 'The synchronisation stopped.';
            }
            if (job.retryAfter && Date.parse(job.retryAfter) > Date.now()) {
                return 'Order58 asked for a short pause — continuing in '
                    + Math.ceil((Date.parse(job.retryAfter) - Date.now()) / 1000) + ' s…';
            }
            if (job.stage === 'LIST' || job.status === 'PENDING') {
                return 'Fetching orders from Order58…';
            }
            if (total > 0 && done < total) {
                return 'Fetching order details: ' + done + ' of ' + total + '…';
            }
            return 'Saving…';
        };

        var render = function (job) {
            idle.hidden = true;
            live.hidden = false;
            $('[data-aot-scope]').textContent = storeLabel(job.store) + ' · ' + range(job);

            var badge = $('[data-aot-badge]');
            badge.textContent = job.statusLabel;
            badge.className = 'badge ' + (!job.finished ? 'badge--info'
                : (job.status === 'COMPLETED' ? 'badge--success' : (job.status === 'PARTIAL' ? 'badge--warning' : 'badge--error')));
            $('[data-aot-spinner]').hidden = job.finished;
            $('[data-aot-stage]').textContent = stageText(job);

            var fields = dialog.querySelectorAll('[data-aot-field]');
            for (var i = 0; i < fields.length; i++) {
                var name = fields[i].getAttribute('data-aot-field');
                if (Object.prototype.hasOwnProperty.call(job, name)) {
                    fields[i].textContent = String(job[name]);
                }
            }

            var bar = $('[data-aot-bar]');
            var total = job.ordersProcessed - job.itemsSkipped;
            if (job.finished) {
                bar.value = 100;
            } else if (job.stage === 'ITEMS' && total > 0) {
                bar.value = Math.round(((job.itemsSynced + job.itemsFailed) / total) * 100);
            } else {
                bar.removeAttribute('value');
            }

            var message = $('[data-aot-message]');
            message.textContent = job.message || '';
            message.hidden = !job.message;
            message.className = 'alert ' + (job.status === 'FAILED' ? 'alert--error' : 'alert--warning') + ' aot-sync-status__message';

            var failed = $('[data-aot-failed]');
            failed.textContent = '';
            (job.failedOrders || []).forEach(function (f) {
                var li = document.createElement('li');
                li.textContent = '#' + f.order + ' — ' + f.error;
                failed.appendChild(li);
            });
            failed.hidden = !(job.failedOrders && job.failedOrders.length);
            $('[data-aot-done-actions]').hidden = job.status !== 'PARTIAL';
        };

        var listAddress = function (job) {
            // The list, showing this store's Original Orders: where what just arrived is.
            var params = new URLSearchParams(window.location.search);
            ['page', 'order', 'date_from', 'date_to'].forEach(function (k) {
                params.delete(k);
            });
            params.set('source', 'original');
            params.set('store', String(job.store));
            return window.location.pathname + '?' + params.toString();
        };

        var reloadWithNotice = function (job, kind) {
            var message = kind === 'success'
                ? 'Synchronised ' + job.ordersReceived + ' order' + (job.ordersReceived === 1 ? '' : 's') + ' for '
                    + storeLabel(job.store) + ' (' + range(job) + '): ' + job.ordersInserted + ' new, '
                    + job.ordersUpdated + ' updated, ' + job.ordersUnchanged + ' unchanged'
                    + (job.elapsedSeconds !== null ? ' — in ' + job.elapsedSeconds + ' s.' : '.')
                : job.message || 'Synchronised, with problems.';
            try {
                window.sessionStorage.setItem(TOAST_KEY, JSON.stringify({ message: message, kind: kind }));
            } catch (e) {
                // No notice, but the list still reloads.
            }
            window.location.assign(listAddress(job));
        };

        var finish = function (job) {
            if (ended) {
                return;
            }
            ended = true;
            window.clearTimeout(timer);
            render(job);

            if (job.status === 'COMPLETED') {
                // A moment on the final counts, then the list shows what arrived.
                window.setTimeout(function () {
                    if (typeof dialog.close === 'function' && dialog.open) {
                        dialog.close();
                    }
                    reloadWithNotice(job, 'success');
                }, 900);
                return;
            }
            // PARTIAL waits for "Close and show the orders"; FAILED lets the operator try again.
            busy(job.status === 'PARTIAL');
            if (job.status === 'FAILED') {
                current = null;
            }
        };

        var poll = function () {
            if (current === null || ended) {
                return;
            }
            send('GET', jobUrl(current)).then(function (result) {
                if (ended) {
                    return;
                }
                if (result.ok && result.data.job) {
                    render(result.data.job);
                    if (result.data.job.finished) {
                        finish(result.data.job);
                        return;
                    }
                }
                timer = window.setTimeout(poll, POLL_MS);
            }).catch(function () {
                timer = window.setTimeout(poll, POLL_MS * 3);
            });
        };

        var follow = function (job, runIt) {
            current = job.id;
            ended = false;
            busy(true);
            render(job);
            if (runIt) {
                // Long: it runs the whole sync. Its answer is the final state; until then the poll draws
                // progress. A dropped connection (a proxy timeout, say) ends nothing — the poll carries on.
                send('POST', jobUrl(job.id, '/run')).then(function (result) {
                    if (result.ok && result.data.job && result.data.job.finished) {
                        finish(result.data.job);
                    }
                }).catch(function () {});
            }
            timer = window.setTimeout(poll, POLL_MS);
        };

        // The end date follows the start: never before it, never past the supported span, never after
        // today. The server applies the same rule; this only spares a round trip.
        var parse = function (value) {
            return /^\d{4}-\d{2}-\d{2}$/.test(value) ? Date.UTC(+value.slice(0, 4), +value.slice(5, 7) - 1, +value.slice(8, 10)) : null;
        };
        var iso = function (ms) {
            return new Date(ms).toISOString().slice(0, 10);
        };

        from.addEventListener('change', function () {
            var start = parse(from.value);
            if (start === null) {
                to.removeAttribute('min');
                to.max = today;
                return;
            }
            var limit = Math.min(start + (maxDates - 1) * DAY_MS, parse(today));
            to.min = from.value;
            to.max = iso(limit);
            var end = parse(to.value);
            if (end !== null && (end < start || end > limit)) {
                to.value = iso(limit);
            }
        });

        var validate = function () {
            var errors = {};
            if (!store.value) {
                errors.store = 'Choose a store.';
            }
            var start = parse(from.value);
            var end = parse(to.value);
            if (start === null || end === null) {
                errors.dates = 'Choose both a start date and an end date.';
            } else if (end < start) {
                errors.dates = 'End date cannot be before the start date.';
            } else if (end > parse(today)) {
                errors.dates = 'End date cannot be in the future.';
            } else if ((end - start) / DAY_MS + 1 > maxDates) {
                errors.dates = 'Choose at most ' + maxDates + ' calendar dates (both ends count).';
            }
            return errors;
        };

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (submit.disabled) {
                return;
            }
            var errors = validate();
            showErrors(errors);
            if (Object.keys(errors).length > 0) {
                return;
            }

            var body = new FormData(form);
            busy(true);
            idle.hidden = true;
            live.hidden = false;
            $('[data-aot-scope]').textContent = storeLabel(store.value);
            $('[data-aot-stage]').textContent = 'Starting…';
            $('[data-aot-spinner]').hidden = false;

            send('POST', dialog.getAttribute('data-aot-start'), body).then(function (result) {
                if (!result.ok || !result.data.job) {
                    busy(false);
                    live.hidden = true;
                    idle.hidden = false;
                    showErrors(result.data.errors || { form: 'The synchronisation could not be started. Try again.' });
                    return;
                }
                follow(result.data.job, !result.data.joined);
            }).catch(function () {
                busy(false);
                showErrors({ form: 'The synchronisation could not be started. Check the connection and try again.' });
            });
        });

        $('[data-aot-done]').addEventListener('click', function () {
            if (current !== null) {
                send('GET', jobUrl(current)).then(function (result) {
                    reloadWithNotice(result.data.job || { store: store.value }, 'warning');
                });
            }
        });

        // A sync still running when the page opens (started before a reload, or by a colleague) is
        // followed again in the dialog rather than started twice.
        var active = [];
        try {
            active = JSON.parse(dialog.getAttribute('data-aot-active') || '[]');
        } catch (e) {
            active = [];
        }

        document.addEventListener('click', function (event) {
            var opener = event.target instanceof Element ? event.target.closest('[data-practice-dialog-open="' + dialog.id + '"]') : null;
            if (opener && current === null && active.length > 0) {
                var job = active[0];
                store.value = String(job.store);
                store.dispatchEvent(new Event('change', { bubbles: true }));
                send('GET', jobUrl(job.id)).then(function (result) {
                    if (result.ok && result.data.job) {
                        if (result.data.job.finished) {
                            render(result.data.job);
                        } else {
                            follow(result.data.job, false);
                        }
                    }
                });
                active = [];
            }
        });

        // Closing while a sync runs does not stop it; reopening the dialog shows it again.
        dialog.addEventListener('close', function () {
            if (current !== null && !ended) {
                active = [{ id: current, store: Number(store.value) }];
                window.clearTimeout(timer);
                current = null;
                busy(false);
            }
        });
    }

    /* ---- Open Practice Order --------------------------------------------------------------- */

    document.addEventListener('submit', function (event) {
        var form = event.target instanceof Element ? event.target.closest('[data-aot-practice]') : null;
        if (!form) {
            return;
        }
        event.preventDefault();

        var button = form.querySelector('[data-aot-practice-open]');
        var errorBox = document.querySelector('[data-aot-practice-error]');
        var blocked = document.querySelector('[data-aot-practice-blocked]');
        if (errorBox) {
            errorBox.hidden = true;
        }
        if (blocked) {
            blocked.hidden = true;
        }

        // Opened inside the click, or the browser treats it as a popup.
        var tab = window.open('about:blank', '_blank');
        if (tab) {
            try {
                tab.opener = null;
            } catch (e) {
                // Some engines make `opener` read-only; the tab is sent to an address checked below.
            }
        }
        if (button) {
            button.disabled = true;
        }

        var fail = function (message) {
            if (tab) {
                tab.close();
            }
            if (errorBox) {
                errorBox.textContent = message;
                errorBox.hidden = false;
            }
        };

        send('POST', form.action, new FormData(form)).then(function (result) {
            if (button) {
                button.disabled = false;
            }
            var url = result.data.url;
            if (!result.ok || typeof url !== 'string' || url.indexOf('https://') !== 0) {
                fail(result.data.error || 'The Practice Order could not be opened. Try again.');
                return;
            }
            if (tab) {
                tab.location.replace(url);
                return;
            }
            var link = blocked ? blocked.querySelector('[data-aot-practice-link]') : null;
            if (link) {
                link.href = url;
                blocked.hidden = false;
            }
        }).catch(function () {
            if (button) {
                button.disabled = false;
            }
            fail('The Practice Order could not be opened. Check the connection and try again.');
        });
    });

    /* ---- Setting AI Tool ----------------------------------------------------------------------------- */

    // The dialog always opens on the SAVED choice; the model shown follows the selection (read-only), and a
    // provider that is not configured on this server cannot be saved (the server refuses it too).
    var providerSelect = document.querySelector('[data-aot-provider-select]');
    if (providerSelect) {
        var providerForm = providerSelect.form;
        var showProvider = function () {
            var option = providerSelect.options[providerSelect.selectedIndex];
            if (!option) { return; }
            var model = providerForm.querySelector('[data-aot-provider-model]');
            var problem = providerForm.querySelector('[data-aot-provider-problem]');
            var save = providerForm.querySelector('[data-aot-provider-save]');
            var configured = option.getAttribute('data-configured') === '1';
            if (model) { model.textContent = option.getAttribute('data-model') || '—'; }
            if (problem) {
                problem.textContent = configured ? '' : option.textContent.replace(/\s*\(not configured\)\s*$/, '').trim() + ' is not configured on this server. ' + (option.getAttribute('data-problem') || '');
                problem.hidden = configured;
            }
            if (save) { save.disabled = !configured; }
        };
        providerSelect.addEventListener('change', showProvider);
        document.addEventListener('click', function (event) {
            if (!event.target.closest || !event.target.closest('[data-aot-provider-open]')) { return; }
            for (var i = 0; i < providerSelect.options.length; i++) {
                if (providerSelect.options[i].defaultSelected) { providerSelect.selectedIndex = i; }
            }
            showProvider();
        });
        showProvider();
    }
}());

/*
 * Testing Results: View Details opens the attempt's result page in a dialog on this page (`?embed=1`: the same page,
 * without the panel around it). The listing stays where it was (page and scroll); closing empties the frame. The link
 * still works on its own (it is the result page) where scripts do not run.
 */
(function () {
    'use strict';

    var dialog = document.querySelector('[data-aot-result-dialog]');
    if (!dialog || typeof dialog.showModal !== 'function') { return; }
    var frame = dialog.querySelector('[data-aot-result-frame]');
    var loading = dialog.querySelector('[data-aot-result-loading]');
    var error = dialog.querySelector('[data-aot-result-error]');
    var errorText = dialog.querySelector('[data-aot-result-error-text]');
    var fullPage = dialog.querySelector('[data-aot-result-full]');

    function state(isLoading, isError) {
        loading.hidden = !isLoading;
        error.hidden = !isError;
        frame.hidden = isLoading || isError;
    }

    // Why the page did not show, in words the reader (or whoever they ask) can act on — the server's answer, asked
    // once more; the full result page stays one press away.
    function failed() {
        state(false, true);
        if (errorText) { errorText.textContent = 'This result could not be opened here.'; }
        window.fetch(frame.getAttribute('src'), { credentials: 'same-origin', headers: { Accept: 'text/html' } }).then(function (r) {
            if (!errorText || !dialog.open) { return; }
            errorText.textContent = r.status === 404
                ? 'This result is not available to you (it may belong to someone else, or its store is no longer in your practice list).'
                : (r.ok ? 'This result could not be shown in this window.' : 'This result could not be opened (the server answered ' + r.status + ').');
        }).catch(function () { /* offline: the general message stays */ });
    }

    frame.addEventListener('load', function () {
        if (!dialog.open || frame.getAttribute('src') === 'about:blank') { return; }
        var ok = false;
        try { ok = !!(frame.contentDocument && frame.contentDocument.querySelector('[data-aot]')); } catch (e) { ok = false; }
        if (ok) { state(false, false); } else { failed(); }
    });

    document.addEventListener('click', function (event) {
        var link = event.target instanceof Element ? event.target.closest('[data-aot-result-open]') : null;
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) { return; }
        event.preventDefault();
        if (dialog.open) { return; }
        state(true, false);
        if (fullPage) { fullPage.setAttribute('href', link.getAttribute('href')); }
        frame.setAttribute('src', link.getAttribute('data-aot-result-open'));
        dialog.showModal();
    });

    // Closing (the button or Esc) empties the frame, so nothing of the result keeps running behind the listing.
    var empty = function () { frame.setAttribute('src', 'about:blank'); };
    dialog.querySelector('[data-aot-result-close]').addEventListener('click', function () { empty(); dialog.close(); });
    dialog.addEventListener('close', empty);
}());

/*
 * Training call recordings on the result page (administrators): the playback-speed choice next to each player.
 * The player itself is the browser's (play/pause, time, length, seek, volume); playing one call pauses the others.
 */
(function () {
    'use strict';
    var players = document.querySelectorAll('[data-aot-recording-player]');
    if (!players.length) { return; }
    Array.prototype.forEach.call(players, function (audio) {
        var call = audio.closest('[data-aot-recording-call]');
        var speed = call ? call.querySelector('[data-aot-recording-speed]') : null;
        if (speed) {
            speed.addEventListener('change', function () { audio.playbackRate = Number(speed.value) || 1; });
            audio.addEventListener('ratechange', function () { if (String(audio.playbackRate) !== speed.value) { speed.value = String(audio.playbackRate); } });
        }
        audio.addEventListener('play', function () {
            Array.prototype.forEach.call(players, function (other) { if (other !== audio && !other.paused) { other.pause(); } });
        });
    });
}());

/*
 * An order's training results (administrators only — the column and popups exist for nobody else): the Recording
 * column's play button opens that attempt's recorded calls in a popup on this page, with the result page's players
 * (wired above: speed, one plays at a time). They load only when opened; closing the popup stops playback.
 */
(function () {
    'use strict';
    var dialogs = document.querySelectorAll('[data-aot-rec-dialog]');
    if (!dialogs.length) { return; }
    Array.prototype.forEach.call(dialogs, function (dialog) {
        var close = dialog.querySelector('[data-aot-rec-close]');
        if (close) { close.addEventListener('click', function () { dialog.close(); }); }
        dialog.addEventListener('close', function () {
            Array.prototype.forEach.call(dialog.querySelectorAll('audio'), function (audio) { audio.pause(); });
        });
    });
    document.addEventListener('click', function (event) {
        var button = event.target instanceof Element ? event.target.closest('[data-aot-rec-open]') : null;
        if (!button) { return; }
        var dialog = document.getElementById(button.getAttribute('data-aot-rec-open') || '');
        if (!dialog || typeof dialog.showModal !== 'function' || dialog.open) { return; }
        Array.prototype.forEach.call(dialog.querySelectorAll('audio'), function (audio) {
            if (audio.getAttribute('preload') === 'none') { audio.setAttribute('preload', 'metadata'); audio.load(); }
        });
        dialog.showModal();
    });
}());
