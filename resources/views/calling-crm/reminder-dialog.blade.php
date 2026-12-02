<style>
    #call-reminder-dialog {
        position: fixed;
        inset: 0;
        width: min(440px, calc(100% - 32px));
        max-height: calc(100vh - 32px);
        margin: auto;
        padding: 22px;
        overflow: auto;
        border: 1px solid #dce4f3;
        border-radius: 14px;
        background: #fff;
        color: #101936;
        box-shadow: 0 18px 55px #14284a42;
    }

    #call-reminder-dialog::backdrop { background: #10193675; }
    #call-reminder-dialog h2 { margin: 0; }
    #call-reminder-dialog .reminder-fields { display: grid; gap: 13px; margin-top: 16px; }
    #call-reminder-dialog label { display: grid; gap: 5px; font-weight: 600; }
    #call-reminder-dialog input,
    #call-reminder-dialog textarea {
        width: 100%;
        padding: 8px 10px;
        border: 1px solid #c9d4e6;
        border-radius: 8px;
        background: #fff;
        font: inherit;
    }
    #call-reminder-dialog .reminder-actions { display: flex; justify-content: flex-end; gap: 8px; }
    #call-reminder-dialog .reminder-error { color: #a91a31; }
    .call-reminder-confirmation:not(:empty) { margin-top: 8px; color: #166534; font-weight: 600; }
</style>

<p class="call-reminder-confirmation" data-reminder-confirmation role="status"></p>

<dialog id="call-reminder-dialog" aria-labelledby="call-reminder-title">
    <h2 id="call-reminder-title">Set Reminder</h2>
    <p class="cr-subtitle" data-reminder-lead></p>

    <form class="reminder-fields" method="post">
        @csrf

        <label>
            Reminder Message
            <textarea name="message" rows="3" maxlength="500" required autofocus></textarea>
        </label>

        <label>
            Date &amp; Time (IST)
            <input type="datetime-local" name="remind_at" required>
        </label>

        <p class="reminder-error" data-reminder-error role="alert" hidden></p>

        <div class="reminder-actions">
            <button type="button" class="cr-button" data-reminder-close>Cancel</button>
            <button type="submit" class="cr-button cr-primary">Save Reminder</button>
        </div>
    </form>
</dialog>

<script>
(() => {
    const dialog = document.getElementById('call-reminder-dialog');
    const report = dialog.closest('.calling-report');
    const form = dialog.querySelector('form');
    const lead = dialog.querySelector('[data-reminder-lead]');
    const error = dialog.querySelector('[data-reminder-error]');
    const save = form.querySelector('[type="submit"]');
    const cancel = dialog.querySelector('[data-reminder-close]');
    const confirmation = report.querySelector('[data-reminder-confirmation]');
    let trigger;

    report.addEventListener('click', event => {
        const button = event.target.closest('[data-set-call-reminder]');
        if (!button) return;

        trigger = button;
        form.reset();
        form.action = button.dataset.reminderUrl;
        lead.textContent = button.dataset.leadName;
        error.hidden = true;
        confirmation.textContent = '';
        dialog.showModal();
    });

    cancel.addEventListener('click', () => dialog.close());

    dialog.addEventListener('cancel', event => {
        if (save.disabled) event.preventDefault();
    });

    dialog.addEventListener('close', () => trigger?.focus());

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (save.disabled) return;

        save.disabled = true;
        cancel.disabled = true;
        error.hidden = true;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: new FormData(form),
            });

            const data = await response.json().catch(() => ({}));

            if (!response.ok) {
                throw new Error(data.message || 'Unable to save the reminder. Please try again.');
            }

            dialog.close();
            confirmation.textContent = data.message;
            confirmation.scrollIntoView({ block: 'nearest' });
        } catch (exception) {
            error.textContent = exception.message;
            error.hidden = false;
        } finally {
            save.disabled = false;
            cancel.disabled = false;
        }
    });
})();
</script>