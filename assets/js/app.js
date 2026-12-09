/**
 * MedCore Practice - Client-side UI behaviors & Theme management
 */
document.addEventListener('DOMContentLoaded', () => {
    const body = document.body;
    const html = document.documentElement;
    const sidebarToggle = document.getElementById('sidebarToggle');
    const sidebarBackdrop = document.getElementById('sidebarBackdrop');

    // Theme management (Light / Dark with localStorage persistence)
    const themeToggleBtn = document.getElementById('themeToggle');
    const themeToggleIcon = document.getElementById('themeToggleIcon');

    const syncThemeIcon = (theme) => {
        if (!themeToggleIcon) return;
        themeToggleIcon.className = theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars';
    };

    const currentTheme = html.getAttribute('data-theme') || 'light';
    syncThemeIcon(currentTheme);

    if (themeToggleBtn) {
        themeToggleBtn.addEventListener('click', () => {
            const active = html.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
            const next = active === 'dark' ? 'light' : 'dark';
            html.setAttribute('data-theme', next);
            html.setAttribute('data-bs-theme', next);
            try {
                localStorage.setItem('dpms_theme', next);
            } catch (e) {}
            syncThemeIcon(next);
            document.dispatchEvent(new CustomEvent('dpms:themechange', { detail: { theme: next } }));
        });
    }

    // Responsive & collapsible sidebar toggle
    if (sidebarToggle) {
        sidebarToggle.addEventListener('click', () => {
            if (window.innerWidth < 992) {
                body.classList.toggle('sidebar-open');
            } else {
                body.classList.toggle('sidebar-collapsed');
            }
        });
    }

    if (sidebarBackdrop) {
        sidebarBackdrop.addEventListener('click', () => {
            body.classList.remove('sidebar-open');
        });
    }

    // Password visibility toggle buttons
    document.querySelectorAll('[data-toggle-password]').forEach((button) => {
        button.addEventListener('click', () => {
            const targetId = button.getAttribute('data-toggle-password');
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) return;

            const icon = button.querySelector('i');
            if (input.type === 'password') {
                input.type = 'text';
                if (icon) {
                    icon.classList.remove('bi-eye');
                    icon.classList.add('bi-eye-slash');
                }
            } else {
                input.type = 'password';
                if (icon) {
                    icon.classList.remove('bi-eye-slash');
                    icon.classList.add('bi-eye');
                }
            }
        });
    });

    // Accessible Bootstrap confirmation dialog for destructive/critical actions
    const confirmModalEl = document.getElementById('confirmActionModal');
    const confirmMsgEl = document.getElementById('confirmActionMessage');
    const confirmProceedBtn = document.getElementById('confirmActionProceed');
    let pendingForm = null;

    if (confirmModalEl && confirmMsgEl && confirmProceedBtn && window.bootstrap) {
        const confirmModal = bootstrap.Modal.getOrCreateInstance(confirmModalEl);

        document.querySelectorAll('form[data-confirm]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (form.getAttribute('data-confirmed') === 'true') {
                    return;
                }
                event.preventDefault();
                pendingForm = form;
                confirmMsgEl.textContent = form.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
                const btnVariant = form.getAttribute('data-confirm-variant') || 'primary';
                confirmProceedBtn.className = `btn btn-${btnVariant} btn-sm`;
                confirmModal.show();
            });
        });

        confirmProceedBtn.addEventListener('click', () => {
            if (!pendingForm) return;
            const formToSubmit = pendingForm;
            pendingForm = null;
            formToSubmit.setAttribute('data-confirmed', 'true');
            confirmModal.hide();
            formToSubmit.submit();
        });
    }

    // Dynamic appointment slot loader
    const doctorSelect = document.getElementById('booking_doctor_id');
    const dateInput = document.getElementById('booking_date');
    const slotContainer = document.getElementById('slotPickerContainer');

    const loadSlots = async () => {
        if (!doctorSelect || !dateInput || !slotContainer) return;
        const endpoint = slotContainer.getAttribute('data-slots-endpoint');
        const doctorId = doctorSelect.value;
        const dateVal = dateInput.value;
        if (!endpoint || !doctorId || !dateVal) return;

        slotContainer.innerHTML = '<div class="text-muted small py-3 text-center"><span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Loading available slots...</div>';

        try {
            const reqUrl = `${endpoint}?doctor_id=${encodeURIComponent(doctorId)}&date=${encodeURIComponent(dateVal)}`;
            const resp = await fetch(reqUrl, { credentials: 'same-origin' });
            const data = await resp.json();

            slotContainer.textContent = '';
            if (!data.ok || !Array.isArray(data.slots) || data.slots.length === 0) {
                const msg = document.createElement('div');
                msg.className = 'text-muted small py-3 text-center';
                msg.textContent = data.error || `No active schedule slots for this doctor on ${dateVal}.`;
                slotContainer.appendChild(msg);
                return;
            }

            const row = document.createElement('div');
            row.className = 'row g-2';

            data.slots.forEach((slot, idx) => {
                const col = document.createElement('div');
                col.className = 'col-4';

                const input = document.createElement('input');
                input.type = 'radio';
                input.className = 'btn-check';
                input.name = 'appointment_time';
                input.id = `slot_${idx}`;
                input.value = slot.time;
                input.required = true;
                if (!slot.available) {
                    input.disabled = true;
                }

                const label = document.createElement('label');
                label.className = `btn btn-sm w-100 ${slot.available ? 'btn-outline-primary' : 'btn-outline-secondary'}`;
                label.setAttribute('for', input.id);
                label.textContent = slot.label;

                if (!slot.available) {
                    const sub = document.createElement('span');
                    sub.className = 'd-block';
                    sub.style.fontSize = '0.65rem';
                    sub.textContent = 'Booked';
                    label.appendChild(sub);
                }

                col.appendChild(input);
                col.appendChild(label);
                row.appendChild(col);
            });

            slotContainer.appendChild(row);
        } catch (err) {
            slotContainer.innerHTML = '<div class="text-danger small py-3 text-center">Failed to load time slots. Please retry.</div>';
        }
    };

    if (doctorSelect && dateInput && slotContainer) {
        doctorSelect.addEventListener('change', loadSlots);
        dateInput.addEventListener('change', loadSlots);
    }

    // Notice for Coming Soon modules
    document.querySelectorAll('[data-coming-soon]').forEach((link) => {
        link.addEventListener('click', (event) => {
            event.preventDefault();
            const featureName = link.getAttribute('data-coming-soon') || 'This module';
            const toastEl = document.getElementById('comingSoonToast');
            const toastBody = document.getElementById('comingSoonToastBody');
            if (toastEl && toastBody && window.bootstrap) {
                toastBody.textContent = `${featureName} is marked Coming Soon (scheduled for Phase 3).`;
                const toast = bootstrap.Toast.getOrCreateInstance(toastEl);
                toast.show();
            }
        });
    });

    // Password confirmation matching helper (e.g. data-match-target="admin_password")
    document.querySelectorAll('[data-match-target]').forEach((confirmInput) => {
        const targetId = confirmInput.getAttribute('data-match-target');
        const primaryInput = targetId ? document.getElementById(targetId) : null;
        if (!primaryInput) return;

        const syncMatchValidity = () => {
            if (confirmInput.value !== '' && confirmInput.value !== primaryInput.value) {
                confirmInput.setCustomValidity('Passwords do not match.');
            } else {
                confirmInput.setCustomValidity('');
            }
        };

        primaryInput.addEventListener('input', syncMatchValidity);
        confirmInput.addEventListener('input', syncMatchValidity);
    });

    // Bootstrap client-side form validation
    document.querySelectorAll('.needs-validation').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!form.checkValidity()) {
                event.preventDefault();
                event.stopPropagation();
                const firstInvalid = form.querySelector(':invalid');
                if (firstInvalid && typeof firstInvalid.focus === 'function') {
                    firstInvalid.focus({ preventScroll: false });
                }
            }
            form.classList.add('was-validated');
        });
    });

    // Auto-dismiss transient info/success alerts after 6 seconds
    document.querySelectorAll('.alert-auto-dismiss').forEach((alertEl) => {
        setTimeout(() => {
            if (window.bootstrap) {
                bootstrap.Alert.getOrCreateInstance(alertEl).close();
            }
        }, 6000);
    });

    // Patient Directory "View All" dropdown UX & row highlight
    document.querySelectorAll('.patient-actions-dropdown').forEach((dropdownEl) => {
        const toggleBtn = dropdownEl.querySelector('.patient-actions-toggle');
        const parentRow = dropdownEl.closest('tr');

        dropdownEl.addEventListener('show.bs.dropdown', () => {
            if (parentRow) {
                parentRow.classList.add('dropdown-row-active');
            }
        });

        dropdownEl.addEventListener('hidden.bs.dropdown', () => {
            if (parentRow) {
                parentRow.classList.remove('dropdown-row-active');
            }
        });

        dropdownEl.querySelectorAll('.patient-action-item').forEach((item) => {
            item.addEventListener('click', () => {
                if (toggleBtn && window.bootstrap) {
                    bootstrap.Dropdown.getOrCreateInstance(toggleBtn).hide();
                }
            });
        });
    });

    // Server-side per-page selector auto-submit
    document.querySelectorAll('.dpms-per-page-select').forEach((sel) => {
        sel.addEventListener('change', () => {
            const form = sel.closest('form');
            if (form) form.submit();
        });
    });

    // Global date filter client validation (start_date <= end_date)
    document.querySelectorAll('[data-date-filter-panel]').forEach((panel) => {
        const fromIn = panel.querySelector('.dpms-df-from');
        const toIn = panel.querySelector('.dpms-df-to');
        if (!fromIn || !toIn) return;

        const syncRangeValidity = () => {
            const f = fromIn.value.trim();
            const t = toIn.value.trim();
            if (f !== '' && t !== '' && f > t) {
                toIn.setCustomValidity('End date must be on or after Start date.');
            } else {
                toIn.setCustomValidity('');
            }
        };

        fromIn.addEventListener('change', syncRangeValidity);
        toIn.addEventListener('change', syncRangeValidity);
        syncRangeValidity();
    });
});
