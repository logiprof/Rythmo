/* Rythmo — service worker (servi par WordPress à l'adresse /?rythmo=sw). */
const VERSION = '__VERSION__';
const APP_URL = '__APP_URL__';
const ASSETS = '__ASSETS__';
const REST = '__REST__';
const CACHE = 'rythmo-' + VERSION;

const SHELL = [
  APP_URL,
  ASSETS + 'app.css?v=' + VERSION,
  ASSETS + 'app.js?v=' + VERSION,
  ASSETS + 'logo.svg?v=' + VERSION,
  ASSETS + 'icons/icon-192.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE)
      .then((c) => Promise.all(SHELL.map((u) => c.add(new Request(u, { credentials: 'same-origin' })).catch(() => null))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k.startsWith('rythmo-') && k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

async function networkFirst(request) {
  const cache = await caches.open(CACHE);
  try {
    const res = await fetch(request);
    if (res && res.ok) cache.put(request, res.clone());
    return res;
  } catch (e) {
    const hit = await cache.match(request, { ignoreSearch: request.mode === 'navigate' });
    if (hit) return hit;
    throw e;
  }
}

async function cacheFirst(request) {
  const cache = await caches.open(CACHE);
  const hit = await cache.match(request);
  if (hit) return hit;
  const res = await fetch(request);
  if (res && res.ok) cache.put(request, res.clone());
  return res;
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = req.url;
  // Page de l'appli : réseau d'abord, copie hors ligne en secours.
  if (req.mode === 'navigate' && url.split('?')[0].split('#')[0] === APP_URL.split('?')[0]) {
    event.respondWith(networkFirst(req));
    return;
  }
  if (url.startsWith(ASSETS)) {
    event.respondWith(cacheFirst(req));
    return;
  }
  // Consultation hors ligne de la journée et des médicaments.
  if (url.startsWith(REST + 'today') || url.startsWith(REST + 'meds') || url.startsWith(REST + 'me')) {
    event.respondWith(networkFirst(req));
  }
});

self.addEventListener('push', (event) => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = { body: event.data ? event.data.text() : '' }; }
  const title = data.title || 'Rythmo';
  event.waitUntil(
    self.registration.showNotification(title, {
      body: data.body || '',
      icon: ASSETS + 'icons/icon-192.png',
      badge: ASSETS + 'icons/icon-192.png',
      tag: data.tag || 'rythmo',
      renotify: true,
      data: { url: data.url || APP_URL },
    })
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = (event.notification.data && event.notification.data.url) || APP_URL;
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
      for (const c of list) {
        if (c.url.split('?')[0] === APP_URL.split('?')[0] && 'focus' in c) {
          c.navigate(target).catch(() => null);
          return c.focus();
        }
      }
      return self.clients.openWindow(target);
    })
  );
});
