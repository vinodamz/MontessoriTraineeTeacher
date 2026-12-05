/* Shared navigation and read-only search. No framework or persistent personal data. */
(() => {
    'use strict';
    const sidebar = document.getElementById('workspace-navigation');
    const dialog = document.getElementById('workspace-search');
    if (!sidebar || !dialog) return;
    const mobile = window.matchMedia('(max-width: 900px)');
    const navOpeners = [...document.querySelectorAll('[data-nav-open]')];
    const backdrop = document.querySelector('.workspace-backdrop');
    const searchOpeners = [...document.querySelectorAll('[data-search-open]')];
    const input = document.getElementById('workspace-search-input');
    const results = document.getElementById('workspace-search-results');
    const status = document.getElementById('workspace-search-status');
    let drawerOpener = null;
    let searchOpener = null;
    let drawerOpen = false;
    let request = null;
    let debounce = null;
    let generation = 0;
    let selected = -1;
    let matches = [];
    const inertElements = [...document.querySelectorAll('main, body > .footer, .workspace-topbar, .workspace-tabs')];
    const visible = element => element && element.getClientRects().length > 0;
    const focusable = root => [...root.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select, textarea, summary, [tabindex="0"]')].filter(visible);
    const isEmbedded = () => document.documentElement.classList.contains('lg-workspace') || window.parent !== window || !!window.LGWorkspace;
    function closeDrawer(restore = true) {
        if (!drawerOpen) return;
        drawerOpen = false;
        sidebar.classList.remove('is-open');
        sidebar.removeAttribute('role');
        sidebar.removeAttribute('aria-modal');
        backdrop.hidden = true;
        inertElements.forEach(element => { element.inert = false; });
        navOpeners.forEach(button => button.setAttribute('aria-expanded', 'false'));
        if (restore && visible(drawerOpener)) drawerOpener.focus();
    }
    function openDrawer(opener) {
        if (!mobile.matches || isEmbedded()) return;
        drawerOpener = opener;
        drawerOpen = true;
        sidebar.classList.add('is-open');
        sidebar.setAttribute('role', 'dialog');
        sidebar.setAttribute('aria-modal', 'true');
        backdrop.hidden = false;
        inertElements.forEach(element => { element.inert = true; });
        navOpeners.forEach(button => button.setAttribute('aria-expanded', 'true'));
        const target = opener.dataset.navOpen === 'account' ? sidebar.querySelector('.workspace-account a') : focusable(sidebar)[0];
        target?.focus();
    }
    function resetResults(message) {
        matches = [];
        selected = -1;
        results.replaceChildren();
        input.removeAttribute('aria-activedescendant');
        input.setAttribute('aria-expanded', 'false');
        status.textContent = message;
    }
    function cancelRequest() {
        clearTimeout(debounce);
        request?.abort();
        request = null;
        generation++;
    }
    function openSearch(opener) {
        if (isEmbedded()) return;
        closeDrawer(false);
        searchOpener = opener || document.activeElement;
        if (!dialog.open) dialog.showModal();
        input.focus();
        input.select();
    }
    function closeSearch() {
        cancelRequest();
        input.value = '';
        resetResults('Type at least 2 characters to search.');
        dialog.close();
    }
    function selectResult(index) {
        if (!matches.length) return;
        selected = (index + matches.length) % matches.length;
        [...results.children].forEach((element, position) => element.setAttribute('aria-selected', String(position === selected)));
        const option = results.children[selected];
        input.setAttribute('aria-activedescendant', option.id);
        option.scrollIntoView({block: 'nearest'});
    }
    function openResult(index) {
        if (!matches[index]) return;
        // Search results must stay within this authenticated school origin.
        const url = new URL(matches[index].url, window.location.origin);
        if (url.origin === window.location.origin && /^https?:$/.test(url.protocol)) window.location.assign(url.href);
    }
    async function search(query, sequence) {
        request = new AbortController();
        try {
            const response = await fetch('/search.php?q=' + encodeURIComponent(query), {signal: request.signal, credentials: 'same-origin', headers: {'Accept': 'application/json'}});
            if (sequence !== generation || !dialog.open) return;
            if (!response.ok) {
                resetResults(response.status === 401 ? 'Your session expired. Sign in again to search.' : response.status === 403 ? 'Search is unavailable for your current access.' : 'Search could not load. Please try again.');
                return;
            }
            const data = await response.json();
            if (sequence !== generation || !dialog.open) return;
            matches = Array.isArray(data.results) ? data.results.filter(item => typeof item.label === 'string' && typeof item.url === 'string' && item.url.startsWith('/') && !item.url.startsWith('//')) : [];
            results.replaceChildren();
            const typeLabels = {child: 'Child', family: 'Family', staff: 'Staff'};
            matches.forEach((item, index) => {
                const option = document.createElement('div');
                option.className = 'workspace-search-result';
                option.id = 'workspace-result-' + index;
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                const initials = document.createElement('span');
                initials.textContent = item.label.trim().split(/\s+/).slice(0, 2).map(word => word[0]).join('').toUpperCase();
                initials.setAttribute('aria-hidden', 'true');
                const copy = document.createElement('span');
                const label = document.createElement('strong');
                label.textContent = item.label;
                const detail = document.createElement('small');
                detail.textContent = [typeLabels[item.type] || 'Result', typeof item.detail === 'string' ? item.detail : ''].filter(Boolean).join(' · ');
                copy.append(label, detail);
                option.append(initials, copy);
                option.addEventListener('pointerdown', event => event.preventDefault());
                option.addEventListener('click', () => openResult(index));
                results.append(option);
            });
            input.setAttribute('aria-expanded', String(matches.length > 0));
            status.textContent = matches.length ? matches.length + (matches.length === 1 ? ' result. Use arrow keys to choose.' : ' results. Use arrow keys to choose.') : 'No matches. Try another name.';
            if (matches.length) selectResult(0);
        } catch (error) {
            if (error.name !== 'AbortError' && sequence === generation && dialog.open) resetResults('Search could not load. Please try again.');
        }
    }
    document.body.classList.add('nav-ready');
    navOpeners.forEach(button => { button.hidden = false; button.addEventListener('click', () => openDrawer(button)); });
    document.querySelectorAll('[data-nav-close]').forEach(button => { if (button !== backdrop) button.hidden = false; button.addEventListener('click', () => closeDrawer()); });
    if (typeof dialog.showModal === 'function') {
        searchOpeners.forEach(button => { button.hidden = false; button.addEventListener('click', () => openSearch(button)); });
    }
    document.querySelector('[data-search-close]').addEventListener('click', closeSearch);
    dialog.addEventListener('close', () => {
        // The native close event is queued: it may belong to a dialog already reopened.
        if (dialog.open) return;
        cancelRequest();
        input.value = '';
        resetResults('Type at least 2 characters to search.');
        const fallback = searchOpeners.find(visible);
        (visible(searchOpener) ? searchOpener : fallback)?.focus();
    });
    dialog.addEventListener('click', event => { if (event.target === dialog) { const box = dialog.getBoundingClientRect(); if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) closeSearch(); } });
    input.addEventListener('input', () => {
        cancelRequest();
        const query = input.value.trim();
        resetResults(query.length < 2 ? 'Type at least 2 characters to search.' : 'Searching…');
        if (query.length >= 2) { const sequence = generation; debounce = setTimeout(() => search(query, sequence), 250); }
    });
    input.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') { event.preventDefault(); selectResult(selected + (event.key === 'ArrowDown' ? 1 : -1)); }
        if (event.key === 'Enter' && selected >= 0) { event.preventDefault(); openResult(selected); }
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && dialog.open) { event.preventDefault(); closeSearch(); return; }
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k' && !event.altKey && searchOpeners.length > 0 && typeof dialog.showModal === 'function' && !isEmbedded()) { event.preventDefault(); dialog.open ? closeSearch() : openSearch(document.activeElement); }
        if (event.key === 'Escape' && drawerOpen && !dialog.open) { event.preventDefault(); closeDrawer(); }
        if (event.key === 'Tab' && dialog.open) {
            const elements = focusable(dialog);
            const first = elements[0], last = elements[elements.length - 1];
            if (event.shiftKey && (document.activeElement === first || !dialog.contains(document.activeElement))) { event.preventDefault(); last?.focus(); }
            else if (!event.shiftKey && (document.activeElement === last || !dialog.contains(document.activeElement))) { event.preventDefault(); first?.focus(); }
        }
        if (event.key === 'Tab' && drawerOpen) {
            const elements = focusable(sidebar);
            const first = elements[0], last = elements[elements.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
        }
    });
    mobile.addEventListener('change', () => closeDrawer(false));
})();
