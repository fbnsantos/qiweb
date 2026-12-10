/* QiLink — service worker da PWA de gestão: guarda a interface para abrir sem rede. A API nunca vai para a cache. */
const CACHE = 'qilink-v1';
const SHELL = ['/qilink', '/qilink/manager.js', '/qilink/sdk.js', '/qilink/qilink.css', '/qilink/icon.svg', '/qilink/manifest.webmanifest'];

self.addEventListener('install', (e) => {
    e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (e) => {
    e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', (e) => {
    const url = new URL(e.request.url);
    if (e.request.method !== 'GET' || url.origin !== location.origin || url.pathname.startsWith('/qilink/api/')) return;
    // Rede primeiro (para receber atualizações), cache se estiver offline.
    e.respondWith(fetch(e.request).then((res) => {
        if (res.ok && SHELL.includes(url.pathname)) caches.open(CACHE).then((c) => c.put(url.pathname, res.clone()));
        return res;
    }).catch(() => caches.match(url.pathname)));
});
