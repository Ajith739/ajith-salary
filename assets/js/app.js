/**
 * Core Application Controller
 * Handles responsive sidebar drawer, theme switching, accessible modals, toasts,
 * CSRF fetch, progressive PJAX navigation, script/chart hydration, and safe AJAX submissions.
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

    // ─── 2. PAGE LIFECYCLE HELPER (INITIAL LOAD + PJAX SWAPS) ───
    window.onPageReady = function(fn) {
        if (typeof fn !== 'function') return;
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
    };

    // ─── 3. SIDEBAR DRAWER (MOBILE / TABLET) ───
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

    // ─── 4. THEME TOGGLING (LIGHT / DARK) ───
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

    // ─── 5. ACCESSIBLE MODAL MANAGEMENT ───
    const modalOverlay = document.getElementById('modalOverlay');
    const modalContainer = document.getElementById('modalContainer');
    const modalTitle = document.getElementById('modalTitle');
    const modalBody = document.getElementById('modalBody');
    const modalClose = document.getElementById('modalClose');
    let lastFocusedElement = null;

    function getFocusableElements(container) {
        if (!container) return [];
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

        // Attach per-modal-open idempotency key to POST forms for duplicate submission safety
        modalBody.querySelectorAll('form').forEach(form => {
            if ((form.getAttribute('method') || 'get').toLowerCase() === 'post' && !form.querySelector('input[name="idempotency_key"]')) {
                const keyInput = document.createElement('input');
                keyInput.type = 'hidden';
                keyInput.name = 'idempotency_key';
                keyInput.value = (window.crypto && typeof window.crypto.randomUUID === 'function')
                    ? window.crypto.randomUUID().replace(/-/g, '')
                    : ('idk_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10));
                form.appendChild(keyInput);
            }
        });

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

    // ─── 6. TOAST NOTIFICATIONS ───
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

    // ─── 7. CSRF SYNC & FETCH HELPER ───
    function syncCsrfToken(token) {
        if (!token) return;
        const metaCsrf = document.querySelector('meta[name="csrf-token"]');
        if (metaCsrf) metaCsrf.setAttribute('content', token);
        document.querySelectorAll('input[name="csrf_token"]').forEach(input => {
            input.value = token;
        });
    }

    window.fetchWithCsrf = function(url, options = {}) {
        const metaCsrf = document.querySelector('meta[name="csrf-token"]');
        const token = metaCsrf ? metaCsrf.getAttribute('content') : '';

        options.credentials = options.credentials || 'same-origin';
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

    // ─── 8. CONFIRM DELETE HELPER ───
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

    // ─── 9. DIRTY FORM GUARD ───
    let hasDirtyForm = false;

    function clearDirtyForms() {
        hasDirtyForm = false;
    }

    document.addEventListener('input', (e) => {
        const form = e.target && e.target.closest ? e.target.closest('#pjaxContent form') : null;
        if (!form) return;
        if ((form.method || 'get').toLowerCase() !== 'post') return;
        if (form.dataset.noDirty === 'true') return;
        hasDirtyForm = true;
    });

    document.addEventListener('change', (e) => {
        const form = e.target && e.target.closest ? e.target.closest('#pjaxContent form') : null;
        if (!form) return;
        if ((form.method || 'get').toLowerCase() !== 'post') return;
        if (form.dataset.noDirty === 'true') return;
        hasDirtyForm = true;
    });

    window.addEventListener('beforeunload', (e) => {
        if (hasDirtyForm) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    // ─── 10. PJAX PROGRESS BAR & EXTERNAL SCRIPT LOADER ───
    const progressBar = document.getElementById('navProgressBar');
    const loadedScriptPromises = new Map();
    let progressTimer = null;

    function startProgressBar() {
        if (!progressBar) return;
        if (progressTimer) clearTimeout(progressTimer);
        progressBar.style.transform = 'scaleX(0.28)';
        progressBar.classList.add('active');
        progressTimer = setTimeout(() => {
            if (progressBar.classList.contains('active')) {
                progressBar.style.transform = 'scaleX(0.76)';
            }
        }, 120);
    }

    function finishProgressBar() {
        if (!progressBar) return;
        if (progressTimer) {
            clearTimeout(progressTimer);
            progressTimer = null;
        }
        progressBar.style.transform = 'scaleX(1)';
        setTimeout(() => {
            progressBar.classList.remove('active');
            setTimeout(() => {
                if (!progressBar.classList.contains('active')) {
                    progressBar.style.transform = 'scaleX(0)';
                }
            }, 160);
        }, 140);
    }

    function getScriptPathname(src) {
        try {
            return new URL(src, window.location.href).pathname;
        } catch (e) {
            return src;
        }
    }

    function loadScriptOnce(src) {
        if (!src) return Promise.resolve();
        const key = getScriptPathname(src);
        if (loadedScriptPromises.has(key)) {
            return loadedScriptPromises.get(key);
        }

        // Check if already in document
        const existing = Array.from(document.scripts).find(s => s.src && getScriptPathname(s.src) === key);
        if (existing) {
            if ((key.includes('chart.umd') && window.Chart) ||
                (key.includes('charts.js') && window.FinanceCharts) ||
                (key.includes('dashboard.js') && window.initDashboardCharts)) {
                const resolved = Promise.resolve();
                loadedScriptPromises.set(key, resolved);
                return resolved;
            }
        }

        const promise = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = src;
            script.defer = true;
            script.onload = () => resolve();
            script.onerror = (err) => {
                loadedScriptPromises.delete(key);
                reject(err);
            };
            document.body.appendChild(script);
        });

        loadedScriptPromises.set(key, promise);
        return promise;
    }

    async function ensurePageDependencies(parsedDoc, pageId) {
        const scriptsInDoc = Array.from(parsedDoc.querySelectorAll('script[src]')).map(s => s.getAttribute('src'));
        const findSrc = (needle, fallback) => scriptsInDoc.find(s => s && s.includes(needle)) || fallback;

        const needsCharts = ['dashboard', 'analytics', 'forecast'].includes(pageId) ||
            parsedDoc.querySelectorAll('#pjaxContent canvas').length > 0;

        if (needsCharts) {
            const chartLibSrc = findSrc('chart.js', document.body.dataset.chartLib);
            const chartsHelperSrc = findSrc('charts.js', document.body.dataset.chartsHelper);
            if (!window.Chart && chartLibSrc) {
                await loadScriptOnce(chartLibSrc);
            }
            if (!window.FinanceCharts && chartsHelperSrc) {
                await loadScriptOnce(chartsHelperSrc);
            }
        }

        if (pageId === 'dashboard') {
            const fallbackDashboard = (document.body.dataset.chartsHelper || 'assets/js/charts.js').replace('charts.js', 'dashboard.js');
            const dashboardSrc = findSrc('dashboard.js', fallbackDashboard);
            if (!window.initDashboardCharts && dashboardSrc) {
                await loadScriptOnce(dashboardSrc);
            }
        }
    }

    function executeInlineScripts(container) {
        const scripts = Array.from(container.querySelectorAll('script'));
        scripts.forEach(oldScript => {
            if (oldScript.src) return; // External dependencies loaded via ensurePageDependencies
            const newScript = document.createElement('script');
            for (let i = 0; i < oldScript.attributes.length; i++) {
                const attr = oldScript.attributes[i];
                newScript.setAttribute(attr.name, attr.value);
            }
            newScript.textContent = oldScript.textContent;
            oldScript.parentNode.replaceChild(newScript, oldScript);
        });
    }

    function updateNavigationState(pageId) {
        document.querySelectorAll('[data-nav-page]').forEach(el => {
            const isMatch = el.getAttribute('data-nav-page') === pageId;
            if (el.classList.contains('nav-item')) {
                el.classList.toggle('active', isMatch);
                const anchor = el.querySelector('a');
                if (anchor) {
                    if (isMatch) anchor.setAttribute('aria-current', 'page');
                    else anchor.removeAttribute('aria-current');
                }
            } else if (el.tagName === 'A' && !el.classList.contains('sidebar-logo')) {
                el.classList.toggle('active', isMatch);
                if (isMatch) el.setAttribute('aria-current', 'page');
                else el.removeAttribute('aria-current');
            }
        });
    }

    async function applyParsedDocument(htmlText, targetUrl, pushHistory, restoreScrollY) {
        const parser = new DOMParser();
        const parsedDoc = parser.parseFromString(htmlText, 'text/html');
        const incomingPjax = parsedDoc.getElementById('pjaxContent');
        const currentPjax = document.getElementById('pjaxContent');

        if (!incomingPjax || !currentPjax) {
            window.location.href = targetUrl;
            return false;
        }

        // Clean up existing chart instances & UI overlays
        if (window.FinanceCharts && typeof window.FinanceCharts.destroyAll === 'function') {
            window.FinanceCharts.destroyAll();
        }
        closeSidebar();
        clearDirtyForms();

        // Update title & header text
        if (parsedDoc.title) {
            document.title = parsedDoc.title;
        }
        const incomingPageId = incomingPjax.getAttribute('data-page-id') || '';
        const incomingTitle = incomingPjax.getAttribute('data-page-title') || '';
        const incomingSubtitle = incomingPjax.getAttribute('data-page-subtitle') || '';

        const topTitle = document.getElementById('topPageTitle');
        const topSubtitle = document.getElementById('topPageSubtitle');
        if (topTitle && incomingTitle) topTitle.textContent = incomingTitle;
        if (topSubtitle && incomingSubtitle) topSubtitle.textContent = incomingSubtitle;

        // Sync CSRF token across meta + logout form
        const incomingCsrf = parsedDoc.querySelector('meta[name="csrf-token"]');
        if (incomingCsrf) {
            syncCsrfToken(incomingCsrf.getAttribute('content'));
        }

        // Ensure scripts for target page (e.g. Chart.js, charts.js, dashboard.js) are loaded BEFORE executing page scripts
        try {
            await ensurePageDependencies(parsedDoc, incomingPageId);
        } catch (err) {
            window.location.href = targetUrl;
            return false;
        }

        // Swap content & attributes
        currentPjax.innerHTML = incomingPjax.innerHTML;
        currentPjax.setAttribute('data-page-id', incomingPageId);
        currentPjax.setAttribute('data-page-title', incomingTitle);
        currentPjax.setAttribute('data-page-subtitle', incomingSubtitle);
        updateNavigationState(incomingPageId);

        if (pushHistory) {
            history.pushState({ pjax: true, url: targetUrl }, parsedDoc.title || '', targetUrl);
        }

        // Re-run inline scripts inside #pjaxContent & notify listeners
        executeInlineScripts(currentPjax);
        window.dispatchEvent(new CustomEvent('myfinance:pageload', {
            detail: { pageId: incomingPageId, url: targetUrl }
        }));

        if (typeof restoreScrollY === 'number') {
            window.scrollTo(0, restoreScrollY);
        } else {
            window.scrollTo(0, 0);
        }

        return true;
    }

    // ─── 11. PROGRESSIVE PJAX NAVIGATION CONTROLLER ───
    let activeNavController = null;
    const pjaxContainer = document.getElementById('pjaxContent');

    if (pjaxContainer && 'pushState' in history) {
        history.replaceState({ pjax: true, url: window.location.href, scrollY: window.scrollY }, document.title, window.location.href);
    }

    async function navigatePjax(url, options = {}) {
        if (!pjaxContainer) {
            window.location.href = url;
            return;
        }

        if (hasDirtyForm && !options.skipDirtyCheck) {
            const leave = window.confirm('You have unsaved changes on this page. Discard changes and leave?');
            if (!leave) return;
        }

        if (activeNavController) {
            activeNavController.abort();
        }
        activeNavController = new AbortController();
        const signal = activeNavController.signal;

        // Show subtle fade only if fetch takes longer than 100ms
        let fadeTimer = setTimeout(() => {
            pjaxContainer.style.opacity = '0.72';
        }, 100);

        startProgressBar();

        try {
            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-PJAX': 'true'
                },
                signal
            });

            if (signal.aborted) return;

            const finalUrl = response.url || url;
            // Redirected to login or error status -> perform normal browser load
            if (finalUrl.includes('login.php') || finalUrl.includes('register.php') || response.status >= 500) {
                window.location.href = finalUrl;
                return;
            }

            const contentType = response.headers.get('Content-Type') || '';
            if (!contentType.includes('text/html')) {
                window.location.href = finalUrl;
                return;
            }

            const html = await response.text();
            if (signal.aborted) return;

            await applyParsedDocument(
                html,
                finalUrl,
                options.pushHistory !== false,
                options.restoreScrollY
            );
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            window.location.href = url;
        } finally {
            clearTimeout(fadeTimer);
            pjaxContainer.style.opacity = '';
            finishProgressBar();
            if (activeNavController && activeNavController.signal === signal) {
                activeNavController = null;
            }
        }
    }

    function shouldInterceptLink(link, event) {
        if (!pjaxContainer || !link) return false;
        if (event.defaultPrevented || event.button !== 0) return false;
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return false;
        if (link.hasAttribute('download') || link.dataset.noPjax === 'true') return false;

        const target = link.getAttribute('target');
        if (target && target !== '_self') return false;

        const rawHref = link.getAttribute('href');
        if (!rawHref || rawHref.startsWith('#') || rawHref.startsWith('javascript:') || rawHref.startsWith('mailto:')) {
            return false;
        }

        let resolved;
        try {
            resolved = new URL(link.href, window.location.href);
        } catch (e) {
            return false;
        }

        if (resolved.origin !== window.location.origin) return false;
        if (resolved.pathname.endsWith('/logout.php') || resolved.pathname.endsWith('/login.php') || resolved.pathname.endsWith('/register.php')) {
            return false;
        }
        if (resolved.pathname.includes('/api/')) return false;
        if (resolved.searchParams.has('export') || resolved.searchParams.has('download')) return false;

        // Save current scroll position in history before leaving
        if ('replaceState' in history) {
            history.replaceState({ pjax: true, url: window.location.href, scrollY: window.scrollY }, document.title, window.location.href);
        }

        return resolved.href;
    }

    document.addEventListener('click', (e) => {
        if (!pjaxContainer) return;
        const link = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (!link) return;

        // Only intercept links inside the main app navigation or content area
        if (!link.closest('#sidebar, .mobile-bottom-nav, #pjaxContent')) return;

        const targetUrl = shouldInterceptLink(link, e);
        if (!targetUrl) return;

        e.preventDefault();
        navigatePjax(targetUrl, { pushHistory: true });
    });

    window.addEventListener('popstate', (e) => {
        if (!pjaxContainer) return;
        const state = e.state;
        const scrollY = state && typeof state.scrollY === 'number' ? state.scrollY : 0;
        navigatePjax(window.location.href, {
            pushHistory: false,
            restoreScrollY: scrollY
        });
    });

    // ─── 12. SAFE AJAX FORM SUBMISSION & DOUBLE-SUBMIT PROTECTION ───
    function setFormSubmitting(form, isSubmitting) {
        form.dataset.submitting = isSubmitting ? 'true' : '';
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(btn => {
            btn.disabled = isSubmitting;
        });
    }

    function showFormInlineError(form, message) {
        let errBox = form.querySelector('.ajax-form-error');
        if (!errBox) {
            errBox = document.createElement('div');
            errBox.className = 'alert alert-danger ajax-form-error';
            errBox.style.marginBottom = '14px';
            errBox.setAttribute('role', 'alert');
            form.insertBefore(errBox, form.firstChild);
        }
        errBox.innerHTML = '<i class="fas fa-exclamation-circle" aria-hidden="true"></i> ' + window.escapeHtml(message);
    }

    async function submitFormAjax(form) {
        const errBox = form.querySelector('.ajax-form-error');
        if (errBox) errBox.remove();

        setFormSubmitting(form, true);
        startProgressBar();

        try {
            const actionUrl = form.getAttribute('action') || window.location.href;
            const formData = new FormData(form);
            const response = await fetch(actionUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-PJAX': 'true'
                }
            });

            const finalUrl = response.url || window.location.href;
            if (finalUrl.includes('login.php')) {
                window.location.href = finalUrl;
                return;
            }

            const html = await response.text();
            const parser = new DOMParser();
            const parsedDoc = parser.parseFromString(html, 'text/html');
            const incomingPjax = parsedDoc.getElementById('pjaxContent');

            if (!incomingPjax) {
                throw new Error('Unexpected server response. Please try again.');
            }

            // Close modal only after confirmed HTML response from server
            if (modalOverlay && modalOverlay.classList.contains('active')) {
                window.closeModal();
            }

            clearDirtyForms();
            await applyParsedDocument(html, finalUrl, finalUrl !== window.location.href, 0);

            // Surface page alert feedback cleanly as a toast when submitting from modal
            const alertSuccess = document.querySelector('#pjaxContent .alert-success');
            const alertDanger = document.querySelector('#pjaxContent .alert-danger');
            if (alertSuccess) {
                window.showToast(alertSuccess.textContent.trim(), 'success');
            } else if (alertDanger) {
                window.showToast(alertDanger.textContent.trim(), 'danger');
            }
        } catch (err) {
            showFormInlineError(form, (err && err.message) ? err.message : 'Unable to save right now. Check your connection and retry.');
            window.showToast('Request failed. Your entries were preserved.', 'danger');
        } finally {
            setFormSubmitting(form, false);
            finishProgressBar();
        }
    }

    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        const method = (form.getAttribute('method') || 'get').toLowerCase();

        // Support smooth GET filter/pagination forms inside #pjaxContent when marked or in content area without download/export
        if (method === 'get' && pjaxContainer && form.closest('#pjaxContent') && form.dataset.noPjax !== 'true') {
            const action = form.getAttribute('action') || window.location.pathname;
            const formData = new FormData(form);
            if (formData.has('export') || formData.has('download')) return;
            e.preventDefault();
            const target = new URL(action, window.location.href);
            target.search = new URLSearchParams(formData).toString();
            navigatePjax(target.href, { pushHistory: true });
            return;
        }

        if (method !== 'post') return;

        if (form.dataset.submitting === 'true') {
            e.preventDefault();
            return;
        }

        // Mark clean on submit so beforeunload does not warn during valid save
        clearDirtyForms();

        // Use smooth AJAX submission for modal POST forms & forms opted into AJAX
        const isModalPost = !!(modalBody && modalBody.contains(form));
        const isOptInAjax = form.dataset.ajaxForm === 'true';
        const hasFiles = (form.getAttribute('enctype') || '').toLowerCase() === 'multipart/form-data';

        if ((isModalPost || isOptInAjax) && pjaxContainer && form.dataset.noPjax !== 'true' && !hasFiles) {
            e.preventDefault();
            submitFormAjax(form);
            return;
        }

        // Standard POST double-submit guard
        setFormSubmitting(form, true);
        setTimeout(() => setFormSubmitting(form, false), 5000);
    });
})();
