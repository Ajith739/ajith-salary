/**
 * Core Application Controller
 * Handles responsive sidebar drawer, theme switching, accessible modals, toasts, and CSRF fetch.
 */
(function() {
    'use strict';

    // ─── 1. HTML ESCAPING UTILITY ───
    window.escapeHtml = function(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    };

    // ─── 2. SIDEBAR DRAWER (MOBILE / TABLET) ───
    const sidebar = document.getElementById('sidebar');
    const backdrop = document.getElementById('sidebarBackdrop');
    const hamburgerBtn = document.getElementById('hamburgerBtn');
    const sidebarClose = document.getElementById('sidebarClose');

    function openSidebar() {
        if (!sidebar) return;
        sidebar.classList.add('open');
        if (backdrop) backdrop.classList.add('active');
        if (hamburgerBtn) hamburgerBtn.setAttribute('aria-expanded', 'true');
        document.body.style.overflow = 'hidden';
        if (sidebarClose) sidebarClose.focus();
    }

    function closeSidebar() {
        if (!sidebar) return;
        sidebar.classList.remove('open');
        if (backdrop) backdrop.classList.remove('active');
        if (hamburgerBtn) hamburgerBtn.setAttribute('aria-expanded', 'false');
        document.body.style.overflow = '';
    }

    if (hamburgerBtn) {
        hamburgerBtn.addEventListener('click', openSidebar);
    }
    if (sidebarClose) {
        sidebarClose.addEventListener('click', () => {
            closeSidebar();
            if (hamburgerBtn) hamburgerBtn.focus();
        });
    }
    if (backdrop) {
        backdrop.addEventListener('click', closeSidebar);
    }

    // ─── 3. THEME TOGGLING (LIGHT / DARK) ───
    const themeToggleBtn = document.getElementById('themeToggle');

    function applyTheme(theme) {
        const normalized = theme === 'dark' ? 'dark' : 'light';
        document.documentElement.setAttribute('data-theme', normalized);
        document.body.classList.remove('theme-dark', 'theme-light');
        document.body.classList.add('theme-' + normalized);
        try {
            localStorage.setItem('myfinance_theme', normalized);
        } catch (e) {}

        if (themeToggleBtn) {
            themeToggleBtn.setAttribute('aria-pressed', normalized === 'dark' ? 'true' : 'false');
            const icon = themeToggleBtn.querySelector('i');
            if (icon) {
                icon.className = normalized === 'dark' ? 'fas fa-moon' : 'fas fa-sun';
            }
        }
        window.dispatchEvent(new CustomEvent('myfinance:themechange', { detail: { theme: normalized } }));
    }

    const initialTheme = (function() {
        try {
            return localStorage.getItem('myfinance_theme');
        } catch (e) {
            return null;
        }
    })() || document.documentElement.getAttribute('data-theme') || 'light';
    applyTheme(initialTheme);

    if (themeToggleBtn) {
        themeToggleBtn.addEventListener('click', () => {
            const current = document.documentElement.getAttribute('data-theme') || 'light';
            const next = current === 'dark' ? 'light' : 'dark';
            applyTheme(next);

            fetchWithCsrf('api/settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'update_theme', theme: next })
            }).catch(() => {});
        });
    }

    // ─── 4. ACCESSIBLE MODAL MANAGEMENT ───
    const modalOverlay = document.getElementById('modalOverlay');
    const modalContainer = document.getElementById('modalContainer');
    const modalTitle = document.getElementById('modalTitle');
    const modalBody = document.getElementById('modalBody');
    const modalClose = document.getElementById('modalClose');
    let lastFocusedElement = null;

    function getFocusableElements(container) {
        return Array.from(container.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter(el => el.offsetParent !== null);
    }

    window.openModal = function(title, content) {
        if (!modalOverlay || !modalTitle || !modalBody) return;
        lastFocusedElement = document.activeElement;
        modalTitle.textContent = title;
        if (typeof content === 'string') {
            modalBody.innerHTML = content;
        } else if (content instanceof HTMLElement) {
            modalBody.innerHTML = '';
            modalBody.appendChild(content);
        }
        modalOverlay.classList.add('active');
        modalOverlay.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';

        const focusables = getFocusableElements(modalContainer);
        if (focusables.length > 0) {
            focusables[0].focus();
        } else if (modalContainer) {
            modalContainer.focus();
        }
    };

    window.closeModal = function() {
        if (!modalOverlay) return;
        modalOverlay.classList.remove('active');
        modalOverlay.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        if (lastFocusedElement && typeof lastFocusedElement.focus === 'function') {
            lastFocusedElement.focus();
            lastFocusedElement = null;
        }
    };

    if (modalClose) {
        modalClose.addEventListener('click', window.closeModal);
    }

    if (modalOverlay) {
        modalOverlay.addEventListener('click', (e) => {
            if (e.target === modalOverlay) {
                window.closeModal();
            }
        });
    }

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            if (modalOverlay && modalOverlay.classList.contains('active')) {
                window.closeModal();
                return;
            }
            if (sidebar && sidebar.classList.contains('open')) {
                closeSidebar();
                if (hamburgerBtn) hamburgerBtn.focus();
            }
        }

        // Focus trap inside active modal
        if (e.key === 'Tab' && modalOverlay && modalOverlay.classList.contains('active')) {
            const focusables = getFocusableElements(modalContainer);
            if (focusables.length === 0) return;
            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    // ─── 5. TOAST NOTIFICATIONS ───
    const toastContainer = document.getElementById('toastContainer');

    window.showToast = function(message, type = 'info') {
        if (!toastContainer) return;

        const toast = document.createElement('div');
        toast.className = 'toast-notification toast-' + type;

        const iconMap = {
            success: 'fa-check-circle',
            danger: 'fa-exclamation-circle',
            warning: 'fa-exclamation-triangle',
            info: 'fa-info-circle'
        };

        const icon = document.createElement('i');
        icon.className = 'fas ' + (iconMap[type] || 'fa-info-circle');
        icon.setAttribute('aria-hidden', 'true');

        const span = document.createElement('span');
        span.textContent = message;

        toast.appendChild(icon);
        toast.appendChild(span);
        toastContainer.appendChild(toast);

        setTimeout(() => {
            toast.style.transition = 'opacity 180ms ease, transform 180ms ease';
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(8px)';
            setTimeout(() => toast.remove(), 200);
        }, 3400);
    };

    // ─── 6. CSRF FETCH HELPER ───
    window.fetchWithCsrf = function(url, options = {}) {
        const metaCsrf = document.querySelector('meta[name="csrf-token"]');
        const token = metaCsrf ? metaCsrf.getAttribute('content') : '';

        options.headers = options.headers || {};
        if (typeof options.headers.set === 'function') {
            options.headers.set('X-CSRF-TOKEN', token);
            options.headers.set('X-Requested-With', 'XMLHttpRequest');
        } else {
            options.headers['X-CSRF-TOKEN'] = token;
            options.headers['X-Requested-With'] = 'XMLHttpRequest';
        }

        return fetch(url, options);
    };

    // ─── 7. CONFIRM DELETE HELPER ───
    window.confirmDelete = function(message, onConfirm) {
        const safeMsg = window.escapeHtml(message);
        const html = `
            <div style="text-align: center; padding: 8px 0;">
                <div style="font-size: 36px; color: var(--danger-text); margin-bottom: 12px;">
                    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                </div>
                <p style="font-size: 14px; margin-bottom: 20px; color: var(--text-primary);">${safeMsg}</p>
                <div style="display: flex; gap: 12px; justify-content: center;">
                    <button type="button" class="btn-secondary-custom" onclick="window.closeModal()">Cancel</button>
                    <button type="button" class="btn-danger-custom" id="confirmDeleteBtn"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
                </div>
            </div>
        `;
        window.openModal('Confirm Action', html);
        const confirmBtn = document.getElementById('confirmDeleteBtn');
        if (confirmBtn) {
            confirmBtn.addEventListener('click', () => {
                window.closeModal();
                if (typeof onConfirm === 'function') onConfirm();
            });
        }
    };

    // ─── 8. PREVENT ACCIDENTAL DOUBLE FORM SUBMISSION ───
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!form || form.tagName !== 'FORM' || (form.method || 'get').toLowerCase() !== 'post') {
            return;
        }
        if (form.dataset.submitting === 'true') {
            e.preventDefault();
            return;
        }
        form.dataset.submitting = 'true';
        const submitBtns = form.querySelectorAll('button[type="submit"], input[type="submit"]');
        submitBtns.forEach(btn => {
            btn.disabled = true;
        });
        setTimeout(() => {
            form.dataset.submitting = '';
            submitBtns.forEach(btn => { btn.disabled = false; });
        }, 4000);
    });
})();
