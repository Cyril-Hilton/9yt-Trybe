(() => {
  const endpoint = '/api/growth/interest';
  function allowed() {
    try { return JSON.parse(localStorage.getItem('cookie_consent') || 'null')?.analytics === true; }
    catch (_) { return false; }
  }
  function labelFor(target) {
    const link = target.closest('a[href]');
    if (link) {
      let url;
      try { url = new URL(link.href, location.href); } catch (_) { return null; }
      if (url.origin !== location.origin) return link.closest('.news-card') ? 'news' : null;
      if (url.hash === '#tonight') return 'events';
      if (url.hash === '#news') return 'news';
      if (url.hash === '#places') return 'places';
      if (/^\/events\/[^/]+\/checkout/.test(url.pathname)) return 'tickets';
      if (url.pathname === '/organization/register') return 'host_event';
      if (url.pathname === '/user/register') return 'signup';
      if (/^\/events(?:\/|$)/.test(url.pathname)) return 'events';
      if (/^\/news(?:\/|$)/.test(url.pathname)) return 'news';
      if (/^\/places(?:\/|$)/.test(url.pathname)) return 'places';
      if (/^\/blog(?:\/|$)/.test(url.pathname)) return 'guides';
      if (url.pathname === '/search') return 'search';
    }
    if (target.closest('[data-news]')) return 'news';
    if (target.closest('[data-place], [data-location]')) return 'places';
    return null;
  }
  function record(interest) {
    if (!interest || !allowed()) return;
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!token) return;
    const key = `trybe_interest_${new Date().toISOString().slice(0, 10)}_${interest}`;
    try {
      if (sessionStorage.getItem(key)) return;
      sessionStorage.setItem(key, '1');
    } catch (_) {}
    fetch(endpoint, {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': token},
      body: new URLSearchParams({interest}),
    }).then(response => {
      if (!response.ok) try { sessionStorage.removeItem(key); } catch (_) {}
    }).catch(() => { try { sessionStorage.removeItem(key); } catch (_) {} });
  }
  document.addEventListener('click', event => record(labelFor(event.target)), {capture: true, passive: true});
  document.addEventListener('submit', event => {
    if (event.target?.matches('form[action*="/search"]')) record('search');
  }, {capture: true});
})();
