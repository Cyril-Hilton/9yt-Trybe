(() => {
    'use strict';

    document.querySelectorAll('[data-home-search]').forEach((form) => {
        const input = form.querySelector('input[name="q"]');
        const list = form.querySelector('.home-search-results');
        if (!input || !list) return;

        let timer = null;
        let controller = null;
        let sequence = 0;
        let active = -1;

        const close = () => {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        };
        const show = () => {
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        };
        const addMessage = (message) => {
            const note = document.createElement('div');
            note.className = 'home-search-message';
            note.textContent = message;
            list.append(note);
            show();
        };
        const makeLink = (title, subtitle, href, index, all = false) => {
            const link = document.createElement('a');
            link.id = `${list.id}-item-${index}`;
            link.setAttribute('role', 'option');
            link.setAttribute('aria-selected', 'false');
            if (all) link.className = 'home-search-all';
            link.href = href;
            const name = document.createElement('span');
            name.textContent = title;
            const detail = document.createElement('small');
            detail.textContent = subtitle;
            link.append(name, detail);
            list.append(link);
        };
        const searchUrl = (query) => `/search?q=${encodeURIComponent(query)}`;
        const render = (query, suggestions) => {
            list.replaceChildren();
            const seen = new Set();
            const words = query.toLocaleLowerCase().split(/\s+/).filter((word) => word.length >= 3);
            let count = 0;
            for (const item of suggestions) {
                if (count >= 6 || !item || item.type === 'action' || !item.title || !item.url) continue;
                const searchable = `${item.title} ${item.subtitle || ''}`.toLocaleLowerCase();
                if (words.length > 1 && !words.every((word) => searchable.includes(word))) continue;
                let url;
                try { url = new URL(item.url, location.origin); } catch (_) { continue; }
                if (url.origin !== location.origin || !/^\/(events|organizers|categories|shop|news|places)(\/|$)/.test(url.pathname)) continue;
                if (seen.has(url.href)) continue;
                seen.add(url.href);
                makeLink(item.title, item.subtitle || item.type || '', url.href, count);
                count++;
            }
            if (!count) addMessage('No instant matches. Search all results below.');
            makeLink(`Search all results for “${query}”`, 'Events, news, places and more', searchUrl(query), count, true);
            show();
        };
        const fetchSuggestions = async () => {
            const query = input.value.trim();
            if (query.length < 2) { close(); list.replaceChildren(); return; }
            controller?.abort();
            controller = new AbortController();
            const request = ++sequence;
            list.replaceChildren();
            addMessage('Searching…');
            const timeout = setTimeout(() => controller.abort(), 8000);
            try {
                const response = await fetch(`/search/quick?q=${encodeURIComponent(query)}`, {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                if (!response.ok) throw new Error('Search unavailable');
                const data = await response.json();
                if (request === sequence && input.value.trim() === query) render(query, Array.isArray(data.suggestions) ? data.suggestions : []);
            } catch (_) {
                if (request === sequence && input.value.trim() === query) render(query, []);
            } finally { clearTimeout(timeout); }
        };

        input.addEventListener('input', () => {
            clearTimeout(timer);
            controller?.abort();
            sequence++;
            if (input.value.trim().length < 2) { close(); list.replaceChildren(); return; }
            timer = setTimeout(fetchSuggestions, 220);
        });
        input.addEventListener('focus', () => {
            if (input.value.trim().length >= 2) { clearTimeout(timer); timer = setTimeout(fetchSuggestions, 100); }
        });
        input.addEventListener('keydown', (event) => {
            const options = [...list.querySelectorAll('a[role="option"]')];
            if (event.key === 'Escape') { close(); return; }
            if (list.hidden || !options.length) return;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                active = event.key === 'ArrowDown' ? (active + 1) % options.length : (active - 1 + options.length) % options.length;
                options.forEach((option, index) => option.setAttribute('aria-selected', index === active ? 'true' : 'false'));
                input.setAttribute('aria-activedescendant', options[active].id);
                options[active].scrollIntoView({ block: 'nearest' });
            } else if (event.key === 'Enter' && active >= 0 && !event.isComposing) {
                event.preventDefault();
                location.assign(options[active].href);
            }
        });
        form.addEventListener('submit', () => { clearTimeout(timer); controller?.abort(); });
        document.addEventListener('pointerdown', (event) => { if (!form.contains(event.target)) close(); });
    });
})();
