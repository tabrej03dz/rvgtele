<style>
    #call-reminder-alerts { position:fixed; right:20px; bottom:20px; z-index:60; display:grid; gap:12px; width:min(540px, calc(100% - 40px)); max-height:80vh; overflow:auto; }
    #call-reminder-alerts:empty { display:none; }
    #call-reminder-alerts article { padding:22px; border:1px solid #dce4f3; border-left:5px solid #4f46e5; border-radius:16px; background:#fff; color:#101936; box-shadow:0 8px 28px #10193630; }
    #call-reminder-alerts .cr-alert-label { font-size:12px; font-weight:700; color:#4f46e5; text-transform:uppercase; letter-spacing:.06em; }
    #call-reminder-alerts strong { display:block; font-size:21px; line-height:1.35; overflow-wrap:anywhere; margin:6px 0; }
    #call-reminder-alerts .cr-alert-time { font-size:12px; color:#64748b; }
    #call-reminder-alerts .cr-alert-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; padding:14px; margin:16px 0; background:#f5f7fc; border-radius:10px; }
    #call-reminder-alerts .cr-alert-grid span { display:block; font-size:12px; color:#64748b; }
    #call-reminder-alerts .cr-alert-grid b { display:block; font-size:14px; font-weight:600; overflow-wrap:anywhere; }
    #call-reminder-alerts p { margin:6px 0 16px; padding:12px; background:#eef2ff; border-radius:8px; white-space:pre-wrap; overflow-wrap:anywhere; font-size:15px; }
    #call-reminder-alerts .cr-alert-actions { display:flex; flex-wrap:wrap; gap:10px; }
    #call-reminder-alerts .call-reminder-lead-link, #call-reminder-alerts button { display:inline-flex; justify-content:center; align-items:center; border-radius:8px; padding:10px 18px; font-size:14px; font-weight:600; text-decoration:none; cursor:pointer; }
    #call-reminder-alerts .call-reminder-lead-link { flex:1; background:#4f46e5; color:white; }
    #call-reminder-alerts button { border:1px solid #cbd5e1; color:#3730a3; background:white; }
    #call-reminder-alerts button:disabled { opacity:.6; cursor:wait; }
    @media(max-width:480px) { #call-reminder-alerts {right:10px;bottom:10px;width:calc(100% - 20px);} #call-reminder-alerts article {padding:16px;} }
</style>

<div id="call-reminder-alerts"
    role="region"
    aria-label="Call reminders"
    aria-live="polite"
    data-url="{{ route('calling-crm.reminders.due') }}"
    data-token="{{ csrf_token() }}"></div>

<script>
(() => {
    const panel = document.getElementById('call-reminder-alerts');
    const displayed = new Map();
    let refreshing = false;
    let timer;

    function showReminder(reminder) {
        const alert = document.createElement('article');
        const title = document.createElement('strong');
        const message = document.createElement('p');
        const dismiss = document.createElement('button');

        const label = document.createElement('div');
        label.className = 'cr-alert-label';
        label.textContent = 'Call Reminder';
        title.textContent = reminder.lead_details?.name || reminder.lead_name || 'Lead';
        const time = document.createElement('div');
        time.className = 'cr-alert-time';
        time.textContent = reminder.due_at || '';
        alert.append(label, title, time);

        if (reminder.lead_details) {
            const lead = reminder.lead_details;
            const grid = document.createElement('div');
            grid.className = 'cr-alert-grid';
            const fields = [
                ['Lead ID', lead.id], ['Mobile Number', lead.mobile],
                ['Category', lead.category], ['City / State', lead.location],
                ['Assigned Employee', lead.employee],
                ['Call Status', String(lead.call_status || 'Pending').replaceAll('_', ' ')],
            ];
            for (const [key, value] of fields) {
                const cell = document.createElement('div');
                const name = document.createElement('span');
                const detail = document.createElement('b');
                name.textContent = key;
                detail.textContent = value ?? '—';
                if (detail.textContent === '') detail.textContent = '—';
                cell.append(name, detail);
                grid.appendChild(cell);
            }
            alert.appendChild(grid);
        }
        const noteLabel = document.createElement('div');
        noteLabel.className = 'cr-alert-label';
        noteLabel.textContent = 'Reminder Message';
        message.textContent = reminder.message || '—';
        alert.append(noteLabel, message);
        const actions = document.createElement('div');
        actions.className = 'cr-alert-actions';
        if (reminder.lead_url) {
            const link = document.createElement('a');
            link.className = 'call-reminder-lead-link';
            link.href = reminder.lead_url;
            link.textContent = 'Open Lead →';
            actions.appendChild(link);
        }

        dismiss.type = 'button';
        dismiss.textContent = 'Dismiss';

        dismiss.addEventListener('click', async () => {
            dismiss.disabled = true;

            try {
                const response = await fetch(reminder.dismiss_url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': panel.dataset.token,
                    },
                });

                if (!response.ok) throw new Error();

                displayed.delete(reminder.id);
                alert.remove();
                refresh();
            } catch {
                dismiss.textContent = 'Retry dismiss';
                dismiss.disabled = false;
            }
        });

        actions.appendChild(dismiss);
        alert.appendChild(actions);
        displayed.set(reminder.id, alert);
        panel.appendChild(alert);
    }

    async function refresh() {
        if (document.hidden || refreshing) return;
        refreshing = true;

        try {
            const response = await fetch(panel.dataset.url, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });

            if (response.status === 401 || response.status === 403) {
                window.clearInterval(timer);
                document.removeEventListener('visibilitychange', refresh);
                return;
            }

            if (!response.ok) return;

            const { reminders } = await response.json();
            const dueIds = new Set(reminders.map(reminder => reminder.id));

            for (const [id, alert] of displayed) {
                if (!dueIds.has(id)) {
                    alert.remove();
                    displayed.delete(id);
                }
            }

            for (const reminder of reminders) {
                if (!displayed.has(reminder.id)) showReminder(reminder);
            }
        } catch {
            // A temporary failure is retried on the next poll.
        } finally {
            refreshing = false;
        }
    }

    timer = window.setInterval(refresh, 30_000);
    document.addEventListener('visibilitychange', refresh);
    refresh();
})();
</script>