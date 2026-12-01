'use strict';

const CACHE_NAME = 'ame-static-shell-v5';
const CACHE_PREFIX = 'ame-static-shell-';
const SCOPE_URL = self.registration.scope;
const OFFLINE_URL = new URL('offline.html', SCOPE_URL).href;
const STATIC_URLS = [
    OFFLINE_URL,
    new URL('assets/offline.css', SCOPE_URL).href,
    new URL('assets/offline.css?v=5', SCOPE_URL).href
];
const APP_ROUTES = new Set(['index.php', 'login.php', 'guardian.php', 'guardian-management.php']);

self.addEventListener('install', event => {
    event.waitUntil(caches.open(CACHE_NAME).then(cache => cache.addAll(STATIC_URLS)));
    self.skipWaiting();
});

self.addEventListener('activate', event => {
    event.waitUntil(
        caches.keys().then(keys => Promise.all(
            keys.filter(key => key.startsWith(CACHE_PREFIX) && key !== CACHE_NAME)
                .map(key => caches.delete(key))
        )).then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', event => {
    const request = event.request;
    if (request.method !== 'GET' || new URL(request.url).origin !== self.location.origin) return;
    const url = new URL(request.url);
    if (STATIC_URLS.includes(url.href)) {
        event.respondWith(caches.match(request).then(cached => cached || fetch(request)));
        return;
    }
    if (request.mode !== 'navigate') return;
    const route = url.pathname.startsWith(new URL(SCOPE_URL).pathname)
        ? url.pathname.slice(new URL(SCOPE_URL).pathname.length)
        : '';
    if (!APP_ROUTES.has(route)) return;
    event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL)));
});
