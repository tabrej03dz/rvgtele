@if(auth()->check() && auth()->user()->is_active && auth()->user()->can('renewal-leads.view'))
    <style>
        #rwr-dialog {
            border: 0;
            border-radius: 14px;
            padding: 0;
            width: min(94vw,680px);
            max-height: 90vh;
            color: #1e293b;
            box-shadow: 0 18px 60px #0005;
        }

        #rwr-dialog::backdrop {
            background: #0f172a88;
        }

        #rwr-dialog .rwr-body {
            padding: 18px;
            display: grid;
            gap: 12px;
        }

        #rwr-dialog .rwr-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        #rwr-dialog .rwr-title {
            font-size: 20px;
            font-weight: 750;
        }

        #rwr-dialog .rwr-muted {
            font-size: 12px;
            color: #64748b;
        }

        #rwr-dialog .rwr-box {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 10px;
            overflow-wrap: anywhere;
            white-space: pre-wrap;
        }

        #rwr-dialog .rwr-packages {
            display: grid;
            grid-template-columns: repeat(auto-fit,minmax(215px,1fr));
            gap: 8px;
            max-height: 260px;
            overflow: auto;
        }

        #rwr-dialog button {
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            padding: 8px 12px;
            cursor: pointer;
            background: white;
        }

        #rwr-dialog button:disabled {
            opacity: .5;
            cursor: wait;
        }

        #rwr-dialog .rwr-primary {
            background: #4f46e5;
            color: white;
            border-color: #4f46e5;
        }

        #rwr-dialog .rwr-error {
            color: #b91c1c;
            font-size: 12px;
        }
    </style>

    <dialog id="rwr-dialog" aria-labelledby="rwr-title">
        <div class="rwr-body">
            <div class="rwr-head">
                <div>
                    <div id="rwr-title" class="rwr-title">
                        Renewal Call Reminder
                    </div>
                    <div id="rwr-date" class="rwr-muted">
                    </div>
                </div>
                <button type="button" data-rwr-dismiss aria-label="Dismiss reminder">
                    ×
                </button>
            </div>
            <div class="rwr-box">
                <strong id="rwr-name">
                </strong>
                <div id="rwr-mobile">
                </div>
                <div class="rwr-muted" id="rwr-location">
                </div>
                <div class="rwr-muted" id="rwr-status">
                </div>
            </div>
            <div class="rwr-box">
                <strong>
                    Reminder Message
                </strong>
                <div id="rwr-message">
                </div>
            </div>
            <strong id="rwr-package-title">
                Customer Packages
            </strong>
            <div class="rwr-packages" id="rwr-packages">
            </div>
            <div class="rwr-error" id="rwr-error" role="alert">
            </div>
            <button type="button" class="rwr-primary" data-rwr-dismiss>
                Dismiss Reminder
            </button>
        </div>
    </dialog>
    <script>
        (() => {
            const dialog = document.getElementById("rwr-dialog");
            if (!dialog)
                return;
            const dueUrl = @json(route('renewal-web-reminders.due'));
            const dismissTemplate = @json(route('renewal-web-reminders.dismiss',['reminder'=>'__ID__']));
            const csrf = @json(csrf_token());
            const $ = id => document.getElementById(id);
            let current = null, loading = false, dismissing = false;
            const dismissed = new Set();
            function text(id, value) {
                $(id).textContent = value ?? "\u2014";
            }
            function element(tag, value, cls) {
                const e = document.createElement(tag);
                if (cls)
                    e.className = cls;
                e.textContent = value;
                return e;
            }
            function render(reminder) {
                const lead = reminder.lead_details || {};
                text("rwr-name", lead.business_name || lead.name || reminder.lead_name);
                text("rwr-mobile", lead.mobile || "\u2014");
                text("rwr-location", [lead.city, lead.state].filter(Boolean).join(", ") || "\u2014");
                text("rwr-status", "Call Status: " + String(lead.call_status || "\u2014").replaceAll("_", " "));
                text("rwr-date", [reminder.formatted_date, reminder.formatted_time, "IST"].filter(Boolean).join(" \u00B7 "));
                text("rwr-message", reminder.message);
                text("rwr-error", "");
                const packages = Array.isArray(lead.packages) ? lead.packages : [];
                text("rwr-package-title", "Customer Packages (" + packages.length + ")");
                const area = $("rwr-packages");
                area.replaceChildren();
                for (const p of packages) {
                    const card = element("div", "", "rwr-box");
                    card.append(element("strong", p.package_name || "Package"), element("div", "Status: " + (p.display_status || "Unknown")), element("div", "Start: " + (p.start_date || "\u2014"), "rwr-muted"), element("div", "Expiry: " + (p.expiry_date || "\u2014")), element("div", "Price: " + (p.package_price == null ? "\u2014" : "\u20B9" + p.package_price)), element("div", "Selling Price: " + (p.selling_price == null ? "\u2014" : "\u20B9" + p.selling_price)));
                    if (p.package_description)
                        card.append(element("div", p.package_description, "rwr-muted"));
                    area.append(card);
                }
                if (!packages.length)
                    area.append(element("div", "No packages available.", "rwr-muted"));
            }
            async function poll() {
                if (loading || current || dialog.open || document.hidden || document.querySelector("dialog[open]"))
                    return;
                loading = true;
                try {
                    const res = await fetch(dueUrl, {
                        credentials: "same-origin",
                        cache: "no-store",
                        headers: {
                            Accept: "application/json",
                            "X-Requested-With": "XMLHttpRequest"
                        }
                    });
                    if (!res.ok)
                        return;
                    const json = await res.json();
                    if (document.hidden || document.querySelector("dialog[open]") || current)
                        return;
                    const next = (json.reminders || []).find(r => !dismissed.has(String(r.id)));
                    if (!next)
                        return;
                    render(next);
                    current = next;
                    dialog.showModal();
                }
                catch (e) {
                    console.warn("Renewal reminder check failed", e);
                }
                finally {
                    loading = false;
                }
            }
            async function dismiss() {
                if (!current || dismissing)
                    return;
                dismissing = true;
                const buttons = dialog.querySelectorAll("[data-rwr-dismiss]");
                buttons.forEach(b => b.disabled = true);
                text("rwr-error", "");
                try {
                    const res = await fetch(dismissTemplate.replace("__ID__", encodeURIComponent(current.id)), {
                        method: "POST",
                        credentials: "same-origin",
                        headers: {
                            Accept: "application/json",
                            "X-CSRF-TOKEN": csrf,
                            "X-Requested-With": "XMLHttpRequest"
                        }
                    });
                    const json = await res.json().catch(() => ({}));
                    if (!res.ok || !json.success)
                        throw new Error(json.message || "Unable to dismiss reminder. Please retry.");
                    dismissed.add(String(current.id));
                    current = null;
                    dialog.close();
                }
                catch (e) {
                    text("rwr-error", e.message);
                }
                finally {
                    dismissing = false;
                    buttons.forEach(b => b.disabled = false);
                    if (!current)
                        poll();
                }
            }
            dialog.querySelectorAll("[data-rwr-dismiss]").forEach(b => b.addEventListener("click", dismiss));
            dialog.addEventListener("cancel", e => {
                e.preventDefault();
                dismiss();
            });
            document.addEventListener("visibilitychange", () => {
                if (!document.hidden)
                    poll();
            });
            poll();
            setInterval(poll, 30000);
        })();
    </script>

@endif
