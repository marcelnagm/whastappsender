/* SAMA service worker: installable app shell, offline page and push. It never caches pages or API answers (they are private). */
const VERSION = 'sama-v1';
const STATIC = ['/offline.html', '/images/pwa-192.png'];

self.addEventListener('install', (e) => { e.waitUntil(caches.open(VERSION).then((c) => c.addAll(STATIC)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((ks) => Promise.all(ks.filter((k) => k !== VERSION).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});

self.addEventListener('fetch', (e) => {
  const r = e.request;
  if (r.method !== 'GET') return;
  const u = new URL(r.url);
  if (u.origin !== location.origin) return;
  if (r.mode === 'navigate') {
    e.respondWith(fetch(r).catch(() => caches.match('/offline.html')));
    return;
  }
  if (u.pathname.startsWith('/assets/') || u.pathname.startsWith('/images/')) {
    e.respondWith(caches.open(VERSION).then((c) => c.match(r).then((hit) => {
      const net = fetch(r).then((res) => { if (res.ok) c.put(r, res.clone()); return res; }).catch(() => hit);
      return hit || net;
    })));
  }
});

// The push carries no text: ask the server for the newest unread notification of the signed-in person.
self.addEventListener('push', (e) => {
  e.waitUntil(fetch('/pwa/latest', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
    .then((r) => (r.ok ? r.json() : null)).catch(() => null)
    .then((n) => {
      n = n || {};
      return self.registration.showNotification(n.title || 'SAMA', {
        body: n.message || '', icon: '/images/pwa-192.png', badge: '/images/pwa-192.png', tag: 'sama-latest', renotify: true, data: { url: n.url || '/chat' },
      });
    }));
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || '/chat';
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((cs) => {
    for (const c of cs) { if ('focus' in c) { c.navigate(url); return c.focus(); } }
    return self.clients.openWindow(url);
  }));
});
