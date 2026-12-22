// axios (resources/js/bootstrap.js) is not used by the site, so it is not loaded.

/*
 * MacFood interactions (progressive enhancement). Without JavaScript every
 * page stays complete: the menu is in the footer, filters are links, both
 * recipe panels are shown. No inline scripts (Content-Security-Policy).
 */
document.documentElement.classList.add('js');

const openers = new Map();

function setOpen(el, open, opener) {
    if (!el) return;
    el.dataset.open = open ? 'true' : 'false';
    document.querySelectorAll(`[aria-controls="${el.id}"]`).forEach((b) => b.setAttribute('aria-expanded', String(open)));
    const bg = el.id ? document.querySelector(`[data-backdrop-for="${el.id}"]`) : null;
    if (bg) bg.dataset.open = open ? 'true' : 'false';
    document.body.style.overflow = open ? 'hidden' : '';
    // Modal dialogs (WAI-ARIA APG): everything outside is inert while open.
    // The dialog may sit inside <main> (filters), so every sibling along its
    // path up to <body> is made inert, never the dialog's own ancestors.
    if (el.getAttribute('aria-modal') === 'true') {
        for (let node = el; node && node !== document.body; node = node.parentElement) {
            [...node.parentElement.children].forEach((sib) => {
                if (sib === node || sib === bg || sib.tagName === 'SCRIPT') return;
                if (open) sib.setAttribute('inert', ''); else sib.removeAttribute('inert');
            });
        }
    }
    if (open) {
        openers.set(el.id, opener || document.activeElement);
        const focusable = el.querySelector('a, button, input, select');
        focusable?.focus();
    } else {
        openers.get(el.id)?.focus?.();
        openers.delete(el.id);
    }
}

document.addEventListener('click', (e) => {
    const toggle = e.target.closest('[data-toggle]');
    if (toggle) {
        e.preventDefault();
        const el = document.getElementById(toggle.dataset.toggle);
        setOpen(el, el?.dataset.open !== 'true', toggle);
        return;
    }
    const close = e.target.closest('[data-close]');
    if (close) {
        const el = document.getElementById(close.dataset.close);
        if (el?.dataset.open === 'true') setOpen(el, false);
    }

    const tab = e.target.closest('[data-tab]');
    if (tab) {
        const box = tab.closest('[data-tabs]');
        box.querySelectorAll('[data-tab]').forEach((b) => b.setAttribute('aria-selected', String(b === tab)));
        document.querySelectorAll('[data-panel]').forEach((p) => { p.dataset.off = String(p.dataset.panel !== tab.dataset.tab); });
        return;
    }

    const step = e.target.closest('[data-steps] li');
    if (step && !e.target.closest('a')) {
        step.classList.toggle('is-done');
        save(step.closest('[data-steps]'));
        return;
    }

    const reset = e.target.closest('[data-reset]');
    if (reset) {
        const scope = document.getElementById(reset.dataset.reset);
        scope?.querySelectorAll('input[type=checkbox]').forEach((i) => { i.checked = false; });
        document.querySelectorAll('[data-steps] li').forEach((li) => li.classList.remove('is-done'));
        document.querySelectorAll('[data-remember]').forEach((el) => save(el));
        return;
    }

    const copy = e.target.closest('[data-copy]');
    if (copy) {
        const label = copy.querySelector('span') || copy;
        const done = () => { const old = label.textContent; label.textContent = 'Link copied'; setTimeout(() => { label.textContent = old; }, 1600); };
        navigator.clipboard?.writeText(copy.dataset.copy || location.href).then(done, () => {});
        return;
    }

    const print = e.target.closest('[data-print]');
    if (print) window.print();
});

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

document.addEventListener('keydown', (e) => {
    // Tab and Shift+Tab stay inside an open modal dialog.
    if (e.key === 'Tab') {
        const dialog = document.querySelector('[aria-modal="true"][data-open="true"]');
        if (dialog) {
            const items = [...dialog.querySelectorAll(FOCUSABLE)].filter((n) => n.offsetParent !== null);
            if (items.length) {
                const first = items[0];
                const last = items[items.length - 1];
                if (e.shiftKey && (document.activeElement === first || !dialog.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && (document.activeElement === last || !dialog.contains(document.activeElement))) { e.preventDefault(); first.focus(); }
            }
        }
    }
    if (e.key === 'Escape') {
        document.querySelectorAll('[data-open="true"][id]').forEach((el) => setOpen(el, false));
    }
    if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('[data-steps] li')) {
        e.preventDefault();
        e.target.classList.toggle('is-done');
        save(e.target.closest('[data-steps]'));
    }
});

