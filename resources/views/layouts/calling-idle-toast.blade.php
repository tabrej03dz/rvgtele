@if(auth()->user()?->is_active
    && (int) auth()->user()->hrms_id > 0
    && auth()->user()->hasAnyRole(config('call_idle_reminders.roles', []))
    && !session()->has('impersonator_id'))
    <style>
        #crmIdleToast[hidden] { display: none !important; }

        #crmIdleToast {
            flex: 1 1 0%;
            max-width: 520px;
            min-width: 0;
            margin-inline: auto;
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 12px;
            background: #fff7ed;
            border: 1px solid #fed7aa;
            border-left: 4px solid #ea580c;
            border-radius: 10px;
            color: #9a3412;
            box-shadow: 0 4px 16px rgba(154, 52, 18, .08);
        }

        #crmIdleToast .crm-idle-icon {
            display: grid;
            place-items: center;
            flex: 0 0 32px;
            width: 32px;
            height: 32px;
            background: #ffedd5;
            color: #c2410c;
            border-radius: 8px;
        }

        #crmIdleToast .crm-idle-title {
            display: block;
            font-size: 12px;
            font-weight: 700;
            line-height: 1.35;
        }

        #crmIdleToast .crm-idle-message {
            font-size: 12px;
            line-height: 1.45;
            overflow-wrap: anywhere;
        }

        /* Keep all three header sections on the same horizontal row. */
        #crmMain > header:has(> #crmIdleToast:not([hidden])) {
            flex-wrap: nowrap;
            gap: 10px;
        }

        #crmMain > header:has(> #crmIdleToast:not([hidden])) > div:first-of-type {
            min-width: 0;
        }

        #crmMain > header:has(> #crmIdleToast:not([hidden])) > div:last-of-type {
            flex-shrink: 0;
        }

        /* Fit the message into the middle space, even with the sidebar open. */
        @media (max-width: 1279px) {
            #crmIdleToast {
                gap: 6px;
                padding: 6px 8px;
            }

            #crmIdleToast .crm-idle-icon {
                flex-basis: 24px;
                width: 24px;
                height: 24px;
            }

            #crmIdleToast .crm-idle-message {
                font-size: 11px;
                line-height: 1.35;
            }
        }

        @media (max-width: 767px) {
            #crmMain > header:has(> #crmIdleToast:not([hidden])) {
                gap: 5px;
            }

            #crmIdleToast {
                padding: 5px 6px;
                border-left-width: 3px;
            }

            #crmIdleToast .crm-idle-icon {
                display: none;
            }

            #crmIdleToast .crm-idle-title,
            #crmIdleToast .crm-idle-message {
                font-size: 10px;
            }
        }
    </style>

    <div id="crmIdleToast" role="status" aria-live="polite" hidden>
        <span class="crm-idle-icon" aria-hidden="true">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="9"></circle>
                <path d="M12 7v5l3 2"></path>
            </svg>
        </span>
        <div class="min-w-0">
            <span class="crm-idle-title">Calling Reminder</span>
            <div id="crmIdleToastMessage" class="crm-idle-message"></div>
        </div>
    </div>

    <script>
        (() => {
            const toast = document.getElementById('crmIdleToast');
            const message = document.getElementById('crmIdleToastMessage');
            if (!toast || !message) return;

            const url = {{ \Illuminate\Support\Js::from(route('calling-idle-toast.status')) }};
            let timer;
            let pending = false;

            const refresh = async () => {
                if (pending) return;
                pending = true;
                clearTimeout(timer);

                try {
                    if (document.visibilityState === 'hidden') return;

                    const response = await fetch(url, {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { Accept: 'application/json' },
                        signal: AbortSignal.timeout(8000),
                    });

                    if (!response.ok) throw new Error('Unable to check call activity.');

                    const data = await response.json();
                    const minutes = Number(data.idle_minutes);

                    if (data.show === true && Number.isFinite(minutes) && minutes >= 10) {
                        const duration = minutes >= 60
                            ? Math.floor(minutes / 60) + ' घंटे ' + minutes % 60 + ' मिनट'
                            : minutes + ' मिनट';
                        const text = 'आपने पिछले ' + duration + ' से कोई कॉल नहीं किया है। कृपया assigned leads पर कॉल करें।';

                        if (message.textContent !== text) message.textContent = text;
                        toast.hidden = false;
                    } else {
                        toast.hidden = true;
                    }
                } catch {
                    // Do not show a stale warning when activity could not be verified.
                    toast.hidden = true;
                } finally {
                    pending = false;
                    timer = setTimeout(refresh, 30000);
                }
            };

            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') refresh();
            });
            window.addEventListener('focus', refresh);
            refresh();
        })();
    </script>
@endif
