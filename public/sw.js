'use strict';

const root = new URL('./', self.location);
const cacheName = 'digital-health-offline-v1';
const offline = new URL('offline.html', root).href;
self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(cacheName).then((cache) => cache.add(offline)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (event) => {
    event.waitUntil(caches.keys().then((keys) => Promise.all(keys
        .filter((key) => key.startsWith('digital-health-offline-') && key !== cacheName)
        .map((key) => caches.delete(key)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', (event) => {
    if (event.request.mode === 'navigate' && event.request.method === 'GET') {
        event.respondWith(fetch(event.request).catch(() => caches.match(offline)));
    }
});
self.addEventListener('push', (event) => {
    let data;
    try { data = event.data?.json() || {}; } catch { data = {}; }
    event.waitUntil(self.registration.showNotification(data.title || 'Digital Health', {
        body: data.body || 'В кабинете появилось новое событие.',
        icon: new URL('assets/icon-192.png', root).href,
        tag: data.event ? 'event-' + data.event : 'digital-health',
        data: { url: new URL('index.php?page=overview', root).href },
    }));
});
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL('index.php?page=overview', root).href;
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
        const existing = clients.find((client) => client.url.startsWith(root.href));
        if (existing) return existing.navigate(target).then(() => existing.focus());
        return self.clients.openWindow(target);
    }));
});