// Ticks are remembered for this browser tab only (sessionStorage), per recipe.
const key = (el) => `mf:${location.pathname}:${el.dataset.remember || 'steps'}`;
function save(el) {
    if (!el) return;
    try {
        const state = el.matches('[data-steps]')
            ? [...el.querySelectorAll('li')].map((li) => li.classList.contains('is-done'))
            : [...el.querySelectorAll('input[type=checkbox]')].map((i) => i.checked);
        sessionStorage.setItem(key(el), JSON.stringify(state));
    } catch { /* storage unavailable */ }
}
function restore(el) {
    try {
        const state = JSON.parse(sessionStorage.getItem(key(el)) || '[]');
        const items = el.matches('[data-steps]') ? el.querySelectorAll('li') : el.querySelectorAll('input[type=checkbox]');
        items.forEach((item, i) => {
            if (!state[i]) return;
            if (item.matches('li')) item.classList.add('is-done'); else item.checked = true;
        });
    } catch { /* ignore */ }
}
document.querySelectorAll('[data-remember]').forEach((el) => {
    restore(el);
    el.addEventListener('change', () => save(el));
});
document.querySelectorAll('[data-steps]').forEach((el) => {
    el.classList.add('js');
    el.querySelectorAll('li').forEach((li) => li.setAttribute('tabindex', '0'));
    restore(el);
});
document.querySelectorAll('[data-tabs]').forEach((box) => {
    const first = box.querySelector('[data-tab]');
    // data-off (not [hidden]): only the phone layout hides the other panel.
    if (first) document.querySelectorAll('[data-panel]').forEach((p) => { p.dataset.off = String(p.dataset.panel !== first.dataset.tab); });
});
// Selects that navigate (sort): submit their form.
document.querySelectorAll('select[data-autosubmit]').forEach((s) => s.addEventListener('change', () => s.form?.submit()));

/*
 * Search suggestions: WAI-ARIA APG "combobox with list autocomplete".
 * Focus stays in the input; arrows move aria-activedescendant through the
 * listbox; Enter opens the active suggestion (or submits the search);
 * Escape closes. Without JavaScript the form is a plain GET search.
 */
let suggestSeq = 0;
document.querySelectorAll('input[data-suggest]').forEach((input) => {
    const form = input.form;
    if (!form) return;
    const id = `${input.id || 'q'}-suggest-${++suggestSeq}`;
    const list = document.createElement('ul');
    list.id = id;
    list.className = 'mf-suggest';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', 'Suggestions');
    list.hidden = true;
    const status = document.createElement('p');
    status.className = 'sr-only';
    status.setAttribute('role', 'status');
    // The list hangs under the search field itself, not under the whole form
    // (the search page form also holds the filters).
    const box = input.closest('.mf-searchbar, .mf-bigsearch, .mf-hsearch') || form;
    box.classList.add('mf-has-suggest');
    box.append(list, status);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', id);

    let items = [];
    let active = -1;
    let timer = null;
    let request = null;

    const close = () => {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
    };
    const highlight = (i) => {
        active = i;
        [...list.children].forEach((li, n) => li.setAttribute('aria-selected', String(n === i)));
        if (i >= 0) {
            input.setAttribute('aria-activedescendant', `${id}-${i}`);
            list.children[i].scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    };
    const render = () => {
        list.replaceChildren(...items.map((item, i) => {
            const li = document.createElement('li');
            li.id = `${id}-${i}`;
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', 'false');
            const label = document.createElement('span');
            label.textContent = item.label;
            const kind = document.createElement('small');
            kind.textContent = item.hint ? `${item.kind} · ${item.hint}` : item.kind;
            li.append(label, kind);
            li.addEventListener('mousedown', (e) => e.preventDefault()); // keep focus in the input
            li.addEventListener('click', () => { window.location.assign(item.url); });
            return li;
        }));
        const open = items.length > 0;
        list.hidden = !open;
        input.setAttribute('aria-expanded', String(open));
        active = -1;
        status.textContent = open ? `${items.length} suggestion${items.length === 1 ? '' : 's'}. Use up and down arrows to choose.` : '';
    };
    const fetchSuggestions = () => {
        const q = input.value.trim();
        if (q.length < 2) { items = []; render(); return; }
        request?.abort();
        request = new AbortController();
        fetch(`${input.dataset.suggest}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' }, signal: request.signal })
            .then((r) => (r.ok ? r.json() : { items: [] }))
            .then((data) => { if (input.value.trim() === q) { items = (data.items || []).filter((i) => typeof i.url === 'string' && i.url.startsWith(location.origin)); render(); } })
            .catch(() => {});
    };

    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(fetchSuggestions, 150); });
    input.addEventListener('keydown', (e) => {
        const open = !list.hidden;
        if (e.key === 'ArrowDown') {
            if (!open && items.length) { list.hidden = false; input.setAttribute('aria-expanded', 'true'); }
            if (items.length) { e.preventDefault(); highlight(Math.min(active + 1, items.length - 1)); }
        } else if (e.key === 'ArrowUp' && open) {
            e.preventDefault();
            highlight(active - 1);
        } else if (e.key === 'Enter' && open && active >= 0) {
            e.preventDefault();
            window.location.assign(items[active].url);
        } else if (e.key === 'Escape' && open) {
            e.preventDefault();
            e.stopPropagation(); // do not also close the phone menu
            close();
        } else if (e.key === 'Tab') {
            close();
        }
    });
    input.addEventListener('blur', () => setTimeout(close, 120));
});

/*
 * Back link: when it points at the page we came from, going back in history
 * returns the visitor to it exactly as they left it (scroll position, ticked
 * filters, opened sections). Otherwise it is followed as a normal link.
 */
document.querySelectorAll('a[data-back]').forEach((a) => {
    a.addEventListener('click', (e) => {
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        if (document.referrer && document.referrer.split('#')[0] === a.href && history.length > 1) {
            e.preventDefault();
            history.back();
        }
    });
});
