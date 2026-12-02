<style>
    #call-reminder-alerts {
        position: fixed;
        right: 16px;
        bottom: 16px;
        z-index: 60;
        display: grid;
        gap: 8px;
        width: min(350px, calc(100% - 32px));
        max-height: 60vh;
        overflow: auto;
    }

    #call-reminder-alerts:empty { display: none; }

    #call-reminder-alerts article {
        padding: 12px 14px;
        border: 1px solid #dce4f3;
        border-left: 4px solid #4f46e5;
        border-radius: 10px;
        background: #fff;
        color: #101936;
        box-shadow: 0 4px 14px #10193624;
    }

    #call-reminder-alerts p {
        margin: 4px 0 6px;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
    }

    #call-reminder-alerts button { font-weight: 600; color: #3730a3; }


    #call-reminder-alerts .call-reminder-lead-link {
        display: block;
        margin-bottom: 8px;
        border-radius: 4px;
        color: inherit;
        text-decoration: none;
    }

    #call-reminder-alerts .call-reminder-open-label {
        color: #3730a3;
        font-weight: 600;
    }

    #call-reminder-alerts .call-reminder-lead-link:hover .call-reminder-open-label {
        text-decoration: underline;
    }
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

        title.textContent = 'Call Reminder · ' + reminder.lead_name;
        message.textContent = reminder.message;

        if (reminder.lead_url) {
            const link = document.createElement('a');
            link.className = 'call-reminder-lead-link';
            link.href = reminder.lead_url;

            const action = document.createElement('span');
            action.className = 'call-reminder-open-label';
            action.textContent = 'Open Lead →';

            link.append(title, message, action);
            alert.appendChild(link);
        } else {
            alert.append(title, message);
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

        alert.appendChild(dismiss);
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