/* Searchable PIN login; recent profile IDs stay on this device, never PINs. */
(function () {
    'use strict';

    const overlay = document.getElementById('pinOverlay');
    const modal = overlay.querySelector('[role="dialog"]');
    const content = document.getElementById('loginContent');
    const close = document.getElementById('pinClose');
    const hello = document.getElementById('pinHello');
    const avatar = document.getElementById('pinAvatar');
    const dots = document.getElementById('pinDots').querySelectorAll('span');
    const progress = document.getElementById('pinProgress');
    const errorEl = document.getElementById('pinError');
    const numpad = document.getElementById('numpad');
    const submit = document.getElementById('pinSubmit');
    const search = document.getElementById('profileSearch');
    const cards = Array.from(document.querySelectorAll('.profile-card'));
    const results = document.getElementById('profileResults');
    const status = document.getElementById('loginStatus');
    const recentSection = document.getElementById('recentProfiles');
    const recentList = document.getElementById('recentProfileList');
    const storageKey = 'lg_recent_profiles_v1';
    let recentIds = [];
    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved)) recentIds = saved.filter(id => typeof id === 'number' && cards.some(card => Number(card.dataset.uid) === id)).slice(0, 4);
    } catch (_) { /* Storage can be disabled on a shared device. */ }

    let userId = null;
    let pin = '';
    let busy = false;
    let opener = null;
    let previousOverflow = '';

    function renderRecent() {
        if (!recentList) return;
        recentList.replaceChildren();
        recentIds.forEach(id => {
            const original = cards.find(card => Number(card.dataset.uid) === id);
            if (!original) return;
            const card = original.cloneNode(true);
            card.className = 'recent-profile';
            const li = document.createElement('li');
            li.append(card);
            recentList.append(li);
        });
        recentSection.hidden = recentIds.length === 0 || search.value.trim() !== '';
    }

    function filterProfiles() {
        const query = search.value.trim().toLocaleLowerCase();
        let count = 0;
        cards.forEach(card => {
            const show = query !== '' && card.dataset.name.toLocaleLowerCase().includes(query);
            card.closest('li').hidden = !show;
            if (show) count++;
        });
        results.hidden = query === '' || count === 0;
        status.textContent = query === ''
            ? (recentIds.length ? 'Choose a recent name, or search for your profile.' : 'Start typing your name to find your profile.')
            : (count ? count + (count === 1 ? ' matching name.' : ' matching names.') : 'No matching names. Check the spelling or ask the school office.');
        renderRecent();
    }

    if (search) {
        search.addEventListener('input', filterProfiles);
        document.getElementById('clearRecent').addEventListener('click', () => {
            recentIds = [];
            try { localStorage.removeItem(storageKey); } catch (_) {}
            filterProfiles();
            status.textContent = 'Recent names cleared from this device. Search for your name to sign in.';
            search.focus();
        });
        filterProfiles();
    }

    function openModal(button) {
        opener = button;
        userId = Number(button.dataset.uid);
        const name = button.dataset.name || '';
        pin = '';
        busy = false;
        hello.textContent = 'Hi ' + (name.split(/\s+/)[0] || name) + ', enter your PIN';
        avatar.textContent = button.querySelector('.profile-avatar').textContent;
        errorEl.textContent = '';
        render();
        overlay.hidden = false;
        previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        content.inert = true;
        numpad.querySelector('.key').focus();
    }

    function closeModal() {
        if (busy) return;
        overlay.hidden = true;
        pin = '';
        userId = null;
        content.inert = false;
        document.body.style.overflow = previousOverflow;
        if (opener && opener.isConnected) opener.focus();
    }

    function render() {
        dots.forEach((dot, i) => dot.classList.toggle('on', i < pin.length));
        progress.textContent = pin.length ? pin.length + ' digits entered.' : 'No digits entered.';
        submit.disabled = pin.length < 4 || busy;
        submit.textContent = busy ? 'Signing in…' : 'Sign in';
        close.disabled = busy;
        modal.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    content.addEventListener('click', event => {
        const button = event.target.closest('.profile-card, .recent-profile');
        if (button) openModal(button);
    });
    close.addEventListener('click', closeModal);
    overlay.addEventListener('click', event => { if (event.target === overlay) closeModal(); });
    document.addEventListener('keydown', event => {
        if (overlay.hidden) return;
        if (event.ctrlKey || event.metaKey || event.altKey) return;
        if (event.key === 'Tab') {
            const focusable = Array.from(modal.querySelectorAll('button:not(:disabled), [href], input:not(:disabled), [tabindex="0"]')).filter(node => node.getClientRects().length);
            if (!focusable.length) { event.preventDefault(); modal.focus(); return; }
            const first = focusable[0], last = focusable[focusable.length - 1];
            if (event.shiftKey && (document.activeElement === first || !modal.contains(document.activeElement))) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && (document.activeElement === last || !modal.contains(document.activeElement))) { event.preventDefault(); first.focus(); }
            return;
        }
        if (event.key === 'Escape') { event.preventDefault(); closeModal(); return; }
        if (/^[0-9]$/.test(event.key)) { event.preventDefault(); press(event.key); return; }
        if (event.key === 'Backspace') { event.preventDefault(); press('back'); return; }
        // Enter/Space on buttons must keep their native activation (including
        // Close, Delete and each keypad digit). Only a non-button target uses
        // the optional Enter-to-submit shortcut.
        if (event.key === 'Enter' && !event.target.closest('button')) { event.preventDefault(); trySubmit(); }
    });
    numpad.addEventListener('click', event => {
        const key = event.target.closest('.key');
        if (key) press(key.dataset.k);
    });
    submit.addEventListener('click', trySubmit);

    function press(key) {
        if (busy) return;
        if (key === 'clear') pin = '';
        else if (key === 'back') pin = pin.slice(0, -1);
        else if (/^\d$/.test(key) && pin.length < 6) pin += key;
        render();
    }

    async function trySubmit() {
        if (busy || pin.length < 4 || userId == null) return;
        busy = true;
        errorEl.textContent = '';
        render();
        const body = new URLSearchParams({user_id: String(userId), pin, _csrf: window.LG_CSRF || ''});
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch('/login.php', {method: 'POST', body, signal: controller.signal});
            const result = await response.json().catch(() => ({}));
            if (result.ok && result.redirect) {
                recentIds = [userId, ...recentIds.filter(id => id !== userId)].slice(0, 4);
                try { localStorage.setItem(storageKey, JSON.stringify(recentIds)); } catch (_) {}
                window.location.href = result.redirect;
                return;
            }
            errorEl.textContent = result.error || 'Sign in could not be completed. Try again.';
        } catch (error) {
            errorEl.textContent = error.name === 'AbortError' ? 'Connection timed out. Try again.' : 'Network error — try again.';
        } finally {
            clearTimeout(timeout);
            pin = '';
            busy = false;
            render();
        }
    }
})();
