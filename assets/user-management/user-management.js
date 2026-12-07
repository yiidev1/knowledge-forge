/*
 * User Management: the "Login as User" confirmation dialog. Each row's button carries the address to post to
 * and the username and role to show; nothing here decides anything — the server re-checks the account with
 * Order58 when the form is submitted. Inert on every page without the dialog.
 */
(function () {
    'use strict';

    /*
     * Sync Users. The press posts the form with fetch (same CSRF field) and waits for the sync, which the
     * server runs right away; meanwhile the button shows the spinner and stays disabled, so a second click
     * cannot post. Success reloads this same list (filters and page kept) with the result; a failure, or a
     * sync already in progress, shows the message and re-enables the button.
     */
    var syncForm = document.querySelector('[data-um-sync-form]');
    if (syncForm && window.fetch && window.FormData) {
        var syncButton = syncForm.querySelector('[data-um-sync-button]');
        var syncIcon = syncButton.querySelector('.um-sync-btn__icon');
        var syncSpinner = syncButton.querySelector('.um-spinner');
        var syncLabel = syncButton.querySelector('[data-um-sync-label]');
        var syncStatus = document.querySelector('[data-um-sync]');
        var syncError = document.querySelector('[data-um-sync-error]');
        var busy = function (on) {
            syncButton.disabled = on;
            syncButton.setAttribute('aria-busy', on ? 'true' : 'false');
            syncIcon.hidden = on;
            syncSpinner.hidden = !on;
            syncLabel.textContent = on ? 'Syncing Users…' : 'Sync Users';
            if (syncStatus) { syncStatus.hidden = !on; }
        };
        syncForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (syncButton.disabled) {
                return;
            }
            if (syncError) { syncError.hidden = true; }
            busy(true);
            fetch(syncForm.getAttribute('action'), {
                method: 'POST',
                body: new FormData(syncForm),
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            })
                .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'The user sync could not be completed (HTTP ' + r.status + ').' }; }); })
                .then(function (out) {
                    if (out.ok && out.redirect) {
                        window.location.replace(out.redirect);
                        return;
                    }
                    busy(false);
                    if (syncError) { syncError.textContent = out.message || 'The user sync failed.'; syncError.hidden = false; }
                })
                .catch(function () {
                    busy(false);
                    if (syncError) { syncError.textContent = 'The user sync could not be reached. Check the connection and try again.'; syncError.hidden = false; }
                });
        });
    }

    var dialog = document.querySelector('[data-um-dialog]');
    if (!dialog || typeof dialog.showModal !== 'function') {
        return;
    }

    var form = dialog.querySelector('[data-um-form]');
    var username = dialog.querySelector('[data-um-confirm-username]');
    var role = dialog.querySelector('[data-um-confirm-role]');
    var status = dialog.querySelector('[data-um-confirm-status]');
    var submit = dialog.querySelector('[data-um-confirm]');

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-um-impersonate]');
        if (button) {
            form.setAttribute('action', button.getAttribute('data-um-action'));
            username.textContent = button.getAttribute('data-um-username');
            role.textContent = button.getAttribute('data-um-role');
            status.textContent = button.getAttribute('data-um-status');
            submit.disabled = false;
            dialog.showModal();
            return;
        }

        if (event.target.closest('[data-um-close]')) {
            dialog.close();
        }
    });

    // One submission per confirmation: a double click must not post twice.
    form.addEventListener('submit', function () {
        submit.disabled = true;
    });
})();
