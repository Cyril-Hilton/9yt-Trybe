(() => {
    'use strict';
    document.querySelectorAll('[data-support-chat]').forEach((root) => {
        if (root.dataset.initialized) return;
        root.dataset.initialized = 'true';
        const panel = root.querySelector('.trybe-support-panel');
        const launcher = root.querySelector('[data-chat-open]');
        const form = root.querySelector('[data-chat-form]');
        const log = root.querySelector('[data-chat-messages]');
        const status = root.querySelector('[data-chat-status]');
        const input = form.elements.namedItem('message');
        const file = form.elements.namedItem('screenshot');
        const send = root.querySelector('[data-chat-send]');
        const contact = root.querySelector('[data-chat-contact]');
        const filename = root.querySelector('[data-chat-filename]');
        const remove = root.querySelector('[data-chat-remove]');
        const guest = root.dataset.authenticated !== 'true';
        contact.hidden = true;
        form.elements.namedItem('name').required = false;
        form.elements.namedItem('email').required = false;
        let open = false, busy = false, loading = false, poll = null, polls = 0, signature = '', known = [], mutation = 0;
        const say = (text = '') => { status.textContent = text; };
        const trustedLink = (value, externalSource = false) => {
            try {
                const url = new URL(value, location.origin);
                const hosts = [location.hostname, '9yttrybe.com', 'www.9yttrybe.com'];
                if (url.protocol !== 'https:' || url.username || url.password || (url.port && url.port !== '443')) return null;
                if (hosts.includes(url.hostname) && /^\/(?:$|events(?:\/|$)|news(?:\/|$)|blog(?:\/|$)|user(?:\/|$)|organization(?:\/|$)|shop(?:\/|$)|cart(?:\/|$)|polls(?:\/|$)|places(?:\/|$)|fee-calculator(?:\/|$)|about(?:\/|$)|contact(?:\/|$)|search(?:\/|$))/.test(url.pathname)) return url.href;
                const host = url.hostname.toLowerCase();
                return externalSource && host.includes('.') && !host.endsWith('.local') && !host.endsWith('.internal')
                    && host !== 'localhost' && !/^\d+(?:\.\d+){3}$/.test(host) && !host.includes(':') ? url.href : null;
            } catch (_) { return null; }
        };
        const textWithLinks = (element, value) => {
            const text = String(value || '');
            const sourceOffset = text.lastIndexOf('\nSources:\n');
            let last = 0;
            for (const match of text.matchAll(/https:\/\/[^\s<>"']+/g)) {
                const raw = match[0].replace(/[.,;!)\]]+$/, '');
                const href = trustedLink(raw, sourceOffset >= 0 && match.index > sourceOffset);
                if (!href) continue;
                element.append(document.createTextNode(text.slice(last, match.index)));
                const link = document.createElement('a');
                link.href = href; link.textContent = raw; link.rel = 'noopener noreferrer';
                element.append(link);
                last = match.index + raw.length;
            }
            element.append(document.createTextNode(text.slice(last)));
        };
        const bubble = (label, text, yours) => {
            const wrap = document.createElement('div'); wrap.className = `trybe-support-message${yours ? ' trybe-support-message--you' : ''}`;
            const title = document.createElement('p'); title.className = 'trybe-support-message-label'; title.textContent = label;
            const body = document.createElement('p'); body.className = 'trybe-support-message-body';
            if (yours) body.textContent = text; else textWithLinks(body, text);
            wrap.append(title, body); return wrap;
        };
        const render = (messages) => {
            if (!Array.isArray(messages)) return;
            const ordered = messages.filter((msg) => Number.isSafeInteger(msg.id) && msg.id > 0).sort((a, b) => a.id - b.id).slice(-100);
            const next = JSON.stringify(ordered);
            if (signature === next) return;
            signature = next; known = ordered;
            if (guest && ordered.some((msg) => msg.diagnostic_status === 'needs_review')) contact.hidden = false;
            if (!ordered.length) return;
            const nearBottom = log.scrollHeight - log.scrollTop - log.clientHeight < 80;
            const fragment = document.createDocumentFragment();
            ordered.forEach((msg) => {
                const user = bubble('You', String(msg.message || ''), true);
                if (msg.has_screenshot === true && msg.screenshot_url === `/chat/${msg.id}/screenshot`) {
                    const link = document.createElement('a'); link.className = 'trybe-support-screenshot';
                    link.href = msg.screenshot_url; link.target = '_blank'; link.rel = 'noopener noreferrer'; link.textContent = 'View private screenshot';
                    user.append(link);
                }
                fragment.append(user);
                if (typeof msg.admin_reply === 'string' && msg.admin_reply) {
                    const reply = msg.admin_reply.replace(/^9YT !TRYBE automated support assistant\s*/i, '');
                    fragment.append(bubble('!Trybe', reply, false));
                }
            });
            log.replaceChildren(fragment);
            if (nearBottom || busy) log.scrollTop = log.scrollHeight;
        };
        const history = async (manual = false) => {
            if (!open || loading || busy || document.hidden) return;
            loading = true;
            const readVersion = mutation;
            try {
                const response = await fetch('/chat/history', { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(15000) });
                if (!response.ok) throw new Error('unavailable');
                const data = await response.json(); if (readVersion === mutation) render(data.messages);
                if (manual) say('Replies refreshed.');
            } catch (_) { if (manual || !signature) say('I couldn’t load your conversation. Use Refresh replies to try again.'); }
            finally { loading = false; }
        };
        const startPolling = () => {
            clearInterval(poll); polls = 0;
            poll = setInterval(() => {
                if (!open || polls >= 20) { clearInterval(poll); return; }
                if (!document.hidden) { polls += 1; history(); }
            }, 15000);
        };
        launcher.addEventListener('click', () => {
            open = true; panel.hidden = false; launcher.hidden = true; launcher.setAttribute('aria-expanded', 'true');
            history(); startPolling(); input.focus({ preventScroll: true });
        });
        const close = () => { open = false; clearInterval(poll); panel.hidden = true; launcher.hidden = false; launcher.setAttribute('aria-expanded', 'false'); launcher.focus({ preventScroll: true }); };
        root.querySelector('[data-chat-close]').addEventListener('click', close);
        root.addEventListener('keydown', (event) => { if (event.key === 'Escape' && open) close(); });
        root.querySelector('[data-chat-refresh]').addEventListener('click', () => { history(true); startPolling(); });
        root.querySelectorAll('[data-chat-prompt]').forEach((prompt) => prompt.addEventListener('click', () => {
            if (busy) return;
            input.value = prompt.dataset.chatPrompt || '';
            form.requestSubmit();
        }));
        const resetFile = () => { file.value = ''; filename.textContent = 'PNG, JPG or WebP · 3 MB max'; remove.hidden = true; };
        remove.addEventListener('click', resetFile);
        file.addEventListener('change', () => {
            const selected = file.files[0]; if (!selected) { resetFile(); return; }
            if (selected.size > 3 * 1024 * 1024 || !['image/png', 'image/jpeg', 'image/webp'].includes(selected.type)) { resetFile(); say('Choose a PNG, JPG or WebP screenshot smaller than 3 MB.'); return; }
            filename.textContent = selected.name; remove.hidden = false; say('Screenshot selected. Check that it contains no private credentials before sending.');
        });
        input.addEventListener('keydown', (event) => { if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) { event.preventDefault(); form.requestSubmit(); } });
        form.addEventListener('submit', async (event) => {
            event.preventDefault(); if (busy) return;
            if (!input.value.trim() && !file.files.length) { say('Write a message or attach a screenshot to start.'); input.focus(); return; }
            if (!form.reportValidity()) return;
            const message = input.value.trim() || 'Screenshot attached for support review.';
            const pending = bubble('You', message, true);
            pending.classList.add('trybe-support-message--pending');
            log.append(pending);
            log.scrollTop = log.scrollHeight;
            busy = true; send.disabled = true; send.textContent = 'Sending…'; say('!Trybe is looking into it…');
            try {
                const payload = new FormData(form);
                try { payload.append('timezone', Intl.DateTimeFormat().resolvedOptions().timeZone); } catch (_) { /* Server uses Ghana time. */ }
                const response = await fetch('/chat/send', {
                    method: 'POST', credentials: 'same-origin', body: payload,
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                    signal: AbortSignal.timeout(30000)
                });
                let data = {}; try { data = await response.json(); } catch (_) { /* Keep provider or server pages out of the chat. */ }
                if (!response.ok || !data.success) {
                    pending.remove();
                    if (response.status === 419) say('Your session has expired. Refresh the page, then send your message again.');
                    else if (response.status === 429) say('You’ve sent several messages. Please pause briefly before sending another.');
                    else if (response.status === 422) say(Object.values(data.errors || {}).flat().find((item) => typeof item === 'string') || 'Please check your message, contact details and screenshot.');
                    else say('I couldn’t save that message. Please try again, or use Contact the team.');
                    return;
                }
                input.value = ''; resetFile(); mutation += 1; signature = '';
                if (data.chat) render([...known.filter((msg) => msg.id !== data.chat.id), data.chat]);
                else pending.remove();
                if (guest && data.chat?.diagnostic_status === 'needs_review') contact.hidden = false;
                say(data.chat?.diagnostic_status === 'needs_review' ? 'I’ve saved this for the team. Add your email below if you’d like a reply outside this chat.' : (data.chat?.admin_reply ? '' : 'Message sent. Check back here for a reply.'));
            } catch (_) {
                pending.remove();
                say('I couldn’t confirm the send. Refresh replies to check your conversation before trying again.');
            } finally { busy = false; send.disabled = false; send.textContent = 'Send'; }
        });
    });
})();
