<style>
    #call-reminder-dialog {
        position: fixed;
        inset: 0;
        width: min(720px, calc(100% - 32px));
        box-sizing: border-box;
        max-height: calc(100vh - 32px);
        margin: auto;
        padding: 28px;
        overflow: auto;
        border: 1px solid #dce4f3;
        border-radius: 14px;
        background: #fff;
        color: #101936;
        box-shadow: 0 18px 55px #14284a42;
    }

    #call-reminder-dialog::backdrop { background: #10193675; }
    #call-reminder-dialog h2 { margin: 0; font-size: 23px; font-weight: 700; }
    #call-reminder-dialog .reminder-summary { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; margin:16px 0; }
    #call-reminder-dialog .reminder-summary > div { background:#f8fafc; border:1px solid #e2e8f0; border-radius:9px; padding:12px; min-width:0; }
    #call-reminder-dialog .reminder-summary small { display:block; color:#64748b; font-size:11px; }
    #call-reminder-dialog .reminder-summary strong { display:block; font-size:14px; overflow-wrap:anywhere; white-space:normal; }
    @media(max-width:540px) { #call-reminder-dialog {padding:16px;} #call-reminder-dialog .reminder-summary {grid-template-columns:1fr;} }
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
    <h2 id="call-reminder-title">Add Feedback</h2>
    <div class="reminder-summary">
        <div><small>Lead / Business</small><strong data-reminder-lead></strong></div>
        <div><small>Lead ID</small><strong data-reminder-value="leadId"></strong></div>
        <div><small>Mobile Number</small><strong data-reminder-value="leadMobile"></strong></div>
        <div><small>Category</small><strong data-reminder-value="leadCategory"></strong></div>
        <div><small>Calling Employee</small><strong data-reminder-value="leadEmployee"></strong></div>
        <div><small>Selected Call Status</small><strong data-reminder-value="leadStatus"></strong></div>
    </div>

    <form class="reminder-fields" method="post">
        @csrf

        <label>
            Feedback
            <textarea name="message" rows="5" maxlength="500" required autofocus></textarea>
        </label>

        <label>
            Follow-up date &amp; time (IST, optional)
            <input type="datetime-local" name="remind_at">
        </label>

        <p class="reminder-error" data-reminder-error role="alert" hidden></p>

        <div class="reminder-actions">
            <button type="button" class="cr-button" data-reminder-close>Cancel</button>
            <button type="submit" class="cr-button cr-primary">Save Feedback</button>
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
        lead.textContent = button.dataset.leadName || '—';
        dialog.querySelectorAll('[data-reminder-value]').forEach(field => {
            field.textContent = button.dataset[field.dataset.reminderValue] || '—';
        });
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
                throw new Error(data.message || 'Unable to save feedback. Please try again.');
            }

            dialog.close();
            const saved = data.data;

            report.querySelectorAll('[data-lead-feedback]').forEach(cell => {
                if (cell.dataset.leadFeedback === String(saved.lead_id)) {
                    cell.textContent = saved.message;
                }
            });
            report.dispatchEvent(new CustomEvent('calling-crm:feedback-saved', {
                detail: { leadId: String(saved.lead_id) },
            }));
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