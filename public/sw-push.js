/*
 * Mājas Palīgs — Web Push handlers, imported by the Workbox service worker (/sw.js, vite.config.js importScripts).
 * The payload never holds personal data or staff-written text: {title: house name, body: fixed category sentence,
 * url: same-origin path, tag}. Anything else (or a foreign URL) is ignored; a click opens only a same-origin path.
 */
self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = {};
    }
    const title = typeof data.title === 'string' && data.title !== '' ? data.title.slice(0, 80) : 'Mājas Palīgs';
    const body = typeof data.body === 'string' ? data.body.slice(0, 200) : '';
    const url = typeof data.url === 'string' && data.url.startsWith('/') && !data.url.startsWith('//') ? data.url : '/home';
    const tag = typeof data.tag === 'string' ? data.tag.slice(0, 64) : 'mp';

    event.waitUntil(self.registration.showNotification(title, {
        body,
        tag,
        icon: '/icons/icon-192.png',
        badge: '/icons/icon-192.png',
        data: { url },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const path = event.notification.data && typeof event.notification.data.url === 'string' ? event.notification.data.url : '/home';
    const target = new URL(path, self.location.origin);
    if (target.origin !== self.location.origin) {
        return;
    }

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windows) {
            if (new URL(client.url).origin === self.location.origin && 'focus' in client) {
                await client.focus();
                if ('navigate' in client) {
                    return client.navigate(target.href);
                }
                return undefined;
            }
        }
        return self.clients.openWindow(target.href);
    })());
});
